<?php
namespace Opencart\Admin\Model\Extension\OcnExchange\Module;

use Ocn\Exchange\ImportReader;
use Ocn\Exchange\Csv;

/** Staging and comparison only. No writes to any catalog table. */
class ImportJob extends \Opencart\System\Engine\Model {
	private const PAGE = 250;
	private const STATUSES = ['changed', 'unchanged', 'error', 'conflict', 'skipped'];
	private const KEYS = ['product_id', 'sku', 'model'];
	private const ALIASES = [
		'product_id' => ['id', 'product id', 'id товара', 'код товара'],
		'sku' => ['sku', 'артикул (sku)', 'артикул'],
		'model' => ['model', 'модель'],
		'price' => ['base price', 'price', 'цена', 'базовая цена'],
		'quantity' => ['quantity', 'stock', 'qty', 'остаток', 'количество'],
		'export_id' => ['export id', 'id выгрузки']
	];

	public function install(): void {
		$p = DB_PREFIX . 'ocn_exchange_';
		$this->db->query("CREATE TABLE IF NOT EXISTS {$p}import (
			job CHAR(32) CHARACTER SET ascii PRIMARY KEY, user_id INT NOT NULL, revision CHAR(32) NOT NULL,
			file_hash CHAR(64) NOT NULL, config MEDIUMTEXT NOT NULL, phase VARCHAR(12) NOT NULL,
			processed INT NOT NULL DEFAULT 0, last_line INT NOT NULL DEFAULT 0,
			file_until DATETIME NOT NULL, report_until DATETIME NOT NULL, INDEX(file_until), INDEX(report_until)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		$this->db->query("CREATE TABLE IF NOT EXISTS {$p}input (
			job CHAR(32) CHARACTER SET ascii NOT NULL, sheet INT NOT NULL, line INT NOT NULL,
			cells MEDIUMTEXT NOT NULL, width INT NOT NULL, PRIMARY KEY(job,sheet,line)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		$this->db->query("CREATE TABLE IF NOT EXISTS {$p}result (
			job CHAR(32) CHARACTER SET ascii NOT NULL, line INT NOT NULL, product_id INT NOT NULL,
			key_value TEXT NOT NULL, key_hash BINARY(32) NULL, status VARCHAR(12) NOT NULL,
			reason VARCHAR(64) NOT NULL, warning VARCHAR(64) NOT NULL, comparison TEXT NOT NULL,
			PRIMARY KEY(job,line), INDEX(job,status,line), INDEX(job,product_id), INDEX(job,key_hash)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
	}

	public function uninstall(): void {
		foreach (['result', 'input', 'import'] as $name) {
			$this->db->query('DROP TABLE IF EXISTS ' . DB_PREFIX . 'ocn_exchange_' . $name);
		}
	}

	private function cleanup(): void {
		$p = DB_PREFIX . 'ocn_exchange_';
		foreach (['input' => 'file_until', 'result' => 'report_until'] as $table => $expiry) {
			$this->db->query("DELETE FROM {$p}{$table} WHERE job IN
				(SELECT job FROM {$p}import WHERE {$expiry} <= UTC_TIMESTAMP()) LIMIT 10000");
		}
		$this->db->query("DELETE FROM {$p}import WHERE file_until <= UTC_TIMESTAMP() AND report_until <= UTC_TIMESTAMP()
			AND NOT EXISTS (SELECT 1 FROM {$p}input i WHERE i.job={$p}import.job)
			AND NOT EXISTS (SELECT 1 FROM {$p}result r WHERE r.job={$p}import.job) LIMIT 20");
	}

	private function json(array $value): string {
		return $this->db->escape(json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
	}

	public function upload(array $file, array $data, array $settings): array {
		// OpenCart Request::clean converts PHP upload status codes to strings.
		if (!in_array($file['error'] ?? null, [UPLOAD_ERR_OK, '0'], true) || !is_uploaded_file($file['tmp_name'])) {
			throw new \DomainException('error_import_upload');
		}
		require_once DIR_EXTENSION . 'ocn_exchange/system/library/exchange/import_reader.php';
		$format = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
		$delimiter = $data['delimiter'] ?? ';';
		$encoding = $data['encoding'] ?? 'UTF-8';
		$reader = new ImportReader($file['tmp_name'], $format, $delimiter, $encoding);
		$sheets = $reader->sheets();
		$config = compact('format', 'sheets', 'delimiter', 'encoding');
		$hash = hash_file('sha256', $file['tmp_name']);
		$id = bin2hex(random_bytes(16));
		$owner = (int)$this->user->getId();
		$files = (int)$settings['file_days'];
		$reports = (int)$settings['report_days'];
		$p = DB_PREFIX . 'ocn_exchange_';
		$this->cleanup();
		$this->db->query('START TRANSACTION');
		try {
			$batch = [];
			$bytes = 0;
			$first = null;
			foreach (array_keys($sheets) as $sheet) {
				foreach ($reader->rows($sheet) as $line => $cells) {
					$width = count($cells);
					while ($width && $cells[$width - 1] === '') {
						$width--;
					}
					if (!$width) {
						continue;
					}
					$first ??= $sheet;
					$json = $this->json($cells);
					$batch[] = "('$id',$sheet,$line,'$json',$width)";
					$bytes += strlen($json);
					if (count($batch) >= 500 || $bytes >= 524288) {
						$this->db->query("INSERT INTO {$p}input VALUES " . implode(',', $batch));
						$batch = [];
						$bytes = 0;
					}
				}
			}
			if ($batch) {
				$this->db->query("INSERT INTO {$p}input VALUES " . implode(',', $batch));
			}
			if ($first === null) {
				throw new \DomainException('error_import_header');
			}
			$this->db->query("INSERT INTO {$p}import SET job='$id', user_id=$owner, revision='', file_hash='$hash',
				config='" . $this->json($config) . "', phase='preview',
				file_until=DATE_ADD(UTC_TIMESTAMP(), INTERVAL $files DAY), report_until=DATE_ADD(UTC_TIMESTAMP(), INTERVAL $reports DAY)");
			$data['sheet'] = $first;
			$preview = $this->preview($id, $config, $data);
			$this->db->query('COMMIT');
			return $preview;
		} catch (\Throwable $e) {
			$this->db->query('ROLLBACK');
			throw $e;
		}
	}

	private function owned(string $id, bool $report): array {
		$owner = (int)$this->user->getId();
		$expiry = $report ? 'report_until' : 'file_until';
		$job = $this->db->query('SELECT * FROM ' . DB_PREFIX . "ocn_exchange_import WHERE job='$id' AND user_id=$owner
			AND $expiry > UTC_TIMESTAMP()" . ($report ? '' : ' FOR UPDATE'))->row;
		if (!$job) {
			throw new \DomainException('error_import_job');
		}
		$job['config'] = json_decode($job['config'], true, flags: JSON_THROW_ON_ERROR);
		return $job;
	}

	public function process(string $action, string $id, string $revision, array $data): array {
		$this->db->query('START TRANSACTION');
		try {
			$job = $this->owned($id, $action === 'results');
			if ($job['phase'] === 'submitted' && $action !== 'results') {
				throw new \DomainException('error_import_job');
			}
			if ($action !== 'preview' && !hash_equals($job['revision'], $revision)) {
				throw new \DomainException('error_import_job');
			}
			$response = match ($action) {
				'preview' => $this->preview($id, $job['config'], $data),
				'start' => $this->start($id, $job, $data),
				'step' => $this->step($id, $job),
				'results' => $this->results($id, $job, $data)
			};
			$this->db->query('COMMIT');
			return $response;
		} catch (\Throwable $e) {
			$this->db->query('ROLLBACK');
			throw $e;
		}
	}

	private function resetJob(string $id, array $config, string $phase): string {
		$revision = bin2hex(random_bytes(16));
		$p = DB_PREFIX . 'ocn_exchange_';
		$this->db->query("DELETE FROM {$p}result WHERE job='$id'");
		$this->db->query("UPDATE {$p}import SET config='" . $this->json($config) . "', revision='$revision',
			phase='$phase', processed=0, last_line=0 WHERE job='$id'");
		return $revision;
	}

	private function guess(string $name): string {
		$value = mb_strtolower(trim(str_replace('_', ' ', $name)), 'UTF-8');
		foreach (self::ALIASES as $field => $aliases) {
			if (in_array($value, $aliases, true)) {
				return $field;
			}
		}
		return '';
	}

	private function preview(string $id, array $config, array $data): array {
		$sheet = filter_var($data['sheet'] ?? 0, FILTER_VALIDATE_INT);
		$header = filter_var($data['header'] ?? 1, FILTER_VALIDATE_INT);
		if ($sheet === false || !isset($config['sheets'][$sheet]) || !$header || $header < 1) {
			throw new \DomainException('error_import_header');
		}
		$p = DB_PREFIX . 'ocn_exchange_input';
		$where = "job='$id' AND sheet=$sheet";
		$head = $this->db->query("SELECT cells FROM $p WHERE $where AND line=$header")->row;
		if (!$head) {
			throw new \DomainException('error_import_header');
		}
		$columns = json_decode($head['cells'], true, flags: JSON_THROW_ON_ERROR);
		$mapping = array_map([$this, 'guess'], $columns);
		$info = $this->db->query("SELECT COUNT(*) AS total,MAX(width) AS widest FROM $p WHERE $where AND line>$header")->row;
		$total = (int)$info['total'];
		$rows = [];
		foreach ($this->db->query("SELECT line,cells FROM $p WHERE $where AND line>$header ORDER BY line LIMIT 20")->rows as $row) {
			$rows[] = ['number' => (int)$row['line'], 'cells' => json_decode($row['cells'], true, flags: JSON_THROW_ON_ERROR)];
		}
		unset($config['key'], $config['decimal']);
		$config = array_replace($config, compact('sheet', 'header', 'mapping', 'total'), ['widest' => (int)$info['widest']]);
		$revision = $this->resetJob($id, $config, 'preview');
		return ['job' => $id, 'sheets' => $config['sheets']] + compact('revision', 'sheet', 'header', 'columns', 'mapping', 'rows', 'total');
	}

	private function start(string $id, array $job, array $data): array {
		$config = $job['config'];
		$mapping = $data['mapping'] ?? [];
		$key = $data['key'] ?? '';
		$decimal = $config['format'] === 'xlsx' ? '.' : ($data['decimal'] ?? '.');
		if (!$config['total'] || $config['widest'] > count($config['mapping'])) {
			throw new \DomainException('error_import_structure');
		}
		if (!is_array($mapping) || !array_is_list($mapping) || count($mapping) !== count($config['mapping'])
			|| !in_array($key, self::KEYS, true) || !in_array($decimal, ['.', ','], true)) {
			throw new \DomainException('error_import_mapping');
		}
		$used = [];
		foreach ($mapping as $index => $field) {
			if (!is_string($field) || ($field !== '' && (!isset(self::ALIASES[$field]) || isset($used[$field])))) {
				throw new \DomainException('error_import_mapping');
			}
			if ($field !== '') {
				$used[$field] = $index;
			}
		}
		if (!isset($used[$key]) || (!isset($used['price']) && !isset($used['quantity']))) {
			throw new \DomainException('error_import_mapping');
		}
		$config = array_replace($config, compact('key', 'decimal', 'mapping'));
		$revision = $this->resetJob($id, $config, 'checking');
		return ['job' => $id, 'revision' => $revision, 'total' => $config['total'], 'processed' => 0, 'done' => false];
	}

	private function step(string $id, array $job): array {
		$config = $job['config'];
		$progress = ['job' => $id, 'revision' => $job['revision'], 'total' => $config['total']];
		if ($job['phase'] === 'ready') {
			return $progress + ['done' => true, 'processed' => (int)$job['processed']];
		}
		if ($job['phase'] !== 'checking') {
			throw new \DomainException('error_import_job');
		}
		$p = DB_PREFIX . 'ocn_exchange_';
		$sheet = (int)$config['sheet'];
		$last = max((int)$job['last_line'], (int)$config['header']);
		$rows = [];
		$bytes = 0;
		foreach ($this->db->query("SELECT line,cells FROM {$p}input WHERE job='$id' AND sheet=$sheet AND line>$last ORDER BY line LIMIT " . self::PAGE)->rows as $row) {
			$last = (int)$row['line'];
			$cells = json_decode($row['cells'], true, flags: JSON_THROW_ON_ERROR);
			foreach ($config['mapping'] as $i => $field) {
				if ($field !== '') {
					$rows[$last][$field] = $cells[$i] ?? '';
				}
			}
			$bytes += strlen($row['cells']);
			if ($bytes > 524288) {
				break;
			}
		}
		if (!$rows) {
			throw new \DomainException('error_import_job');
		}
		$this->load->model('extension/ocn_exchange/module/import_check');
		$results = $this->model_extension_ocn_exchange_module_import_check->check($rows, $config['key'], $config['decimal']);
		$values = [];
		foreach ($results as $line => $result) {
			$key = $rows[$line][$config['key']];
			$hash = trim($key) === '' ? 'NULL' : "UNHEX('" . hash('sha256', $key) . "')";
			$value = $this->db->escape($key);
			$product = (int)$result['product_id'];
			$comparison = ['before' => $result['before'], 'after' => $result['after']];
			if (isset($result['identity'])) {
				$comparison += ['identity' => $result['identity'], 'key' => $config['key'], 'key_value' => $result['key_value']];
			}
			$json = $this->json($comparison);
			$values[] = "('$id',$line,$product,'$value',$hash,'{$result['status']}','{$result['reason']}','{$result['warning']}','$json')";
		}
		$this->db->query("INSERT INTO {$p}result (job,line,product_id,key_value,key_hash,status,reason,warning,comparison) VALUES " . implode(',', $values));
		$processed = (int)$job['processed'] + count($rows);
		$done = $processed === $config['total'];
		if ($done) {
			// The same target may occur in different batches. Flag all occurrences, including the first.
			foreach (['product_id' => '>0', 'key_hash' => 'IS NOT NULL'] as $field => $condition) {
				$this->db->query("UPDATE {$p}result r JOIN
					(SELECT $field FROM {$p}result WHERE job='$id' AND $field $condition GROUP BY $field HAVING COUNT(*)>1) d
					ON d.$field=r.$field SET r.status='conflict', r.reason='error_import_duplicate' WHERE r.job='$id'");
			}
		}
		$phase = $done ? 'ready' : 'checking';
		$this->db->query("UPDATE {$p}import SET phase='$phase', processed=$processed, last_line=$last WHERE job='$id'");
		return $progress + compact('processed', 'done');
	}

	private function readRows(string $where, int $offset, int $limit): array {
		$p = DB_PREFIX . 'ocn_exchange_result';
		$rows = [];
		foreach ($this->db->query("SELECT line,product_id,key_value,status,reason,warning,comparison FROM $p WHERE $where
			ORDER BY line LIMIT $offset,$limit")->rows as $item) {
			$row = json_decode($item['comparison'], true, flags: JSON_THROW_ON_ERROR);
			unset($row['identity'], $row['key'], $row['key_value']);
			foreach (['reason', 'warning'] as $field) {
				$row[$field] = $item[$field] === '' ? '' : $this->language->get($item[$field]);
			}
			$rows[] = $row + ['number' => (int)$item['line'], 'product_id' => (int)$item['product_id'],
				'key_value' => $item['key_value'], 'status' => $item['status']];
		}
		return $rows;
	}

	private function results(string $id, array $job, array $data): array {
		$status = $data['status'] ?? '';
		if (!in_array($job['phase'], ['ready', 'submitted'], true) || ($status !== '' && !in_array($status, self::STATUSES, true))) {
			throw new \DomainException('error_import_job');
		}
		$p = DB_PREFIX . 'ocn_exchange_result';
		$summary = array_fill_keys(self::STATUSES, 0);
		$external = 0;
		foreach ($this->db->query("SELECT status,COUNT(*) AS total,SUM(warning<>'') AS warnings FROM $p WHERE job='$id' GROUP BY status")->rows as $count) {
			$summary[$count['status']] = (int)$count['total'];
			$external += (int)$count['warnings'];
		}
		$total = $status === '' ? array_sum($summary) : $summary[$status];
		$pages = max(1, (int)ceil($total / 50));
		$page = max(1, min($pages, (int)($data['page'] ?? 1)));
		$rows = $this->readRows("job='$id'" . ($status === '' ? '' : " AND status='$status'"), ($page - 1) * 50, 50);
		return compact('summary', 'external', 'pages', 'page', 'rows');
	}

	private function reportRows(string $id): \Generator {
		$last = 0;
		while ($batch = $this->readRows("job='$id' AND line>$last", 0, self::PAGE)) {
			foreach ($batch as $row) {
				$last = $row['number'];
				yield [(string)$last, $row['key_value'], (string)($row['product_id'] ?: ''),
					$row['before']['price'] ?? '', $row['after']['price'] ?? '',
					$row['before']['quantity'] ?? '', $row['after']['quantity'] ?? '',
					$this->language->get('text_import_' . $row['status']), trim($row['reason'] . ' ' . $row['warning'])];
			}
		}
	}

	public function report(string $id, string $revision): void {
		require_once DIR_EXTENSION . 'ocn_exchange/system/library/exchange/bootstrap.php';
		$this->db->query('START TRANSACTION');
		try {
			$job = $this->owned($id, true);
			if (!in_array($job['phase'], ['ready', 'submitted'], true) || !hash_equals($job['revision'], $revision)) {
				throw new \DomainException('error_import_job');
			}
			$labels = ['text_import_row', 'text_import_key', 'column_product_id'];
			$header = array_map(fn($key) => $this->language->get($key), $labels);
			foreach (['price', 'quantity'] as $field) {
				foreach (['before', 'after'] as $phase) {
					$header[] = $this->language->get('column_' . $field) . ' / ' . $this->language->get('text_import_' . $phase);
				}
			}
			$header[] = $this->language->get('column_result');
			$header[] = $this->language->get('text_import_reason');
			header('Content-Type: text/csv; charset=utf-8');
			header('Content-Disposition: attachment; filename="check-' . substr($id, 0, 8) . '.csv"');
			header('Cache-Control: private, no-store');
			header('X-Content-Type-Options: nosniff');
			(new Csv())->write('php://output', array_fill(0, count($header), 'text'), $this->reportRows($id), $header);
			$this->db->query('COMMIT');
		} catch (\Throwable $error) {
			$this->db->query('ROLLBACK');
			throw $error;
		}
	}
}
