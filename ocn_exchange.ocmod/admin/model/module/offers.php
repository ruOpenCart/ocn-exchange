<?php
namespace Opencart\Admin\Model\Extension\OcnExchange\Module;

/** OpenCart 4.1 stores both kinds of offer in product_discount. */
class Offers extends \Opencart\System\Engine\Model {
	private const FLAGS = ['discounts' => 0, 'specials' => 1];
	private const DEFAULTS = ['quantity' => 1, 'priority' => 1, 'type' => 'F', 'date_start' => '', 'date_end' => ''];

	public function read(array $ids, int $store, bool $lock): array {
		$ids = array_unique(array_filter(array_map('intval', $ids)));
		if (!$ids) {
			return [];
		}
		sort($ids, SORT_NUMERIC);
		$p = DB_PREFIX;
		$end = $lock ? ' FOR UPDATE' : '';
		$groups = $this->db->query("SELECT customer_group_id FROM {$p}customer_group ORDER BY customer_group_id" . $end)->rows;
		$empty = ['groups' => array_map('intval', array_column($groups, 'customer_group_id')), 'rows' => []];
		$states = array_fill_keys($ids, ['discounts' => $empty, 'specials' => $empty]);
		$sql = "SELECT product_id,special,product_discount_id,customer_group_id,quantity,priority,type,price,date_start,date_end
			FROM {$p}product_discount WHERE product_id IN (" . implode(',', $ids) . ') ORDER BY product_id,product_discount_id';
		foreach ($this->db->query($sql . $end)->rows as $row) {
			$field = $row['special'] ? 'specials' : 'discounts';
			$id = (int)$row['product_id'];
			unset($row['product_id'], $row['special']);
			foreach (['product_discount_id','customer_group_id','quantity','priority'] as $key) {
				$row[$key] = (int)$row[$key];
			}
			$states[$id][$field]['rows'][] = $row;
		}
		return $states;
	}

	public function display(string $field, array $state): string {
		$rows = [];
		foreach ($state['rows'] ?? [] as $row) {
			unset($row['product_discount_id']);
			foreach (['date_start','date_end'] as $name) {
				if ($row[$name] === '0000-00-00') {
					$row[$name] = '';
				}
			}
			$rows[] = $row;
		}
		return json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
	}

	private function date(mixed $value, string $error): string {
		if ($value === '' || $value === '0000-00-00') {
			return '0000-00-00';
		}
		if (!is_string($value) || !preg_match('/^([1-9]\d{3})-(\d\d)-(\d\d)$/D', $value, $match)
			|| !checkdate((int)$match[2], (int)$match[3], (int)$match[1])) {
			throw new \DomainException($error);
		}
		return $value;
	}

	/** Compare DECIMAL(15,4) without binary floating-point conversion. */
	private function units(string $price): string {
		[$integer, $fraction] = explode('.', $price, 2) + [1 => ''];
		return str_pad($integer, 11, '0', STR_PAD_LEFT) . str_pad($fraction, 4, '0');
	}

	public function checkPrice(array $states, string $price): void {
		foreach (self::FLAGS as $field => $flag) {
			foreach ($states[$field]['rows'] ?? [] as $row) {
				if ($row['type'] === 'S' && (str_starts_with($price, '-') || strcmp($this->units($row['price']), $this->units($price)) > 0)) {
					throw new \DomainException('px_' . $field);
				}
			}
		}
	}

	private function amount(mixed $value, string $error): string {
		if ((!is_int($value) && !is_string($value)) || !preg_match('/^(\d{1,11})(?:\.(\d{1,4}))?$/D', (string)$value, $match)) {
			throw new \DomainException($error);
		}
		return (ltrim($match[1], '0') ?: '0') . '.' . str_pad($match[2] ?? '', 4, '0');
	}

	private function identity(array $row): string {
		return implode('|', [$row['customer_group_id'], $row['quantity'], $row['priority'], $row['date_start'], $row['date_end']]);
	}

	public function target(string $field, string $text, array $state, ?string $basePrice = null): array {
		$error = 'px_' . $field;
		if ($text === $this->display($field, $state)) {
			return $state;
		}
		$data = json_decode($text, false, 4);
		if (!is_array($data) || !isset($state['groups'])) {
			throw new \DomainException($error);
		}
		$existing = $windows = $rows = [];
		foreach ($state['rows'] as $old) {
			$key = $this->identity($old);
			if (isset($existing[$key]) || !in_array($old['customer_group_id'], $state['groups'], true)) {
				throw new \DomainException($error);
			}
			$existing[$key] = $old['product_discount_id'];
		}
		$keys = 0;
		foreach ($data as $item) {
			if (!is_object($item)) {
				throw new \DomainException($error);
			}
			$input = (array)$item;
			$keys += count($input);
			$input += self::DEFAULTS;
			if (count($input) !== 7 || !isset($input['price'], $input['customer_group_id'])
				|| !in_array($input['customer_group_id'], $state['groups'], true)
				|| !is_int($input['quantity']) || $input['quantity'] < 1 || $input['quantity'] > 2147483647
				|| !is_int($input['priority']) || $input['priority'] < -2147483648 || $input['priority'] > 2147483647
				|| !in_array($input['type'], ['F','S','P'], true)) {
				throw new \DomainException($error);
			}
			$price = $this->amount($input['price'], $error);
			$start = $this->date($input['date_start'], $error);
			$end = $this->date($input['date_end'], $error);
			if (($end !== '0000-00-00' && $end <= $start)
				|| ($input['type'] === 'P' && strcmp($this->units($price), $this->units('100')) > 0)) {
				throw new \DomainException($error);
			}
			$row = ['customer_group_id' => $input['customer_group_id'], 'quantity' => $input['quantity'],
				'priority' => $input['priority'], 'type' => $input['type'], 'price' => $price, 'date_start' => $start, 'date_end' => $end];
			$windows[$row['customer_group_id'] . ':' . $row['quantity'] . ':' . $row['priority']][] = [$start, $end];
			$rows[] = ['product_discount_id' => $existing[$this->identity($row)] ?? 0] + $row;
		}
		// json_decode silently merges repeated keys, including escaped spellings of the same key.
		if (preg_match_all('/"(?:[^"\\\\]++|\\\\.)*+"\s*:/s', $text) !== $keys) {
			throw new \DomainException($error);
		}
		foreach ($windows as $periods) {
			sort($periods);
			$previous = null;
			foreach ($periods as [$start, $end]) {
				if ($previous !== null && ($previous === '0000-00-00' || $start < $previous)) {
					throw new \DomainException($error);
				}
				$previous = $end;
			}
		}
		// Match the read order. New IDs are assigned only after the batch has been locked.
		usort($rows, static fn($a, $b) => ($a['product_discount_id'] ?: PHP_INT_MAX) <=> ($b['product_discount_id'] ?: PHP_INT_MAX));
		$state['rows'] = $rows;
		if ($basePrice !== null) {
			$this->checkPrice([$field => $state], $basePrice);
		}
		return $state;
	}

	/** Save only the selected list. The caller locks and compares the source before writing. */
	public function write(array $patches, int $store): array {
		$ids = $remove = $insert = $generated = [];
		foreach ($patches as $line => $patch) {
			$id = $ids[$line] = (int)$patch['id'];
			foreach (array_intersect_key($patch['to'], self::FLAGS) as $field => $state) {
				$flag = self::FLAGS[$field];
				$old = array_column($patch['from'][$field]['rows'], null, 'product_discount_id');
				foreach ($state['rows'] as $row) {
					$key = (int)$row['product_discount_id'];
					if (isset($old[$key]) && $old[$key] === $row) {
						unset($old[$key]);
						continue;
					}
					$insert[] = sprintf("(%s,%d,%d,%d,%d,'%s','%s',%d,'%s','%s')",
						$key ?: 'NULL', $id, $row['customer_group_id'], $row['quantity'], $row['priority'],
						$this->db->escape($row['type']), $this->db->escape($row['price']), $flag,
						$this->db->escape($row['date_start']), $this->db->escape($row['date_end']));
				}
				foreach ($old as $key => $unused) {
					$remove[] = "($id,$flag," . (int)$key . ')';
				}
			}
		}
		$table = DB_PREFIX . 'product_discount';
		if ($remove) {
			$this->db->query("DELETE FROM $table WHERE (product_id,special,product_discount_id) IN (" . implode(',', $remove) . ')');
			if ($this->db->countAffected() !== count($remove)) {
				throw new \DomainException('px_changed');
			}
		}
		if ($insert) {
			$this->db->query("INSERT INTO $table (product_discount_id,product_id,customer_group_id,quantity,priority,type,price,special,date_start,date_end)
				VALUES " . implode(',', $insert));
		}
		$actual = $this->read($ids, $store, true);
		foreach ($patches as $line => $patch) {
			foreach (array_intersect_key($patch['to'], self::FLAGS) as $field => $state) {
				$written = $actual[$ids[$line]][$field];
				foreach ($state['rows'] as $index => $row) {
					if (!$row['product_discount_id']) {
						$state['rows'][$index]['product_discount_id'] = $written['rows'][$index]['product_discount_id'] ?? 0;
						$generated[$line][$field] = $written;
					}
				}
				if ($written !== $state) {
					throw new \DomainException('px_changed');
				}
			}
		}
		return $generated;
	}
}
