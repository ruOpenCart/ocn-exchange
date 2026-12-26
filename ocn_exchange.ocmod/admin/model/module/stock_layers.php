<?php
namespace Opencart\Admin\Model\Extension\OcnExchange\Module;

/** Existing option values and direct variants belong to one parent comparison. */
class StockLayers extends \Opencart\System\Engine\Model {
	/**
	 * The stock schema has no indexes on master_id or product_option_value.product_id.
	 * Enumerate the batch first, then lock the identified records by primary key.
	 * A concurrent insert outside that set is never a target of the pending write.
	 */
	private function children(string $table, string $key, string $parent, string $columns, string $list, bool $lock): array {
		$table = DB_PREFIX . $table;
		$select = "SELECT $key, $parent, $columns FROM $table";
		if (!$lock) {
			return $this->db->query("$select WHERE $parent IN ($list) ORDER BY $key")->rows;
		}

		$owners = array_column($this->db->query("SELECT $key, $parent FROM $table WHERE $parent IN ($list) ORDER BY $key")->rows, $parent, $key);
		if (!$owners) {
			return [];
		}
		$ids = implode(',', array_map('intval', array_keys($owners)));
		$rows = $this->db->query("$select FORCE INDEX (PRIMARY) WHERE $key IN ($ids) ORDER BY $key FOR UPDATE")->rows;
		if (array_column($rows, $parent, $key) !== $owners) {
			// Do not continue with a partial set when a row vanished or was reparented.
			throw new \DomainException('px_stock');
		}
		return $rows;
	}

	public function read(array $ids, int $store, bool $lock): array {
		$ids = array_unique(array_filter(array_map('intval', $ids), static fn($id) => $id > 0));
		if (!$ids) {
			return [];
		}
		sort($ids, SORT_NUMERIC);
		$list = implode(',', $ids);
		$p = DB_PREFIX;
		$end = $lock ? ' FOR UPDATE' : '';
		$result = [];
		$sql = "SELECT product_id,subtract FROM {$p}product FORCE INDEX (PRIMARY)
			WHERE product_id IN ($list) AND master_id=0 ORDER BY product_id";
		foreach ($this->db->query($sql . $end)->rows as $row) {
			$result[$row['product_id']] = [
				'options' => ['subtract' => (int)$row['subtract'], 'values' => []],
				'variants' => []
			];
		}
		if (!$result) {
			return [];
		}
		$list = implode(',', array_keys($result));
		$variants = $this->children('product', 'product_id', 'master_id',
			'model,quantity,subtract,price,`variant`,`override`', $list, $lock);
		if ($variants) {
			$children = implode(',', array_map('intval', array_column($variants, 'product_id')));
			$stores = [];
			$sql = "SELECT product_id,store_id FROM {$p}product_to_store FORCE INDEX (PRIMARY)
				WHERE product_id IN ($children) ORDER BY product_id,store_id";
			foreach ($this->db->query($sql . $end)->rows as $row) {
				$stores[$row['product_id']][] = (int)$row['store_id'];
			}
			foreach ($variants as $row) {
				$id = (int)$row['product_id'];
				$override = json_decode($row['override'] ?: '{}', true);
				// Core editVariants preserves quantity, but copies price unless it is overridden.
				$result[$row['master_id']]['variants'][$id] = [
					'quantity' => (int)$row['quantity'], 'subtract' => (int)$row['subtract'],
					'price' => (string)$row['price'], 'own' => is_array($override) && array_key_exists('price', $override),
					'visible' => in_array($store, $stores[$id] ?? [], true), 'stores' => $stores[$id] ?? [],
					'identity' => hash('sha256', json_encode([$row['model'], $row['variant'], $row['override']], JSON_THROW_ON_ERROR))
				];
			}
		}
		$options = $this->children('product_option_value', 'product_option_value_id', 'product_id',
			'product_option_id,option_id,option_value_id,quantity,subtract,price,price_prefix', $list, $lock);
		if ($options) {
			$groups = implode(',', array_unique(array_map('intval', array_column($options, 'product_option_id'))));
			$sql = "SELECT product_option_id,product_id,option_id FROM {$p}product_option FORCE INDEX (PRIMARY)
				WHERE product_option_id IN ($groups) ORDER BY product_option_id";
			$links = array_column($this->db->query($sql . $end)->rows, null, 'product_option_id');
			foreach ($options as $row) {
				$group = (int)$row['product_option_id'];
				$owner = (int)$row['product_id'];
				$id = (int)$row['product_option_value_id'];
				$result[$owner]['options']['values'][$id] = [
					'quantity' => (int)$row['quantity'], 'subtract' => (int)$row['subtract'],
					'price' => (string)$row['price'], 'price_prefix' => $row['price_prefix'],
					'group' => $group, 'option' => (int)$row['option_id'], 'value' => (int)$row['option_value_id'],
					'linked' => isset($links[$group]) && (int)$links[$group]['product_id'] === $owner
						&& (int)$links[$group]['option_id'] === (int)$row['option_id']
				];
			}
		}
		return $result;
	}

	/** Prices are decimal strings. IDs always form the keys of a JSON object. */
	public function display(string $field, array $state): string {
		$result = [];
		if ($field === 'options') {
			foreach ($state['values'] ?? [] as $id => $row) {
				$result[$id] = ['quantity' => $row['quantity'], 'price' => $row['price'], 'price_prefix' => $row['price_prefix']];
			}
		} else {
			foreach ($state as $id => $row) {
				if ($row['visible']) {
					$result[$id] = ['quantity' => $row['quantity']];
					if ($row['own']) {
						$result[$id]['price'] = $row['price'];
					}
				}
			}
		}
		return json_encode((object)$result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
	}

	/** A partial object changes only existing IDs. Never reinterpret a list as a set of IDs. */
	public function target(string $field, string $text, array $state): array {
		$options = $field === 'options';
		$error = $options ? 'px_options' : 'px_variants';
		$object = json_decode($text, false, 4, JSON_BIGINT_AS_STRING);
		if (!is_object($object)) {
			throw new \DomainException($error);
		}
		$rows = $options ? ($state['values'] ?? []) : $state;
		$keys = 0;
		foreach ($object as $id => $patch) {
			if (!preg_match('/^[1-9][0-9]{0,9}$/D', $id) || !isset($rows[$id]) || !is_object($patch) || !(array)$patch) {
				throw new \DomainException($error);
			}
			$row = $rows[$id];
			if ($options ? !$row['linked'] : !$row['visible']) {
				throw new \DomainException($error);
			}
			$keys++;
			foreach ($patch as $name => $value) {
				$keys++;
				if (!is_int($value) && !is_string($value)) {
					throw new \DomainException($error);
				}
				$value = (string)$value;
				if ($name === 'quantity') {
					// A pre-existing negative quantity can pass through an unedited export.
					if ($value === (string)$row['quantity']) {
						continue;
					}
					if (!preg_match('/^(0|[1-9][0-9]{0,9})$/D', $value) || $value > 2147483647) {
						throw new \DomainException('px_quantity_layer');
					}
					$rows[$id]['quantity'] = (int)$value;
				} elseif ($name === 'price' && ($options || $row['own'])) {
					if ($value === $row['price']) {
						continue;
					}
					if (!preg_match('/^(0|[1-9][0-9]{0,10})(?:\.([0-9]{1,4}))?$/D', $value, $match)) {
						throw new \DomainException($error);
					}
					$rows[$id]['price'] = $match[1] . '.' . str_pad($match[2] ?? '', 4, '0');
				} elseif ($options && $name === 'price_prefix' && in_array($value, ['+', '-', $row['price_prefix']], true)) {
					$rows[$id]['price_prefix'] = $value;
				} else {
					throw new \DomainException($error);
				}
			}
			if ($options && $row['price'] !== $rows[$id]['price'] && !in_array($rows[$id]['price_prefix'], ['+', '-'], true)) {
				throw new \DomainException($error);
			}
		}
		// json_decode silently collapses duplicate keys, including escaped equivalents.
		if (preg_match_all('/"(?:[^"\\\\]++|\\\\.)*+"\s*:/s', $text) !== $keys) {
			throw new \DomainException($error);
		}
		if ($options) {
			$state['values'] = $rows;
			return $state;
		}
		return $rows;
	}

	/** The caller has locked and compared all layers, including the parent's quantity. */
	public function write(array $patches, int $store): array {
		foreach (['variants', 'options'] as $field) {
			$options = $field === 'options';
			$table = DB_PREFIX . ($options ? 'product_option_value' : 'product');
			$key = $options ? 'product_option_value_id' : 'product_id';
			$columns = $options ? ['quantity', 'price', 'price_prefix'] : ['quantity', 'price'];
			$assign = $changed = [];
			foreach ($patches as $patch) {
				if (!isset($patch['to'][$field])) {
					continue;
				}
				$from = $patch['from'][$field];
				$to = $patch['to'][$field];
				$before = $options ? $from['values'] : $from;
				$after = $options ? $to['values'] : $to;
				if (array_keys($before) !== array_keys($after)) {
					throw new \DomainException('px_stock');
				}
				foreach ($after as $id => $row) {
					$old = $before[$id];
					if ($old === $row) {
						continue;
					}
					if (isset($changed[$id]) || ($options ? !$old['linked'] : !in_array($store, $old['stores'], true))) {
						throw new \DomainException('px_stock');
					}
					$changed[$id] = (int)$id;
					foreach ($columns as $column) {
						if ($row[$column] === $old[$column]) {
							continue;
						}
						if (!$options && $column === 'price' && !$old['own']) {
							throw new \DomainException('px_variants');
						}
						$assign[$column][] = 'WHEN ' . (int)$id . " THEN '" . $this->db->escape((string)$row[$column]) . "'";
					}
				}
			}
			if ($assign) {
				$updates = [];
				foreach ($assign as $column => $cases) {
					$updates[] = "$column=CASE $key " . implode(' ', $cases) . " ELSE $column END";
				}
				if (!$options) {
					$updates[] = 'date_modified=NOW()';
				}
				$this->db->query("UPDATE $table SET " . implode(',', $updates) . " WHERE $key IN (" . implode(',', $changed) . ')');
				if ($this->db->countAffected() !== count($changed)) {
					throw new \RuntimeException('Unexpected stock layer count');
				}
			}
		}
		return [];
	}
}
