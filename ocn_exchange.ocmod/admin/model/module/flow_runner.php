<?php
declare(strict_types=1);

namespace Opencart\Admin\Model\Extension\OcnExchange\Module;

use DomainException;
use Ocn\Exchange\Csv;
use Ocn\Exchange\Flow;
use Ocn\Exchange\ImportReader;
use Ocn\Exchange\StreamWriter;
use Ocn\Exchange\XmlExport;

require_once __DIR__ . '/import_job.php';
require_once __DIR__ . '/profile.php';
require_once __DIR__ . '/../../../system/library/exchange/flow.php';
require_once __DIR__ . '/../../../system/library/exchange/import_reader.php';
require_once __DIR__ . '/../../../system/library/exchange/bootstrap.php';
require_once __DIR__ . '/../../../system/library/exchange/xml_export.php';

/** Local uploads only. Import targets stop at the regular comparison screen. */
final class FlowRunner extends \Opencart\System\Engine\Model {
	private const DIR = DIR_STORAGE . 'ocn_exchange/flows/work/';
	private string $error = '';

	public function errorNode(): string {
		return $this->error;
	}

	public function run(array $graph, array $files, array $settings, int $sample, bool $full): array {
		$this->error = '';
		if (!in_array($sample, [10, 50, 100], true)) {
			throw new DomainException('flow_limit');
		}
		$flow = new Flow($graph);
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
		$saved = $sources = [];
		foreach ($inputs as $id => $config) {
			if (!$full && !$files) {
				$sources[$id] = $this->demo();
			} elseif (!isset($files[$id])) {
				$this->error = $id;
				throw new DomainException('flow_input');
			} else {
				$sources[$id] = $this->source($files[$id], $config, $mode === 'categories', $full ? 0 : $sample, $profile, $saved);
			}
		}
		$fields = $output['fields'] ?? [];
		$format = $mode === 'file' ? ($output['format'] ?? 'csv') : 'csv';
		if (!in_array($mode, ['prices','products','categories','file'], true)
			|| !in_array($format, ['csv','xlsx','xml','yml'], true) || !is_array($fields)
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

	/** Keep counts for all nodes and spread the response budget across their first rows. */
	private function trace(array $trace): array {
		$result = [];
		foreach ($trace as $id => $node) {
			$result[$id] = ['count'=>$node['count'], 'rows'=>[]];
		}
		$remaining = 3 * 1024 * 1024 - strlen(json_encode($result, JSON_THROW_ON_ERROR));
		for ($i = 0; $trace; $i++) {
			foreach ($trace as $id => $node) {
				if (!isset($node['rows'][$i])) {
					unset($trace[$id]);
					continue;
				}
				$row = $node['rows'][$i];
				$size = strlen(json_encode($row, JSON_THROW_ON_ERROR)) + 1;
				if ($size > $remaining) {
					unset($trace[$id]);
					continue;
				}
				$result[$id]['rows'][] = $row;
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
					$part = XmlExport::part($format, $fields, [$row], $first, false);
				}
				if (fwrite($file, $part) !== strlen($part)) {
					throw new DomainException('task_storage');
				}
				$first = false;
			}
			if ($format !== 'stage') {
				$end = XmlExport::part($format, $fields, [], false, true);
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
