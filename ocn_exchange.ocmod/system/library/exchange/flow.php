<?php
declare(strict_types=1);

namespace Ocn\Exchange;

use DomainException;
use Generator;

require_once __DIR__ . '/flow_blocks.php';
require_once __DIR__ . '/flow_merge.php';

/** Rows follow one path. Only merges wait for the end of their inputs. */
final class Flow {
	private const MAX = 999999999999999; // DECIMAL(15,4)
	private const SCALE = 10000;
	private const CELL = 32767;
	private string $origin = '';
	private array $nodes = [];
	private array $next = [];
	private array $sources = [];
	private array $merges = [];
	private array $trace = [];
	private string $current = '';

	public function __construct(array $graph, private array $rates = []) {
		foreach (['nodes', 'edges'] as $part) {
			if (!is_array($graph[$part] ?? null) || !array_is_list($graph[$part])) {
				throw new DomainException('flow_graph');
			}
		}
		if (count($graph['nodes']) > 32 || count($graph['edges']) > 62) {
			throw new DomainException('flow_limit');
		}
		$incoming = [];
		$outputs = 0;
		foreach ($graph['nodes'] as $node) {
			$id = $node['id'] ?? null;
			$type = $node['type'] ?? null;
			if (!is_string($id) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_-]{0,63}$/D', $id)
				|| !is_string($type) || (array_key_exists('config', $node) && !is_array($node['config']))) {
				throw new DomainException('flow_graph');
			}
			if (isset($incoming[$id])) {
				throw new DomainException('flow_duplicate');
			}
			$incoming[$id] = 0;
			$this->nodes[$id] = [$type, $this->compile($type, $node['config'] ?? [])];
			if ($type === 'source') {
				$this->sources[$id] = true;
			} elseif ($type === 'output') {
				$outputs++;
			}
		}
		if (!$this->sources || $outputs !== 1) {
			throw new DomainException('flow_graph');
		}
		foreach ($graph['edges'] as $edge) {
			$from = $edge['from'] ?? null;
			$to = $edge['to'] ?? null;
			$port = is_array($edge) && array_key_exists('port', $edge) ? $edge['port'] : 'yes';
			if (!is_string($from) || !is_string($to) || !isset($incoming[$from], $incoming[$to])
				|| ($port !== 'yes' && ($port !== 'no' || $this->nodes[$from][0] !== 'condition'))) {
				throw new DomainException('flow_graph');
			}
			if (isset($this->next[$from][$port])) {
				throw new DomainException('flow_duplicate');
			}
			$this->next[$from][$port] = $to;
			$incoming[$to]++;
		}
		foreach ($this->nodes as $id => [$type]) {
			$degree = match ($type) { 'output' => 0, 'condition' => 2, default => 1 };
			if (count($this->next[$id] ?? []) !== $degree || ($incoming[$id] === 0) !== ($type === 'source')
				|| ($incoming[$id] > 1 && !in_array($type, ['output', 'merge'], true))) {
				throw new DomainException('flow_graph');
			}
		}
		// Topological order guarantees that upstream merges flush first.
		$queue = array_keys($this->sources);
		for ($i = 0; $i < count($queue); $i++) {
			$id = $queue[$i];
			if ($this->nodes[$id][0] === 'merge') {
				$this->merges[] = $id;
			}
			foreach ($this->next[$id] ?? [] as $to) {
				if (--$incoming[$to] === 0) {
					$queue[] = $to;
				}
			}
		}
		if (count($queue) !== count($incoming)) {
			throw new DomainException('flow_graph');
		}
	}

	private function field(mixed $name): void {
		if (!is_string($name) || trim($name) === '' || strlen($name) > 1024
			|| is_numeric($name) || preg_match('/[\x00-\x1f\x7f]/', $name)) {
			throw new DomainException('flow_field');
		}
	}

	private function compile(string $type, array $c): array {
		$fields = match ($type) {
			'source', 'output', 'map' => [],
			'merge' => ['key', 'field'],
			'concat' => ['field', 'left', 'right'],
			'filter', 'condition', 'replace', 'formula', 'plugin', 'text', 'currency', 'dictionary' => ['field'],
			default => throw new DomainException('flow_graph')
		};
		foreach ($fields as $name) {
			$this->field($c[$name] ?? null);
		}
		if ($type === 'map') {
			if (!is_array($c['fields'] ?? null) || !$c['fields'] || count($c['fields']) > 128) {
				throw new DomainException('flow_field');
			}
			$targets = [];
			foreach ($c['fields'] as $from => $to) {
				$this->field($from);
				$this->field($to);
				if (isset($targets[$to])) {
					throw new DomainException('flow_duplicate');
				}
				$targets[$to] = true;
			}
		}
		$literals = match ($type) {
			'filter', 'condition', 'formula' => ['value'],
			'concat' => ['separator'],
			'replace' => ['find', 'value'],
			default => []
		};
		foreach ($literals as $key) {
			if (!is_string($c[$key] ?? null) || strlen($c[$key]) > self::CELL) {
				throw new DomainException('flow_value');
			}
		}
		if (($type === 'merge' && !in_array($c['mode'] ?? null, ['min', 'first'], true))
			|| ($type === 'replace' && $c['find'] === '')) {
			throw new DomainException('flow_value');
		}
		if ($type === 'filter' || $type === 'condition') {
			if (!in_array($c['op'] ?? null, ['gt', 'lt', 'eq', 'ne', 'contains'], true)) {
				throw new DomainException('flow_value');
			}
			if ($c['op'] === 'gt' || $c['op'] === 'lt') {
				$c['value'] = $this->units($c['value']);
			}
		}
		if ($type === 'text' && !in_array($c['op'] ?? '', ['trim','upper','lower'], true)) throw new DomainException('flow_value');
		if ($type === 'plugin') $c['handler'] = FlowBlocks::handler($c['block'] ?? '');
		if ($type === 'dictionary') {
			if (!in_array($c['missing'] ?? '', ['keep','error'], true) || !is_string($c['entries'] ?? null)
				|| strlen($c['entries']) > self::CELL) throw new DomainException('flow_value');
			$c['lookup'] = [];
			foreach (explode("\n", trim($c['entries'])) as $line) {
				$pair = array_map('trim', explode('=', $line, 2));
				if (count($pair) !== 2 || $pair[0] === '' || isset($c['lookup'][$pair[0]])) throw new DomainException('flow_value');
				$c['lookup'][$pair[0]] = $pair[1];
			}
		}
		if ($type === 'currency') {
			$from = $c['from'] ?? '';
			$to = $c['to'] ?? '';
			if ($from === '' && $to === '') {
				$c['num'] = $this->rate($c['value'] ?? '');
				$c['den'] = 100000000;
			} elseif ($this->rates) {
				$c['num'] = $this->rate($this->rates[$to] ?? '');
				$c['den'] = $this->rate($this->rates[$from] ?? '');
			} elseif (!preg_match('/^[A-Z]{3}$/D', $from) || !preg_match('/^[A-Z]{3}$/D', $to)) {
				throw new DomainException('flow_value');
			} else {
				$c['num'] = $c['den'] = 0;
			}
		}
		if ($type === 'formula') {
			unset($c['operand']);
			if (str_starts_with($c['value'], '@') && in_array($c['op'] ?? '', ['mul','div','sub','add','percent','set'], true)) {
				$c['operand'] = substr($c['value'], 1);
				$this->field($c['operand']);
				return $c;
			}
			$c['value'] = match ($c['op'] ?? null) {
				'round' => preg_match('/^[0-4]$/D', $c['value']) ? 10 ** (4 - (int)$c['value']) : throw new DomainException('flow_value'),
				'ending' => preg_match('/^[0-9]{1,4}$/D', $c['value']) ? $c['value'] : throw new DomainException('flow_value'),
				'mul', 'div', 'sub', 'add', 'percent', 'set' => $this->units($c['value']),
				default => throw new DomainException('flow_value')
			};
		}
		return $c;
	}

	private function rate(string $rate): int {
		if (!preg_match('/^([0-9]{1,8})(?:[.,]([0-9]{1,8}))?$/D', $rate, $m)) throw new DomainException('flow_value');
		return (int)($m[1] . str_pad($m[2] ?? '', 8, '0')) ?: throw new DomainException('flow_value');
	}

	// Long division keeps the intermediate product below PHP_INT_MAX.
	private function ratio(int $amount, int $num, int $den): int {
		if (!$den || PHP_INT_SIZE < 8) throw new DomainException('flow_value');
		$q = $r = 0;
		foreach (str_split((string)abs($amount)) as $digit) {
			$r = $r * 10 + (int)$digit * $num;
			$q = $q * 10 + intdiv($r, abs($den));
			if ($q > self::MAX) throw new DomainException('flow_value');
			$r %= abs($den);
		}
		return ($q + (int)($r * 2 >= abs($den))) * (($amount < 0) !== ($den < 0) ? -1 : 1);
	}

	private function units(string $value): int {
		if (PHP_INT_SIZE < 8 || !preg_match('/^([+-]?)([0-9]{1,11})(?:[.,]([0-9]{1,4}))?$/D', trim($value), $m)) {
			throw new DomainException('flow_value');
		}
		return (int)($m[1] . $m[2] . str_pad($m[3] ?? '', 4, '0'));
	}

	private function formula(int $amount, string $op, int|string $value): string {
		if ($op === 'set') {
			$result = $value;
		} elseif ($op === 'div') {
			$result = $this->ratio($amount, self::SCALE, $value);
		} elseif ($op === 'sub') {
			$result = $amount - $value;
		} elseif ($op === 'add') {
			$result = $amount + $value;
		} elseif ($op === 'ending') {
			if ($amount < 0) {
				throw new DomainException('flow_value');
			}
			$step = 10 ** strlen($value) * self::SCALE;
			$result = $amount - $amount % $step + (int)$value * self::SCALE;
			if ($result < $amount) {
				$result += $step;
			}
		} elseif ($op === 'round') {
			$result = intdiv(abs($amount) + intdiv($value, 2), $value) * $value * ($amount < 0 ? -1 : 1);
		} else {
			$scale = $op === 'percent' ? 100 * self::SCALE : self::SCALE;
			$factor = $op === 'percent' ? $scale + $value : $value;
			// Split both operands so even the remainder product fits in 64 bits.
			$a = abs($amount);
			$b = abs($factor);
			if ($b && intdiv($a, $scale) > intdiv(self::MAX, $b)) {
				throw new DomainException('flow_value');
			}
			$result = intdiv($a, $scale) * $b + ($a % $scale) * intdiv($b, $scale)
				+ intdiv(($a % $scale) * ($b % $scale) + intdiv($scale, 2), $scale);
			if (($amount < 0) !== ($factor < 0)) {
				$result = -$result;
			}
		}
		if (abs($result) > self::MAX) {
			throw new DomainException('flow_value');
		}
		$digits = str_pad((string)abs($result), 5, '0', STR_PAD_LEFT);
		return ($result < 0 ? '-' : '') . rtrim(rtrim(substr_replace($digits, '.', -4, 0), '0'), '.');
	}

	private function matches(string $text, array $c): bool {
		return match ($c['op']) {
			'gt' => $this->units($text) > $c['value'],
			'lt' => $this->units($text) < $c['value'],
			'eq' => $text === $c['value'],
			'ne' => $text !== $c['value'],
			'contains' => str_contains($text, $c['value'])
		};
	}

	private function transform(array $row, string $type, array $c): array {
		if ($type === 'map') {
			if (array_diff_key($c['fields'], $row)) {
				throw new DomainException('flow_field');
			}
			$mapped = [];
			foreach ($row as $name => $value) {
				$key = $c['fields'][$name] ?? $name;
				if (isset($mapped[$key])) {
					throw new DomainException('flow_duplicate');
				}
				$mapped[$key] = $value;
			}
			return $mapped;
		}
		$field = $c['field'];
		if ($type === 'plugin') {
			$result = ($c['handler'])($row, $field);
			$this->checkRow($result);
			return $result;
		}
		if ($type === 'formula' && isset($c['operand'])) $c['value'] = $this->units((string)($row[$c['operand']] ?? throw new DomainException('flow_field')));
		if ($type === 'concat') {
			if (!isset($row[$c['left']], $row[$c['right']])) {
				throw new DomainException('flow_field');
			}
			$text = $row[$c['left']] . $c['separator'] . $row[$c['right']];
		} elseif ($type === 'formula' && $c['op'] === 'set') {
			$text = $this->formula(0, 'set', $c['value']);
		} else {
			$text = (string)($row[$field] ?? throw new DomainException('flow_field'));
			if ($type === 'formula') {
				$text = $this->formula($this->units($text), $c['op'], $c['value']);
			} elseif ($type === 'currency') {
				$text = $this->formula(0, 'set', $this->ratio($this->units($text), $c['num'], $c['den']));
			} elseif ($type === 'dictionary') {
				$text = $c['lookup'][$text] ?? ($c['missing'] === 'keep' ? $text : throw new DomainException('flow_value'));
			} elseif ($type === 'text') {
				$text = match ($c['op']) {
					'lower' => mb_strtolower($text, 'UTF-8'),
					'upper' => mb_strtoupper($text, 'UTF-8'),
					'trim' => trim($text)
				};
			} else {
				$growth = strlen($c['value']) - strlen($c['find']);
				if ($growth > 0 && strlen($text) + $growth * substr_count($text, $c['find']) > self::CELL) {
					throw new DomainException('flow_limit');
				}
				$text = str_replace($c['find'], $c['value'], $text);
			}
		}
		if (strlen($text) > self::CELL) {
			throw new DomainException('flow_limit');
		}
		$row[$field] = $text;
		return $row;
	}

	private function collect(FlowMerge $groups, array $row, array $c): void {
		$key = trim((string)($row[$c['key']] ?? throw new DomainException('flow_field')));
		if ($key === '') {
			throw new DomainException('flow_value');
		}
		$score = $c['mode'] === 'min' ? $this->units((string)($row[$c['field']] ?? throw new DomainException('flow_field'))) : 0;
		$groups->add($key, $score, $row, $this->origin);
	}

	private function route(string $id, array $row, int $sample, array &$groups): ?array {
		$start = $id;
		while (true) {
			$this->current = $id;
			[$type, $config] = $this->nodes[$id];
			$port = 'yes';
			if (memory_get_usage(true) > 104857600) {
				throw new DomainException('flow_limit');
			}
			if ($type === 'merge' && $id !== $start) {
				$this->collect($groups[$id], $row, $config);
				return null;
			}
			if ($type === 'condition' || $type === 'filter') {
				$text = $row[$config['field']] ?? throw new DomainException('flow_field');
				if (!$this->matches((string)$text, $config)) {
					if ($type === 'filter') {
						return null;
					}
					$port = 'no';
				}
			} elseif ($type !== 'source' && $type !== 'output' && $type !== 'merge') {
				$row = $this->transform($row, $type, $config);
			}
			if (++$this->trace[$id]['count'] <= $sample) {
				$this->trace[$id]['rows'][] = $row;
				$this->trace[$id]['origins'][] = $this->origin;
			}
			if ($type === 'output') {
				return $row;
			}
			$id = $this->next[$id][$port];
		}
	}

	private function checkRow(mixed $row): void {
		if (!is_array($row) || !$row || count($row) > 128) {
			throw new DomainException('flow_field');
		}
		foreach ($row as $name => $text) {
			$this->field($name);
			if (!is_string($text) && !is_int($text)) {
				throw new DomainException('flow_value');
			}
			if (strlen((string)$text) > self::CELL) {
				throw new DomainException('flow_limit');
			}
		}
	}

	/** @param array<string, iterable<array<string,string|int>>> $sources */
	public function run(array $sources, int $sample = 10): Generator {
		$this->current = '';
		$this->trace = array_fill_keys(array_keys($this->nodes), ['count' => 0, 'rows' => []]);
		if ($sample < 0 || $sample > 100) {
			throw new DomainException('flow_limit');
		}
		if (array_diff_key($sources, $this->sources)) {
			throw new DomainException('flow_graph');
		}
		foreach ($this->sources as $id => $_) {
			$this->current = $id;
			if (!is_iterable($sources[$id] ?? null)) {
				throw new DomainException('flow_graph');
			}
		}
		$groups = [];
		foreach ($this->merges as $id) $groups[$id] = new FlowMerge();
		foreach ($this->sources as $id => $_) {
			$this->current = $id;
			$index = 0;
			foreach ($sources[$id] as $row) {
				$this->origin = $sample ? $id . ':' . ++$index : '';
				$this->checkRow($row);
				$result = $this->route($id, $row, $sample, $groups);
				if ($result !== null) {
					yield $result;
				}
				$this->current = $id;
			}
		}
		foreach ($this->merges as $id) {
			foreach ($groups[$id]->rows() as [$row, $this->origin]) {
				$result = $this->route($id, $row, $sample, $groups);
				if ($result !== null) {
					yield $result;
				}
			}
			unset($groups[$id]);
		}
		$this->current = '';
	}

	public function trace(): array {
		return $this->trace;
	}

	public function errorNode(): string {
		return $this->current;
	}
}
