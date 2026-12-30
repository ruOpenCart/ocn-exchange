<?php
declare(strict_types=1);

namespace Opencart\Admin\Model\Extension\OcnExchange\Module;

use DomainException;
use Ocn\Exchange\Csv;
use Ocn\Exchange\Flow;
use Ocn\Exchange\FlowImages;
use Ocn\Exchange\FlowJson;
use Ocn\Exchange\ImportReader;
use Ocn\Exchange\StreamWriter;
use Ocn\Exchange\XmlExport;

require_once __DIR__ . '/import_job.php';
require_once __DIR__ . '/profile.php';
require_once __DIR__ . '/flow_catalog.php';
require_once __DIR__ . '/../../../system/library/exchange/flow_images.php';
require_once __DIR__ . '/../../../system/library/exchange/flow_json.php';
require_once __DIR__ . '/../../../system/library/exchange/flow.php';
require_once __DIR__ . '/../../../system/library/exchange/import_reader.php';
require_once __DIR__ . '/../../../system/library/exchange/bootstrap.php';
require_once __DIR__ . '/../../../system/library/exchange/xml_export.php';

/** Import targets stop at the regular comparison screen. */
final class FlowRunner extends \Opencart\System\Engine\Model {
	private const DIR = DIR_STORAGE . 'ocn_exchange/flows/work/';
	private string $error = '';

	public function errorNode(): string {
		return $this->error;
	}

	public function currencies(): array {
		$rates = [];
		foreach ($this->db->query('SELECT code,CAST(value AS DECIMAL(15,8)) AS value FROM ' . DB_PREFIX . 'currency WHERE status=1 AND value>0 ORDER BY code')->rows as $row) {
			$rates[$row['code']] = (string)$row['value'];
		}
		return $rates;
	}

	public function run(array $graph, array $files, array $settings, int $sample, bool $full, bool $confirmImages = false, ?callable $progress = null): array {
		$this->error = '';
		if (!in_array($sample, [10, 50, 100], true)) {
			throw new DomainException('flow_limit');
		}
		$rates = is_array($graph['nodes'] ?? null) && in_array('currency', array_column($graph['nodes'], 'type'), true)
			? $this->currencies() : [];
		$flow = new Flow($graph, $rates);
		$inputs = [];
		foreach ($graph['nodes'] as $node) {
			if ($node['type'] === 'source') {
				$inputs[$node['id']] = $node['config'] ?? [];
			} elseif ($node['type'] === 'output') {
				$output = $node['config'] ?? [];
				$this->error = $node['id'];
			}
		}
		$mode = $output['mode'] ?? 'prices';
		$profile = filter_var(($output['profile_id'] ?? '') === '' ? 0 : $output['profile_id'], FILTER_VALIDATE_INT);
		if ($profile === false || $profile < 0 || ($profile && (count($inputs) !== 1 || $mode !== 'products'))) {
			throw new DomainException('catalog_profile_invalid');
		}
		// Narrow price/stock runs need no descriptions, codes or category relations.
		$basic = ['product_id','price','quantity','model','status','date_added','date_modified','manufacturer_id','image'];
		$narrow = $full && is_array($output['fields'] ?? null) && !array_diff($output['fields'], $basic);
		foreach ($graph['nodes'] as $node) {
			if (!$narrow || in_array($node['type'], ['source','output'], true)) continue;
			$c = $node['config'] ?? [];
			if (!in_array($node['type'], ['formula','currency','condition','filter','merge'], true)
				|| !in_array($c['field'] ?? '', $basic, true) || !in_array($c['key'] ?? 'product_id', $basic, true)
				|| str_starts_with($c['value'] ?? '', '@')) $narrow = false;
		}
		$saved = $sources = [];
		$demo = !$full && !$files && !in_array('catalog', array_column($inputs, 'format'), true);
		foreach ($inputs as $id => $config) {
			if (($config['format'] ?? '') === 'catalog') {
				if ($profile || isset($files[$id])) {
					$this->error = $id;
					throw new DomainException('flow_input');
				}
				$sources[$id] = (new FlowCatalog($this->registry))->rows($config, $full ? 0 : $sample, $narrow);
			} elseif ($demo) {
				$sources[$id] = $this->demo();
			} elseif (!isset($files[$id])) {
				$this->error = $id;
				throw new DomainException('flow_input');
			} else {
				$sources[$id] = $this->source($files[$id], $config, $mode === 'categories', $full ? 0 : $sample, $profile, $saved);
			}
			if ($progress) {
				$sources[$id] = $this->report($sources[$id], $progress, count($sources) - 1, count($inputs));
			}
		}
		$fields = $output['fields'] ?? [];
		$format = $mode === 'file' ? ($output['format'] ?? 'csv') : 'csv';
		if (!in_array($mode, ['prices','products','categories','file'], true)
			|| !in_array($format, ['csv','xlsx','xml','yml','json'], true) || !is_array($fields)
			|| !array_is_list($fields) || count($fields) > 128 || ($full && !$fields)) {
			throw new DomainException('flow_field');
		}
		$seen = [];
		foreach ($fields as $field) {
			if (!is_string($field) || !preg_match('/^[\pL_][\pL\pN_.-]{0,127}$/uD', $field) || isset($seen[$field])) {
				throw new DomainException('flow_field');
			}
			$seen[$field] = true;
		}
		$count = 0;
		$result = [];
		$rows = $flow->run($sources, $sample);
		if (in_array($output['download_images'] ?? false, [true, 1, '1'], true)) {
			if ($mode !== 'products' || !array_intersect(['image','images'], $fields)) {
				throw new DomainException('flow_field');
			}
			if ($full && !$confirmImages) {
				throw new DomainException('flow_image_confirm');
			}
			if (!$this->user->hasPermission('modify', 'catalog/product')) {
				throw new DomainException('error_permission');
			}
			$images = new FlowImages();
			$rows = $images->rows($rows, $fields, $full);
		}
		try {
			if (!$full) {
				// Discover source columns even before the user has mapped the output fields.
				foreach ($rows as $_) {
					$count++;
				}
			} else {
				$path = $this->temporary();
				$table = $this->table($rows, $fields, $count);
				$this->write($path, $mode === 'file' ? $format : 'stage', $fields, $table);
				if (!$count) {
					throw new DomainException('flow_input');
				}
				if ($mode === 'file') {
					$result = ['download'=>$path, 'format'=>$format];
				} else {
					$data = [
						'format'=>'csv', 'mapping'=>$fields, 'mode'=>$mode, 'key'=>$output['key'] ?? 'product_id',
						'store_id'=>$output['store_id'] ?? 0, 'language_id'=>$output['language_id'] ?? '',
						'decimal'=>$saved['decimal'] ?? $output['decimal'] ?? '.'
					];
					if (isset($images)) {
						$images->save();
					}
					$result = (new ImportJob($this->registry))->scheduled($path, $profile, $data, $settings, $saved);
				}
			}
		} catch (DomainException $e) {
			$this->error = $flow->errorNode() ?: $this->error;
			throw $e;
		} finally {
			if (isset($path) && !isset($result['download']) && is_file($path)) {
				unlink($path);
			}
		}
		$this->error = '';
		return $result + ['trace'=>$this->trace($flow->trace()), 'rows'=>$count, 'issues'=>0];
	}

	/** Each source has an equal share of the reading phase. Avoid a second pass to count rows. */
	private function report(iterable $rows, callable $progress, int $index, int $total): \Generator {
		$count = 0;
		foreach ($rows as $row) {
			if ($count % 500 === 0) {
				$progress(10 + (int)(75 * ($index + $count / ($count + 10000)) / $total));
			}
			$count++;
			yield $row;
		}
		$progress(10 + (int)(75 * ($index + 1) / $total));
	}

	/** Keep counts for all nodes and spread the response budget across their first rows. */
	private function trace(array $trace): array {
		$result = [];
		foreach ($trace as $id => $node) {
			$result[$id] = ['count'=>$node['count'], 'rows'=>[], 'origins'=>[]];
		}
		$remaining = 3 * 1024 * 1024 - strlen(json_encode($result, JSON_THROW_ON_ERROR));
		for ($i = 0; $trace; $i++) {
			foreach ($trace as $id => $node) {
				if (!isset($node['rows'][$i])) {
					unset($trace[$id]);
					continue;
				}
				$row = $node['rows'][$i];
				$origin = $node['origins'][$i];
				$size = strlen(json_encode([$row, $origin], JSON_THROW_ON_ERROR)) + 2;
				if ($size > $remaining) {
					unset($trace[$id]);
					continue;
				}
				$result[$id]['rows'][] = $row;
				$result[$id]['origins'][] = $origin;
				$remaining -= $size;
			}
		}
		return $result;
	}

	private function demo(): \Generator {
		for ($i = 1; $i <= 10; $i++) {
			yield [
				'product_id'=>(string)$i, 'sku'=>"SKU-$i", 'model'=>"M-$i", 'name'=>"Demo $i",
				'price'=>(string)(80 + 20 * $i), 'quantity'=>$i % 5 ? (string)$i : '0'
			];
		}
	}

	private function source(array $file, array $config, bool $categories, int $limit, int $profile, array &$saved): \Generator {
		$sheet = filter_var($config['sheet'] ?? 0, FILTER_VALIDATE_INT);
		$header = filter_var($config['header'] ?? 1, FILTER_VALIDATE_INT);
		$delimiter = $config['delimiter'] ?? ';';
		$encoding = $config['encoding'] ?? 'UTF-8';
		$format = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
		if (($config['format'] ?? '') === 'json' && $format !== 'json') {
			throw new DomainException('flow_input');
		}
		if ($format === 'json') {
			if ($profile || $sheet !== 0 || $header !== 1) {
				throw new DomainException('flow_input');
			}
			foreach ((new FlowJson())->rows($file['tmp_name']) as $row) {
				yield $row;
				if ($limit && --$limit === 0) {
					return;
				}
			}
			return;
		}
		if ($sheet === false || $sheet < 0 || $header < 1 || !is_string($delimiter) || !is_string($encoding)
			|| (in_array($format, ['xml','yml'], true) && $header !== 1)) {
			throw new DomainException('flow_input');
		}
		$reader = new ImportReader($file['tmp_name'], $format, $delimiter, $encoding, $categories);
		$columns = [];
		$count = 0;
		foreach ($reader->rows($sheet) as $line => $cells) {
			if ($line < $header) {
				continue;
			}
			if ($line === $header) {
				if ($profile) {
					[, $saved] = (new Profile($this->registry))->importSettings($profile, $cells);
					if (!Supplier::active($saved) || $format !== $saved['format'] || $sheet !== (int)($saved['sheet'] ?? 0)
						|| $header !== (int)($saved['header'] ?? 1) || ($format === 'csv' &&
							($delimiter !== ($saved['delimiter'] ?? ';') || $encoding !== ($saved['encoding'] ?? 'UTF-8')))) {
						throw new DomainException('supplier_profile_changed');
					}
					$columns = $saved['mapping'];
				} else {
					$columns = array_map('trim', $cells);
					if (in_array('', $columns, true) || count(array_unique($columns)) !== count($columns)) {
						throw new DomainException('error_import_header');
					}
				}
				continue;
			}
			if (!$columns || array_diff(array_slice($cells, count($columns)), [''])) {
				throw new DomainException('error_import_structure');
			}
			if (!array_diff($cells, [''])) {
				continue;
			}
			$row = [];
			foreach ($columns as $index => $field) {
				if ($field !== '') {
					$row[$field] = $cells[$index] ?? '';
				}
			}
			yield $row;
			if ($limit && ++$count >= $limit) {
				return;
			}
		}
		if (!$columns) {
			throw new DomainException('error_import_header');
		}
	}

	private function table(iterable $rows, array $fields, int &$count): \Generator {
		foreach ($rows as $row) {
			$values = [];
			foreach ($fields as $field) {
				if (!isset($row[$field])) {
					throw new DomainException('flow_field');
				}
				$values[] = (string)$row[$field];
			}
			$count++;
			yield $values;
		}
	}

	private function temporary(): string {
		if (!is_dir(self::DIR) && !@mkdir(self::DIR, 0700, true) && !is_dir(self::DIR)) {
			throw new DomainException('task_storage');
		}
		$path = self::DIR . bin2hex(random_bytes(16)) . '.tmp';
		$file = fopen($path, 'xb');
		if (!$file) {
			throw new DomainException('task_storage');
		}
		fclose($file);
		return $path;
	}

	/** Private staging must preserve negative stock and identifiers starting with +, = or @. */
	private function csvLine(array $values): string {
		return '"' . implode('";"', str_replace('"', '""', $values)) . "\"\r\n";
	}

	private function write(string $path, string $format, array $fields, iterable $rows): void {
		if ($format === 'csv' || $format === 'xlsx') {
			$writer = $format === 'csv' ? new Csv() : new StreamWriter(self::DIR);
			$writer->write($path, array_fill(0, count($fields), 'text'), $rows, $fields);
			return;
		}
		$file = fopen($path, 'wb');
		if (!$file) {
			throw new DomainException('task_storage');
		}
		try {
			$first = true;
			$bytes = 0;
			foreach ($rows as $row) {
				if ($format === 'stage') {
					$part = ($first ? $this->csvLine($fields) : '') . $this->csvLine($row);
					$bytes += strlen($part);
					if ($bytes > 8388608) {
						throw new DomainException('flow_limit');
					}
				} else {
					$part = $format === 'json'
						? ($first ? '[' : ',') . json_encode(array_combine($fields, $row), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
						: XmlExport::part($format, $fields, [$row], $first, false);
				}
				if (fwrite($file, $part) !== strlen($part)) {
					throw new DomainException('task_storage');
				}
				$first = false;
			}
			if ($format !== 'stage') {
				$end = $format === 'json' ? ']' : XmlExport::part($format, $fields, [], false, true);
				if (fwrite($file, $end) !== strlen($end)) {
					throw new DomainException('task_storage');
				}
			}
			if (!fflush($file)) {
				throw new DomainException('task_storage');
			}
		} finally {
			fclose($file);
		}
	}
}
