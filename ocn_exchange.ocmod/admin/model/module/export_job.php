<?php
namespace Opencart\Admin\Model\Extension\OcnExchange\Module;

use Ocn\Exchange\Csv;
use Ocn\Exchange\Xlsx;

require_once __DIR__ . '/detail_fields.php';
require_once __DIR__ . '/product_layers.php';

class ExportJob extends \Opencart\System\Engine\Model {
	private const PAGE = 500;
	private const XLSX_CELLS = 30000;
	private const XLSX_BYTES = 4194304;

	public function install(): void {
		DetailFields::install($this->db);
		$p = DB_PREFIX . 'ocn_exchange_';
		$this->db->query("CREATE TABLE IF NOT EXISTS {$p}export (
			job CHAR(32) CHARACTER SET ascii PRIMARY KEY, user_id INT NOT NULL, config MEDIUMTEXT NOT NULL,
			last_id INT NOT NULL DEFAULT 0, processed INT NOT NULL DEFAULT 0, ready TINYINT NOT NULL DEFAULT 0,
			created DATETIME NOT NULL, file_until DATETIME NOT NULL, snapshot_until DATETIME NOT NULL,
			INDEX(file_until), INDEX(snapshot_until)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		$this->db->query("CREATE TABLE IF NOT EXISTS {$p}snapshot (
			job CHAR(32) CHARACTER SET ascii NOT NULL, product_id INT NOT NULL,
			price DECIMAL(15,4) NOT NULL, quantity INT NOT NULL, model VARCHAR(64) NOT NULL,
			sku VARCHAR(255) NOT NULL, name VARCHAR(255) NOT NULL, status TINYINT NOT NULL,
			category MEDIUMTEXT NOT NULL, PRIMARY KEY(job,product_id),
			FOREIGN KEY(job) REFERENCES {$p}export(job) ON DELETE CASCADE
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		$this->db->query("CREATE TABLE IF NOT EXISTS {$p}part (
			job CHAR(32) CHARACTER SET ascii NOT NULL, seq INT NOT NULL, payload MEDIUMBLOB NOT NULL,
			PRIMARY KEY(job,seq), FOREIGN KEY(job) REFERENCES {$p}export(job) ON DELETE CASCADE
		) ENGINE=InnoDB");
	}

	public function uninstall(): void {
		foreach (['part', 'details', 'snapshot', 'export'] as $table) {
			$this->db->query('DROP TABLE IF EXISTS ' . DB_PREFIX . 'ocn_exchange_' . $table);
		}
	}

	public function start(array $settings, array $config): array {
		DetailFields::checkAccess($this->user, array_keys($config['options']['header']));
		if ($config['options']['format'] === 'xlsx' && ($config['total'] + 1) * count($config['options']['header']) > (($config['options']['writer'] ?? 'auto') === 'simple' ? self::XLSX_CELLS : 1000128)) {
			throw new \DomainException('error_xlsx_limit');
		}
		$p = DB_PREFIX . 'ocn_exchange_';
		// The OpenCart MySQLi connection disables foreign key checks, so cleanup must be explicit.
		foreach (['part' => 'file_until', 'snapshot' => 'snapshot_until', 'details' => 'snapshot_until'] as $table => $expiry) {
			$this->db->query("DELETE FROM {$p}{$table} WHERE job IN (SELECT job FROM {$p}export WHERE {$expiry} <= UTC_TIMESTAMP()) LIMIT 5000");
		}
		$this->db->query("DELETE FROM {$p}export WHERE file_until <= UTC_TIMESTAMP() AND snapshot_until <= UTC_TIMESTAMP()
			AND NOT EXISTS (SELECT 1 FROM {$p}part p WHERE p.job={$p}export.job)
			AND NOT EXISTS (SELECT 1 FROM {$p}details d WHERE d.job={$p}export.job)
			AND NOT EXISTS (SELECT 1 FROM {$p}snapshot s WHERE s.job={$p}export.job) LIMIT 20");
		$id = bin2hex(random_bytes(16));
		$owner = (int)$this->user->getId();
		$json = $this->db->escape(json_encode($config, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
		$days = (int)$settings['file_days'];
		$snap = (int)$settings['snapshot_days'];
		$this->db->query("INSERT INTO {$p}export SET job='$id', user_id=$owner, config='$json', created=UTC_TIMESTAMP(),
			file_until=DATE_ADD(UTC_TIMESTAMP(), INTERVAL $days DAY), snapshot_until=DATE_ADD(UTC_TIMESTAMP(), INTERVAL $snap DAY)");
		return ['job' => $id, 'total' => $config['total'], 'processed' => 0, 'done' => false];
	}

	private function owned(string $id, bool $lock): array {
		$p = DB_PREFIX . 'ocn_exchange_';
		$owner = (int)$this->user->getId();
		$row = $this->db->query("SELECT * FROM {$p}export WHERE job='$id' AND user_id=$owner AND file_until > UTC_TIMESTAMP()" . ($lock ? ' FOR UPDATE' : ''))->row;
		if (!$row) {
			throw new \DomainException('error_export_job');
		}
		$row['config'] = json_decode($row['config'], true, flags: JSON_THROW_ON_ERROR);
		$row['config']['filters']['entity'] ??= 'products';
		DetailFields::checkAccess($this->user, array_keys($row['config']['options']['header']));
		$categories = $row['config']['filters']['entity'] === 'categories'
			|| !empty($row['config']['filters']['category_id']) || isset($row['config']['options']['header']['category']);
		if ($categories && !$this->user->hasPermission('access', 'catalog/category')) {
			throw new \DomainException('error_permission');
		}
		$store = (int)$row['config']['filters']['store_id'];
		if ($store && !$this->db->query('SELECT store_id FROM ' . DB_PREFIX . 'store WHERE store_id=' . $store)->num_rows) {
			throw new \DomainException('error_export_job');
		}
		return $row;
	}

	public function cancel(string $id): array {
		$this->db->query('START TRANSACTION');
		try {
			$job = $this->owned($id, true);
			if ($job['ready']) {
				throw new \DomainException('error_export_job');
			}
			foreach (['part', 'details', 'snapshot', 'export'] as $table) {
				$this->db->query('DELETE FROM ' . DB_PREFIX . "ocn_exchange_{$table} WHERE job='$id'");
			}
			$this->db->query('COMMIT');
		} catch (\Throwable $error) {
			$this->db->query('ROLLBACK');
			throw $error;
		}
		return ['cancelled' => true];
	}

	public function step(string $id): array {
		$this->db->query('START TRANSACTION');
		try {
			$job = $this->owned($id, true);
			if (!$job['ready']) {
				$job = $this->page($job);
			}
			$this->db->query('COMMIT');
		} catch (\Throwable $error) {
			$this->db->query('ROLLBACK');
			throw $error;
		}
		return ['job' => $id, 'processed' => (int)$job['processed'], 'total' => $job['config']['total'], 'done' => (bool)$job['ready']];
	}

	private function page(array $job): array {
		$id = $job['job'];
		$config = $job['config'];
		$options = $config['options'];
		$p = DB_PREFIX . 'ocn_exchange_';
		$fields = array_values(array_intersect(DetailFields::ALL, array_keys($options['header'])));
		$limit = $fields ? 100 : self::PAGE;
		$rows = $config['template'] ? [] : $this->model_extension_ocn_exchange_module_export_catalog->products(
			$config['filters'], (int)$job['last_id'], $config['max_id'], $limit
		);
		$details = $snapshots = [];
		if ($fields && $rows) {
			$this->load->model('extension/ocn_exchange/module/product_details');
			$details = $this->model_extension_ocn_exchange_module_product_details->read(
				array_column($rows, 'product_id'), (int)$config['filters']['language_id'], (int)$config['filters']['store_id'], false, $fields
			);
			$details = (new ProductLayers($this->registry))->export($details, array_column($rows, 'product_id'),
				$fields, (int)$config['filters']['store_id']);
		}
		$values = $data = [];
		$seq = (int)$job['processed'];
		foreach ($rows as $row) {
			if (isset($row['category_id'])) {
				$job['last_id'] = (int)$row['category_id'];
				$data[] = array_map(static fn($key) => $row[$key], array_keys($options['header']));
				continue;
			}
			$job['last_id'] = (int)$row['product_id'];
			if ($fields) {
				$extra = $details[$job['last_id']] ?? [];
				if (array_diff($fields, array_keys($extra))) {
					throw new \DomainException('error_export_changed');
				}
				$row = $extra + $row;
				$json = json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
				if (strlen($json) > 24576) {
					throw new \DomainException('error_details_limit');
				}
				$snapshots[] = "('$id'," . $job['last_id'] . ",'" . $this->db->escape($json) . "')";
			}
			$base = [$row['price'], $row['quantity'], $row['model'], $row['sku'], $row['name'], $row['status'], $row['category']];
			$escaped = array_map(fn($v) => $this->db->escape($v), $base);
			$values[] = "('$id'," . $job['last_id'] . ",'" . implode("','", $escaped) . "')";
			$row['export_id'] = $id;
			$data[] = array_map(static fn($key) => $row[$key], array_keys($options['header']));
		}
		if ($values) {
			$this->db->query("INSERT INTO {$p}snapshot (job,product_id,price,quantity,model,sku,name,status,category) VALUES " . implode(',', $values));
		}
		if ($snapshots) {
			$this->db->query("INSERT INTO {$p}details (job,product_id,payload) VALUES " . implode(',', $snapshots));
		}
		$job['processed'] = $seq + count($rows);
		$job['ready'] = (int)(count($rows) < $limit || $job['last_id'] >= $config['max_id']);
		if ($job['processed'] > $config['total'] || ($job['ready'] && $job['processed'] !== $config['total'])) {
			throw new \DomainException('error_export_changed');
		}
		if (in_array($options['format'], ['xml', 'yml'], true)) {
			require_once DIR_EXTENSION . 'ocn_exchange/system/library/exchange/xml_export.php';
			$this->part($id, $seq, \Ocn\Exchange\XmlExport::part(
				$options['format'], array_keys($options['header']), $data, $seq === 0, (bool)$job['ready']
			));
		} elseif ($options['format'] === 'csv') {
			$file = $this->render($options, $data, $seq === 0);
			$this->part($id, $seq, $seq ? substr($file, 3) : $file);
		} else {
			$chunk = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
			$bytes = $this->db->query("SELECT SUM(OCTET_LENGTH(payload)) AS bytes FROM {$p}part WHERE job='$id'")->row['bytes'];
			$size = (int)$bytes + strlen($chunk);
			$writer = $options['writer'] ?? 'auto';
			if ($size > ($writer === 'simple' ? self::XLSX_BYTES : 33554432)) {
				throw new \DomainException('error_xlsx_limit');
			}
			$this->part($id, $seq, $chunk);
			if ($job['ready']) {
				$options['stream'] = $writer === 'stream' || ($writer === 'auto' && ($size > self::XLSX_BYTES
					|| ($config['total'] + 1) * count($options['header']) > self::XLSX_CELLS || $config['template']));
				$file = $this->render($options, $this->cells($id), true);
				$this->db->query("DELETE FROM {$p}part WHERE job='$id'");
				for ($offset = 0; $offset < strlen($file); $offset += 524288) {
					$this->part($id, intdiv($offset, 524288), substr($file, $offset, 524288));
				}
			}
		}
		$this->db->query("UPDATE {$p}export SET processed=" . $job['processed'] . ', ready=' . $job['ready'] .
			', last_id=' . (int)$job['last_id'] . " WHERE job='$id'");
		return $job;
	}

	private function part(string $id, int $seq, string $content): void {
		$this->db->query('INSERT INTO ' . DB_PREFIX . "ocn_exchange_part (job,seq,payload) VALUES ('$id',$seq,UNHEX('" . bin2hex($content) . "'))");
	}

	private function parts(string $id): \Generator {
		$after = -1;
		while ($row = $this->db->query('SELECT seq,payload FROM ' . DB_PREFIX .
			"ocn_exchange_part WHERE job='$id' AND seq>$after ORDER BY seq LIMIT 1")->row) {
			$after = (int)$row['seq'];
			yield $row['payload'];
		}
	}

	private function cells(string $id): \Generator {
		foreach ($this->parts($id) as $part) {
			yield from json_decode($part, true, flags: JSON_THROW_ON_ERROR);
		}
	}

	private function render(array $options, iterable $data, bool $first): string {
		require_once DIR_EXTENSION . 'ocn_exchange/system/library/exchange/bootstrap.php';
		$types = array_map(static fn($key) => match ($key) {
			'price' => 'decimal', 'quantity' => 'stock', 'product_id' => 'integer', default => 'text'
		}, array_keys($options['header']));
		if (!empty($options['stream'])) {
			$path = tempnam(sys_get_temp_dir(), 'ocnx');
			if (!$path) {
				throw new \DomainException('error_export_job');
			}
			try {
				(new \Ocn\Exchange\StreamWriter())->write($path, $types, $data, array_values($options['header']));
				clearstatcache(true, $path);
				$size = filesize($path);
				if (!$size || $size > 8388608) {
					throw new \DomainException('error_xlsx_limit');
				}
				$content = file_get_contents($path);
				if ($content === false || strlen($content) !== $size) {
					throw new \DomainException('error_export_job');
				}
				return $content;
			} finally {
				if (is_file($path)) {
					unlink($path);
				}
			}
		}
		$writer = $options['format'] === 'xlsx' ? new Xlsx() :
			new Csv($options['delimiter'] === 'tab' ? "\t" : $options['delimiter'], 'UTF-8', $options['decimal']);
		return $writer->render($types, $data, $first ? array_values($options['header']) : []);
	}

	public function download(string $id): void {
		$job = $this->owned($id, false);
		if (!$job['ready']) {
			throw new \DomainException('error_export_job');
		}
		$format = $job['config']['options']['format'];
		$name = $job['config']['template'] ? 'template' : $job['config']['filters']['entity'];
		$mime = match ($format) {
			'csv' => 'text/csv; charset=utf-8',
			'xml', 'yml' => 'application/xml; charset=utf-8',
			default => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
		};
		header('Content-Type: ' . $mime);
		header('Content-Disposition: attachment; filename="' . $name . '-' . substr($id, 0, 8) . '.' . $format . '"');
		header('Cache-Control: private, no-store');
		header('X-Content-Type-Options: nosniff');
		foreach ($this->parts($id) as $content) {
			echo $content;
		}
	}
}
