<?php
namespace Opencart\Admin\Model\Extension\OcnExchange\Module;

require_once __DIR__ . '/detail_fields.php';
require_once __DIR__ . '/supplier.php';

use Ocn\Exchange\ImportReader;
use Ocn\Exchange\Csv;

/** Staging and comparison only. No writes to any catalog table. */
class ImportJob extends \Opencart\System\Engine\Model {
	private const PAGE = 250;
	private const STATUSES = ['changed', 'unchanged', 'error', 'conflict', 'skipped'];
	private const KEYS = ['product_id', 'sku', 'model'];
	private const FIELDS = [
		'prices' => ['product_id','sku','model','price','quantity','export_id'],
		'products' => ['supplier_sku','product_id','sku','model','name','price','quantity','export_id','status','category', ...DetailFields::ALL],
		'categories' => ['category_id','category_path','name','parent_id','parent_path','status']
	];
	private const ALIASES = [
		'category_id' => ['category id', 'id категории'],
		'category_path' => ['category path', 'путь категории'],
		'name' => ['name','название','наименование'],
		'parent_id' => ['parent id','id родителя'],
		'parent_path' => ['parent path','путь родителя'],
		'status' => ['status','статус'],
		'category' => ['category','категория'],
		'product_id' => ['id', 'product id', 'id товара', 'код товара'],
		'sku' => ['sku', 'артикул (sku)', 'артикул'],
		'model' => ['model', 'модель'],
		'options' => ['options','опции'],
		'variants' => ['variants','варианты'],
		'discounts' => ['discounts','скидки'],
		'specials' => ['specials','акции'],
		'translations' => ['translations','переводы'],
		'image' => ['image','main image','основное изображение'],
		'images' => ['images','additional images','дополнительные изображения'],
		'attributes' => ['attributes','характеристики'],
		'downloads' => ['downloads','download ids','загрузки','id загрузок'],
		'manufacturer' => ['manufacturer','производитель'],
		'meta_title' => ['meta title','мета-тег title'],
		'meta_description' => ['meta description','мета-тег description'],
		'meta_keyword' => ['meta keyword','meta keywords','мета-тег keywords'],
		'seo_keyword' => ['seo keyword','ключевое слово seo'],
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
			priority INT NOT NULL DEFAULT 0, model_hash BINARY(32) NULL, sku_hash BINARY(32) NULL,
			seo_key VARCHAR(191) NULL, INDEX by_seo(job,seo_key),
			PRIMARY KEY(job,line), INDEX(job,status,line), INDEX(job,product_id), INDEX(job,key_hash),
			INDEX(job,model_hash), INDEX(job,sku_hash), INDEX(job,priority,line)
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

	private function mode(mixed $mode): string {
		if (!is_string($mode) || !isset(self::FIELDS[$mode])) {
			throw new \DomainException('catalog_mapping');
		}
		if ($mode === 'categories' && !$this->user->hasPermission('access', 'catalog/category')) {
			throw new \DomainException('error_permission');
		}
		return $mode;
	}

	public function template(array $data): void {
		$mode = $this->mode($data['mode'] ?? '');
		if ($mode === 'products' && Supplier::active($data)) {
			$mode = 'supplier';
		}
		$fields = match ($mode) {
			'supplier' => ['supplier_sku', 'supplier_price', 'quantity', 'supplier_category'],
			'products' => ['model','sku','name','price','quantity','category','status', ...DetailFields::ALL],
			'categories' => ['category_path','name','parent_id','parent_path','status','category_id'],
			default => self::FIELDS['prices']
		};
		if ($mode === 'products' && !$this->user->hasPermission('access', 'catalog/download')) {
			$fields = array_values(array_diff($fields, ['downloads']));
		}
		$header = array_map(fn($field) => $this->language->get('column_' . $field), $fields);
		$format = $data['format'] ?? 'xlsx';
		if ($format === 'xml' || $format === 'yml') {
			if ($mode === 'categories' && $format === 'yml') {
				throw new \DomainException('error_reader_format');
			}
			require_once DIR_EXTENSION . 'ocn_exchange/system/library/exchange/xml_export.php';
			header('Content-Type: application/xml; charset=utf-8');
			header('Content-Disposition: attachment; filename="template-' . $mode . '.' . $format . '"');
			header('Cache-Control: private, no-store');
			header('X-Content-Type-Options: nosniff');
			echo \Ocn\Exchange\XmlExport::part($format, $fields, [], true, true);
			return;
		}
		$format = $format === 'csv' ? 'csv' : 'xlsx';
		$mime = $format === 'csv' ? 'text/csv; charset=utf-8' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
		require_once DIR_EXTENSION . 'ocn_exchange/system/library/exchange/bootstrap.php';
		$writer = $format === 'csv' ? new Csv() : new \Ocn\Exchange\StreamWriter();
		header('Content-Type: ' . $mime);
		header('Content-Disposition: attachment; filename="template-' . $mode . '.' . $format . '"');
		header('Cache-Control: private, no-store');
		if ($format === 'xlsx' && $mode === 'products' && ($data['book'] ?? '') === '1') {
			$prices = array_map(fn($key) => $this->language->get('column_' . $key), self::FIELDS['prices']);
			$writer->writeSheets('php://output', [
				['name'=>'Products', 'header'=>$header, 'types'=>[], 'rows'=>[]],
				['name'=>'Prices', 'header'=>$prices, 'types'=>[], 'rows'=>[]]
			]);
		} else {
			$writer->write('php://output', [], [], $header);
		}
	}

	public function upload(array $file, array $data, array $settings): array {
		// OpenCart Request::clean converts PHP upload status codes to strings.
		if (!in_array($file['error'] ?? null, [UPLOAD_ERR_OK, '0'], true) || !is_uploaded_file($file['tmp_name'])) {
			throw new \DomainException('error_import_upload');
		}
		return $this->stage($file, $data, $settings);
	}

	/** Internal dry run on a private file. A flow may already have mapped the supplier's original headers. */
	public function scheduled(string $path, int $profile, array $data, array $settings, array $sourceProfile = []): array {
		$preview = $this->stage(['tmp_name'=>$path, 'name'=>'supplier.' . $data['format']], $data, $settings);
		$params = array_intersect_key($data, array_flip(['mode','store_id','language_id','mapping','key','decimal','supplier']));
		$params['profile_id'] = $profile;
		$state = $this->process('start', $preview['job'], $preview['revision'], $params, $sourceProfile);
		$ref = ['job'=>$state['job'], 'revision'=>$state['revision']];
		while (!$state['done']) {
			$state = $this->process('step', $ref['job'], $ref['revision'], []);
		}
		$summary = $this->process('results', $ref['job'], $ref['revision'], [])['summary'];
		return $ref + ['rows'=>array_sum($summary), 'issues'=>$summary['error'] + $summary['conflict']];
	}

	private function stage(array $file, array $data, array $settings): array {
		require_once DIR_EXTENSION . 'ocn_exchange/system/library/exchange/import_reader.php';
		$format = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
		$delimiter = $data['delimiter'] ?? ';';
		$encoding = $data['encoding'] ?? 'UTF-8';
		$reader = new ImportReader($file['tmp_name'], $format, $delimiter, $encoding, ($data['mode'] ?? '') === 'categories');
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
			$data['sheet'] = $data['sheet'] ?? $first;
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
		// beta.1 jobs only compared prices and quantities. Preserve stored JSON for pending confirmations.
		$job['config'] = json_decode($job['config'], true, flags: JSON_THROW_ON_ERROR) + ['mode' => 'prices', 'profile' => ''];
		$this->mode($job['config']['mode']);
		if ($job['phase'] !== 'preview') {
			DetailFields::checkAccess($this->user, $job['config']['mapping'] ?? []);
		}
		return $job;
	}

	public function process(string $action, string $id, string $revision, array $data, array $sourceProfile = []): array {
		$this->db->query('START TRANSACTION');
		try {
			$job = $this->owned($id, $action === 'results');
			if ($job['phase'] === 'submitted' && $action !== 'results') {
				throw new \DomainException('error_import_job');
			}
			if ($action !== 'preview' && !hash_equals($job['revision'], $revision)) {
				throw new \DomainException('error_import_job');
			}
			// A different XML root requires a fresh upload, even with manual mapping.
			if (in_array($job['config']['format'] ?? '', ['xml', 'yml'], true)
				&& in_array($action, ['preview', 'start'], true) && isset($data['mode'])
				&& (($job['config']['mode'] === 'categories') !== ($data['mode'] === 'categories'))) {
				throw new \DomainException('error_reader_format');
			}
			$response = match ($action) {
				'preview' => $this->preview($id, $job['config'], $data),
				'start' => $this->start($id, $job, $data, $sourceProfile),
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

	private function guess(string $name, bool $supplier): string {
		$value = mb_strtolower(trim(str_replace('_', ' ', $name)), 'UTF-8');
		if ($supplier) {
			switch ($value) {
				case 'supplier sku': case 'external sku': case 'артикул поставщика': case 'внешний артикул': case 'sku поставщика':
					return 'supplier_sku';
				case 'закупочная цена': case 'purchase price': case 'cost':
					return 'price';
				case 'категория поставщика': case 'supplier category':
					return 'category';
			}
		}
		foreach (self::ALIASES as $field => $aliases) {
			if (in_array($value, $aliases, true)) {
				return $field;
			}
		}
		return '';
	}

	private function headers(string $id, int $sheet, int $header): array {
		$head = $this->db->query('SELECT cells FROM ' . DB_PREFIX . "ocn_exchange_input WHERE job='$id' AND sheet=$sheet AND line=$header")->row;
		if (!$head) {
			throw new \DomainException('error_import_header');
		}
		return json_decode($head['cells'], true, flags: JSON_THROW_ON_ERROR);
	}

	private function preview(string $id, array $config, array $data): array {
		$sheet = filter_var($data['sheet'] ?? 0, FILTER_VALIDATE_INT);
		$header = filter_var($data['header'] ?? 1, FILTER_VALIDATE_INT);
		if (in_array($config['format'], ['xml', 'yml'], true) && $header !== 1) {
			throw new \DomainException('error_import_header');
		}
		if ($sheet === false || !isset($config['sheets'][$sheet]) || !$header || $header < 1) {
			throw new \DomainException('error_import_header');
		}
		$p = DB_PREFIX . 'ocn_exchange_input';
		$where = "job='$id' AND sheet=$sheet";
		$columns = $this->headers($id, $sheet, $header);
		$mode = $this->mode($data['mode'] ?? $config['mode'] ?? 'prices');
		$supplier = $mode === 'products' && Supplier::active($data);
		$mapping = array_map(function($column) use ($mode, $supplier) {
			$field = $this->guess($column, $supplier);
			if ($field === 'downloads' && !$this->user->hasPermission('access', 'catalog/download')) {
				return '';
			}
			return in_array($field, self::FIELDS[$mode], true) ? $field : '';
		}, $columns);
		$info = $this->db->query("SELECT COUNT(*) AS total,MAX(width) AS widest FROM $p WHERE $where AND line>$header")->row;
		$total = (int)$info['total'];
		$rows = [];
		foreach ($this->db->query("SELECT line,cells FROM $p WHERE $where AND line>$header ORDER BY line LIMIT 20")->rows as $row) {
			$rows[] = ['number' => (int)$row['line'], 'cells' => json_decode($row['cells'], true, flags: JSON_THROW_ON_ERROR)];
		}
		unset($config['key'], $config['decimal'], $config['supplier_rules']);
		$config = array_replace($config, compact('sheet', 'header', 'mapping', 'columns', 'mode', 'total'), ['widest' => (int)$info['widest']]);
		$revision = $this->resetJob($id, $config, 'preview');
		return ['job' => $id, 'sheets' => $config['sheets']] + compact('revision', 'sheet', 'header', 'columns', 'mapping', 'rows', 'total');
	}

	private function start(string $id, array $job, array $data, array $sourceProfile): array {
		$config = $job['config'];
		$mapping = $data['mapping'] ?? [];
		$mode = $this->mode($data['mode'] ?? $config['mode']);
		$key = $mode === 'categories' ? 'category_id' : ($data['key'] ?? '');
		if ($mode !== 'prices') {
			$store = filter_var($data['store_id'] ?? '', FILTER_VALIDATE_INT);
			$language = filter_var($data['language_id'] ?? '', FILTER_VALIDATE_INT);
			if ($store === false || $store < 0 || !$language || $language < 1) {
				throw new \DomainException('catalog_scope');
			}
			$config['store_id'] = $store;
			$config['language_id'] = $language;
		}
		if ($mode === 'categories' && $config['total'] > 2000) {
			throw new \DomainException('catalog_limit');
		}
		$decimal = $config['format'] !== 'csv' ? '.' : ($data['decimal'] ?? '.');
		if (!$config['total'] || $config['widest'] > count($config['mapping'])) {
			throw new \DomainException('error_import_structure');
		}
		if (!is_array($mapping) || !array_is_list($mapping) || count($mapping) !== count($config['mapping'])
			|| ($mode !== 'categories' && $key !== 'supplier_sku' && !in_array($key, self::KEYS, true)) || !in_array($decimal, ['.', ','], true)) {
			throw new \DomainException('catalog_mapping');
		}
		$used = [];
		foreach ($mapping as $index => $field) {
			if (!is_string($field) || ($field !== '' && (!in_array($field, self::FIELDS[$mode], true) || isset($used[$field])))) {
				throw new \DomainException('catalog_mapping');
			}
			if ($field !== '') {
				$used[$field] = $index;
			}
		}
		if ($mode === 'categories' ? !array_intersect(['category_id','category_path','name'], array_keys($used)) :
			(!isset($used[$key]) || !array_intersect(['price','quantity','status','name','category', ...DetailFields::ALL], array_keys($used)))) {
			throw new \DomainException('catalog_mapping');
		}
		DetailFields::checkAccess($this->user, $mapping);
		if (isset($used['category']) && !$this->user->hasPermission('access', 'catalog/category')) {
			throw new \DomainException('error_permission');
		}
		$this->load->model('extension/ocn_exchange/module/profile');
		$config['columns'] ??= $this->headers($id, $config['sheet'], $config['header']);
		[$profile, $saved] = $this->model_extension_ocn_exchange_module_profile->importSettings(
			(int)($data['profile_id'] ?? 0), $sourceProfile['columns'] ?? $config['columns']
		);
		unset($config['supplier_rules']);
		if ($sourceProfile) {
			// Only the internal runner supplies this snapshot, never the request payload.
			if ($sourceProfile !== $saved || !Supplier::active($saved) || $mode !== 'products' || $key !== 'supplier_sku'
				|| $mapping !== array_values(array_diff($saved['mapping'], [''])) || $mapping !== $config['columns']
				|| (string)$config['store_id'] !== $saved['store_id'] || (string)$config['language_id'] !== $saved['language_id']
				|| $decimal !== ($saved['decimal'] ?? '.')) {
				throw new \DomainException('supplier_profile_changed');
			}
			$config['supplier_rules'] = Supplier::compile($saved);
		} elseif (Supplier::active($saved) || Supplier::active($data) || isset($used['supplier_sku'])) {
			$rules = array_intersect_key($data, array_flip(Supplier::SETTINGS));
			foreach ($rules as $field => $value) {
				if (!is_string($value)) {
					throw new \DomainException('supplier_map_invalid');
				}
				$rules[$field] = str_replace("\r\n", "\n", html_entity_decode($value, ENT_COMPAT, 'UTF-8'));
			}
			$rules += compact('mode', 'key', 'mapping', 'decimal');
			$rules += ['language_id'=>(string)($config['language_id'] ?? ''), 'store_id'=>(string)($config['store_id'] ?? '')];
			if ($saved) {
				foreach (['format','sheet','header'] as $field) {
					$rules[$field] = (string)$config[$field];
				}
				if ($config['format'] === 'csv') {
					$rules += array_intersect_key($config, ['encoding'=>true, 'delimiter'=>true]);
				}
				if (!Supplier::active($saved)) {
					throw new \DomainException('supplier_profile_changed');
				}
				foreach ($rules as $field => $value) {
					if ($value !== ($saved[$field] ?? '')) {
						throw new \DomainException('supplier_profile_changed');
					}
				}
				$rules = $saved;
			}
			if (!Supplier::active($rules)) {
				throw new \DomainException('catalog_mapping');
			}
			$config['supplier_rules'] = Supplier::compile($rules);
		}
		$config = array_replace($config, compact('key', 'decimal', 'mapping', 'mode', 'profile'));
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
		$mode = $config['mode'];
		$limit = $mode === 'categories' ? 2000 : ($mode === 'products' ? 100 : self::PAGE);
		foreach ($this->db->query("SELECT line,cells FROM {$p}input WHERE job='$id' AND sheet=$sheet AND line>$last ORDER BY line LIMIT " . $limit)->rows as $row) {
			$last = (int)$row['line'];
			$cells = json_decode($row['cells'], true, flags: JSON_THROW_ON_ERROR);
			foreach ($config['mapping'] as $i => $field) {
				if ($field !== '') {
					$rows[$last][$field] = $cells[$i] ?? '';
				}
			}
			$bytes += strlen($row['cells']);
			if ($mode === 'categories' && $bytes > 2097152) {
				throw new \DomainException('catalog_limit');
			}
			if ($mode !== 'categories' && $bytes > 524288) {
				break;
			}
		}
		if (!$rows) {
			throw new \DomainException('error_import_job');
		}
		$model = ['prices'=>'import_check','categories'=>'category_exchange','products'=>'product_exchange'][$mode];
		$this->load->model('extension/ocn_exchange/module/' . $model);
		if (isset($config['supplier_rules'])) {
			$this->load->model('extension/ocn_exchange/module/import_check');
			[$mapped, $results] = Supplier::prepare($rows, $config['supplier_rules'], $config['decimal'],
				$this->model_extension_ocn_exchange_module_import_check);
			if ($mapped) {
				$results += $this->model_extension_ocn_exchange_module_product_exchange->check($mapped,
					['key'=>'product_id', 'decimal'=>'.'] + $config);
			}
			ksort($results);
		} else {
			$results = $mode === 'prices'
				? $this->model_extension_ocn_exchange_module_import_check->check($rows, $config['key'], $config['decimal'])
				: $this->{'model_extension_ocn_exchange_module_' . $model}->check($rows, $config);
		}
		$values = [];
		$insert = "INSERT INTO {$p}result (job,line,product_id,key_value,key_hash,status,reason,warning,comparison,priority,model_hash,sku_hash,seo_key) VALUES ";
		foreach ($results as $line => $result) {
			$key = $rows[$line][$config['key']] ?? '';
			if (isset($config['supplier_rules'])) {
				$key = trim($key);
			}
			if ($mode === 'categories' && $key === '') {
				$key = $rows[$line]['category_path'] ?? $rows[$line]['name'] ?? '';
			}
			$result += ['reason'=>'', 'warning'=>'', 'before'=>[], 'after'=>[], 'product_id'=>0];
			$hash = trim($key) === '' ? 'NULL' : "UNHEX('" . hash('sha256', $key) . "')";
			$value = $this->db->escape($key);
			$product = (int)$result['product_id'];
			$comparison = ['before' => $result['before'], 'after' => $result['after']];
			if ($mode !== 'prices') {
				$comparison += ['meta' => $result['meta'] ?? [], 'new' => $result['status'] === 'new'];
			} elseif (isset($result['identity'])) {
				$comparison += ['identity' => $result['identity'], 'key' => $config['key'], 'key_value' => $result['key_value']];
			}
			if ($mode === 'products') {
				$comparison['missing'] = array_values(array_filter(DetailFields::ALL,
					static fn($field) => isset($rows[$line][$field]) && trim($rows[$line][$field]) === ''));
				if (strlen(json_encode($comparison, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) > 30720) {
					$result['status'] = 'error';
					$result['reason'] = 'error_details_limit';
					$comparison = ['before'=>[], 'after'=>[], 'missing'=>$comparison['missing']];
				}
			}
			$json = $this->json($comparison);
			$priority = (int)($result['order'] ?? 0);
			$extra = '';
			foreach (['model','sku'] as $field) {
				$code = $result['after'][$field] ?? '';
				$extra .= $mode === 'products' && $result['status'] === 'new' && $code !== '' ? ",UNHEX('" . hash('sha256', $code) . "')" : ',NULL';
			}
			$seo = $result['after']['seo_keyword'] ?? '';
			$extra .= $mode === 'products' && in_array($result['status'], ['changed','new'], true)
				&& $seo !== '' && $seo !== ($result['before']['seo_keyword'] ?? '')
				? ",'" . $this->db->escape(basename($seo)) . "'" : ',NULL';
			$values[] = "('$id',$line,$product,'$value',$hash,'{$result['status']}','{$result['reason']}','{$result['warning']}','$json',$priority$extra)";
			if (count($values) >= 100) {
				$this->db->query($insert . implode(',', $values));
				$values = [];
			}
		}
		if ($values) {
			$this->db->query($insert . implode(',', $values));
		}
		$processed = (int)$job['processed'] + count($rows);
		$done = $processed === $config['total'];
		if ($done) {
			// The same target may occur in different batches. Flag all occurrences, including the first.
			$duplicates = ['product_id' => '>0'];
			if ($mode !== 'categories') {
				$duplicates['key_hash'] = 'IS NOT NULL';
			}
			if ($mode === 'products') {
				$duplicates += ['seo_key'=>'IS NOT NULL','sku_hash'=>'IS NOT NULL','model_hash'=>'IS NOT NULL'];
			}
			foreach ($duplicates as $field => $condition) {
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
			unset($row['identity'], $row['key'], $row['key_value'], $row['meta']);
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
		$mode = $job['config']['mode'];
		$statuses = $mode === 'prices' ? self::STATUSES : [...self::STATUSES, 'new'];
		if (!in_array($job['phase'], ['ready', 'submitted'], true) || ($status !== '' && !in_array($status, $statuses, true))) {
			throw new \DomainException('error_import_job');
		}
		$p = DB_PREFIX . 'ocn_exchange_result';
		$summary = array_fill_keys($statuses, 0);
		$external = 0;
		foreach ($this->db->query("SELECT status,COUNT(*) AS total,SUM(warning<>'') AS warnings FROM $p WHERE job='$id' GROUP BY status")->rows as $count) {
			$summary[$count['status']] = (int)$count['total'];
			$external += (int)$count['warnings'];
		}
		$total = $status === '' ? array_sum($summary) : $summary[$status];
		$pages = max(1, (int)ceil($total / 50));
		$page = max(1, min($pages, (int)($data['page'] ?? 1)));
		$rows = $this->readRows("job='$id'" . ($status === '' ? '' : " AND status='$status'"), ($page - 1) * 50, 50);
		$response = compact('summary', 'external', 'pages', 'page', 'rows', 'mode');
		if (($data['review'] ?? '') === '1') {
			// Use this revision's compiled rules, even if the supplier profile has since changed.
			$config = $job['config'];
			$rules = $config['supplier_rules'] ?? [];
			if (!$rules || !$this->user->hasPermission('access', 'extension/ocn_exchange/profile')
				|| !$this->user->hasPermission('access', 'extension/ocn_exchange/schedule')
				|| !$this->user->hasPermission('modify', 'extension/ocn_exchange/schedule')
				|| ($rules['paths'] && !$this->user->hasPermission('access', 'catalog/category'))) {
				throw new \DomainException('error_permission');
			}
			$review = array_intersect_key($config, array_flip(['profile','store_id','language_id','header','encoding','delimiter','format']));
			$review += array_intersect_key($rules, array_flip(['markup','rounding','step']));
			foreach (['sku_map'=>'codes','category_map'=>'paths'] as $key=>$map) {
				$lines = [];
				foreach ($rules[$map] as $externalKey=>$internalId) {
					$lines[] = $externalKey . '=' . $internalId;
				}
				$review[$key] = implode("\n", $lines);
			}
			$response['review'] = $review;
		}
		return $response;
	}

	private function reportRows(string $id, array $fields): \Generator {
		$last = 0;
		while ($batch = $this->readRows("job='$id' AND line>$last", 0, self::PAGE)) {
			foreach ($batch as $row) {
				$last = $row['number'];
				$values = [];
				foreach ($fields as $field) {
					array_push($values, (string)($row['before'][$field] ?? ''), (string)($row['after'][$field] ?? ''));
				}
				if ($fields === DetailFields::REPORT) {
					$values[] = implode(' | ', array_map(fn($field) => $this->language->get('column_' . $field), $row['missing'] ?? []));
				}
				yield [(string)$last, $row['key_value'], (string)($row['product_id'] ?: ''), ...$values,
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
			$mode = $this->mode($job['config']['mode']);
			$fields = match ($mode) {
				'categories' => ['name','category_path','status'],
				'products' => DetailFields::REPORT,
				default => ['price','quantity']
			};
			$labels = ['text_import_row', 'text_import_key', $mode === 'categories' ? 'column_category_id' : 'column_product_id'];
			$header = array_map(fn($key) => $this->language->get($key), $labels);
			foreach ($fields as $field) {
				foreach (['before', 'after'] as $phase) {
					$header[] = $this->language->get('column_' . $field) . ' / ' . $this->language->get('text_import_' . $phase);
				}
			}
			if ($mode === 'products') {
				$header[] = $this->language->get('column_missing_details');
			}
			$header[] = $this->language->get('column_result');
			$header[] = $this->language->get('text_import_reason');
			header('Content-Type: text/csv; charset=utf-8');
			header('Content-Disposition: attachment; filename="check-' . substr($id, 0, 8) . '.csv"');
			header('Cache-Control: private, no-store');
			header('X-Content-Type-Options: nosniff');
			(new Csv())->write('php://output', array_fill(0, count($header), 'text'), $this->reportRows($id, $fields), $header);
			$this->db->query('COMMIT');
		} catch (\Throwable $error) {
			$this->db->query('ROLLBACK');
			throw $error;
		}
	}
}
