<?php
namespace Opencart\Admin\Model\Extension\OcnExchange\Module;

/** Read-only comparison. The caller checks duplicates across all pages of the import. */
class ImportCheck extends \Opencart\System\Engine\Model {
	private const EMPTY_RESULT = [
		'product_id' => 0, 'status' => 'error', 'reason' => '', 'warning' => '', 'before' => [], 'after' => []
	];

	/** @param array<int,array<string,string>> $rows Mapped cells indexed by source row number. */
	public function check(array $rows, string $key, string $decimal, bool $catalog = false): array {
		if (!in_array($key, ['product_id', 'sku', 'model'], true) || !in_array($decimal, ['.', ','], true)) {
			throw new \InvalidArgumentException('Invalid import options');
		}

		$jobs = $this->jobs($rows);
		$results = $search = [];
		foreach ($rows as $line => $row) {
			$results[$line] = self::EMPTY_RESULT;
			$job = $row['export_id'] ?? '';
			if ($job === '') {
				$results[$line]['warning'] = 'check_external';
			} elseif (!isset($jobs[$job])) {
				$results[$line]['status'] = 'conflict';
				$results[$line]['reason'] = 'check_export';
				continue;
			} elseif (!$jobs[$job]['active']) {
				$results[$line]['warning'] = 'check_expired';
			} elseif ($catalog && $jobs[$job]['legacy'] && (($row['name'] ?? '') !== ''
				|| ($row['status'] ?? '') !== '' || ($row['category'] ?? '') !== '')) {
				// beta.1 did not snapshot catalog fields. Never treat DDL defaults as historical values.
				$results[$line]['status'] = 'conflict';
				$results[$line]['reason'] = 'check_snapshot';
				continue;
			}

			// Only undo the protection added by our own CSV writer for text cells.
			foreach (['sku', 'model'] as $field) {
				$value = $row[$field] ?? '';
				if (($jobs[$job]['csv'] ?? false) && str_starts_with($value, "'")
					&& preg_match('/^(?:[\t\r\n]|\s*[=+@-])/u', substr($value, 1))) {
					$rows[$line][$field] = substr($value, 1);
				}
			}

			$value = $rows[$line][$key] ?? '';
			if (trim($value) === '') {
				$results[$line]['reason'] = 'check_missing_key';
				continue;
			}
			if (($row['product_id'] ?? '') !== '' && (!preg_match('/^[1-9][0-9]{0,9}$/D', $row['product_id']) || $row['product_id'] > 2147483647)) {
				$results[$line]['reason'] = 'check_id';
				continue;
			}
			$search[$line] = $value;
		}

		$matches = $key === 'product_id' ? [] : $this->lookup($key, $search);
		$ids = $pairs = [];
		foreach ($search as $line => $value) {
			$id = $key === 'product_id' ? (int)$value : ($matches[$value] ?? null);
			if (!$id) {
				$results[$line]['status'] = $id === 0 ? 'conflict' : 'error';
				$results[$line]['reason'] = $id === 0 ? 'check_ambiguous' : 'check_not_found';
				continue;
			}
			$ids[$line] = $id;
			$job = $rows[$line]['export_id'] ?? '';
			if ($jobs[$job]['active'] ?? false) {
				$pairs[$job][$id] = $id;
			}
		}

		$products = $this->products($ids);
		$snapshots = $this->snapshots($pairs, $catalog);
		foreach ($ids as $line => $id) {
			$row = $rows[$line];
			$job = $row['export_id'] ?? '';
			if (!isset($products[$id])) {
				$results[$line]['reason'] = 'check_not_found';
				continue;
			}
			if ($catalog && !$products[$id]['master_id'] && isset($snapshots[$job][$id]['details']['options'], $snapshots[$job][$id]['details']['variants'])) {
				$products[$id]['dependent'] = false;
			}
			$result = $this->compare($row, $products[$id], $snapshots[$job][$id] ?? null, $jobs[$job]['active'] ?? false, $decimal);
			if ($catalog && isset($snapshots[$job][$id])) {
				$result['source'] = $snapshots[$job][$id] + $jobs[$job];
			}
			if ($result['status'] === 'changed') {
				require_once __DIR__ . '/change.php';
				$result['identity'] = [
					'model' => $this->text($products[$id]['model']),
					'sku' => Change::skuHash(array_keys($products[$id]['codes'] ?? []))
				];
				$result['key_value'] = $row[$key];
			}
			$results[$line] = $result + ['product_id' => $id] + $results[$line];
		}
		return $results;
	}

	private function jobs(array $rows): array {
		$ids = [];
		foreach ($rows as $row) {
			$id = $row['export_id'] ?? '';
			if (preg_match('/^[0-9a-f]{32}$/D', $id)) {
				$ids[$id] = "'$id'";
			}
		}
		if (!$ids) {
			return [];
		}
		$owner = (int)$this->user->getId();
		$sql = 'SELECT job, config, snapshot_until > UTC_TIMESTAMP() AS active FROM ' . DB_PREFIX
			. "ocn_exchange_export WHERE ready=1 AND user_id=$owner AND job IN (" . implode(',', $ids) . ')';
		$jobs = [];
		foreach ($this->db->query($sql)->rows as $job) {
			$config = json_decode($job['config'], true, flags: JSON_THROW_ON_ERROR);
			if (!$config['template'] && ($config['filters']['entity'] ?? 'products') === 'products') {
				$jobs[$job['job']] = ['legacy' => !isset($config['filters']['entity']), 'language_id' => (int)$config['filters']['language_id'],
					'store_id' => (int)$config['filters']['store_id'], 'active' => (bool)$job['active'], 'csv' => $config['options']['format'] === 'csv'];
			}
		}
		return $jobs;
	}

	private function snapshots(array $pairs, bool $catalog): array {
		if (!$pairs) {
			return [];
		}
		$conditions = [];
		foreach ($pairs as $job => $ids) {
			$conditions[] = "(job='$job' AND product_id IN (" . implode(',', $ids) . '))';
		}
		$result = [];
		$sql = 'SELECT job, product_id, price, quantity, model, sku' . ($catalog ? ',name,status,category' : '') . ' FROM ' . DB_PREFIX . 'ocn_exchange_snapshot WHERE ' . implode(' OR ', $conditions);
		foreach ($this->db->query($sql)->rows as $snapshot) {
			$result[$snapshot['job']][$snapshot['product_id']] = $snapshot;
		}
		if ($catalog) {
			$sql = 'SELECT job,product_id,payload FROM ' . DB_PREFIX . 'ocn_exchange_details WHERE ' . implode(' OR ', $conditions);
			foreach ($this->db->query($sql)->rows as $entry) {
				if (isset($result[$entry['job']][$entry['product_id']])) {
					$result[$entry['job']][$entry['product_id']]['details'] = json_decode($entry['payload'], true, flags: JSON_THROW_ON_ERROR);
				}
			}
		}
		return $result;
	}

	// Compare exact bytes. Multiple copies of a code on the same product count as one match.
	public function lookup(string $key, array $search): array {
		$literals = [];
		foreach ($search as $value) {
			if (mb_strlen($value, 'UTF-8') > ($key === 'model' ? 64 : 255)) {
				continue;
			}
			foreach ([$value, htmlspecialchars($value, ENT_COMPAT, 'UTF-8')] as $form) {
				$literals[$form] = "'" . $this->db->escape($form) . "'";
			}
		}
		if (!$literals) {
			return [];
		}
		$field = $key === 'sku' ? 'value' : 'model';
		$source = $key === 'sku' ? "product_code WHERE code='SKU' AND" : 'product WHERE';
		$sql = "SELECT CAST($field AS BINARY) AS identifier, MIN(product_id) AS first_id, MAX(product_id) AS last_id FROM "
			. DB_PREFIX . "$source $field IN (" . implode(',', $literals) . ") GROUP BY CAST($field AS BINARY)";
		$matches = [];
		foreach ($this->db->query($sql)->rows as $match) {
			$value = $this->text($match['identifier']);
			$id = (int)$match['first_id'];
			$matches[$value] = $id === (int)$match['last_id'] && ($matches[$value] ?? $id) === $id ? $id : 0;
		}
		return $matches;
	}

	private function text(string $value): string {
		return html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}

	private function products(array $ids): array {
		if (!$ids) {
			return [];
		}
		$list = implode(',', array_unique($ids));
		$p = DB_PREFIX;
		$sql = "SELECT p.product_id, p.master_id, p.model, p.price, p.quantity, (p.master_id <> 0 OR p.product_id IN
			(SELECT master_id FROM {$p}product WHERE master_id IN ($list)) OR p.product_id IN
			(SELECT product_id FROM {$p}product_option_value WHERE subtract=1 AND product_id IN ($list))) AS dependent
			FROM {$p}product p WHERE p.product_id IN ($list)";
		$products = array_column($this->db->query($sql)->rows, null, 'product_id');
		$sql = "SELECT product_id, value FROM {$p}product_code WHERE code='SKU' AND product_id IN ($list)";
		foreach ($this->db->query($sql)->rows as $code) {
			if (isset($products[$code['product_id']])) {
				$products[$code['product_id']]['codes'][$this->text($code['value'])] = true;
			}
		}
		return $products;
	}

	private function compare(array $row, array $product, ?array $snapshot, bool $active, string $decimal): array {
		$model = $this->text($product['model']);
		$sku = $row['sku'] ?? '';
		if (($row['product_id'] ?? '') !== '' && (int)$row['product_id'] !== (int)$product['product_id']
			|| ($row['model'] ?? '') !== '' && $row['model'] !== $model
			|| $sku !== '' && !isset($product['codes'][$sku])) {
			return ['status' => 'conflict', 'reason' => 'check_mismatch'];
		}
		if ($product['dependent']) {
			return ['status' => 'skipped', 'reason' => 'check_dependent'];
		}
		if ($active && (!$snapshot || $snapshot['model'] !== $model
			|| $snapshot['sku'] !== '' && (!isset($product['codes'][$snapshot['sku']]) || $sku !== '' && $sku !== $snapshot['sku']))) {
			return ['status' => 'conflict', 'reason' => 'check_snapshot'];
		}

		$before = ['price' => (string)$product['price'], 'quantity' => (string)$product['quantity']];
		$after = $before;
		$conflicts = [];
		foreach ($before as $field => $current) {
			$value = trim($row[$field] ?? '');
			if ($value === '') {
				continue;
			}
			// A negative balance already present in our export may be left untouched.
			if ($field === 'quantity' && $snapshot && $value === (string)$snapshot['quantity']) {
				continue;
			}
			$value = $this->normalize($field, $value, $decimal);
			if ($value === null) {
				return ['status' => 'error', 'reason' => 'check_' . $field, 'before' => $before];
			}
			if ($value === $current || ($snapshot && $value === (string)$snapshot[$field])) {
				continue;
			}
			if ($snapshot && $current !== (string)$snapshot[$field]) {
				$conflicts[] = $field;
			}
			$after[$field] = $value;
		}
		$status = $conflicts ? 'conflict' : ($before === $after ? 'unchanged' : 'changed');
		$reason = $conflicts ? 'check_changed_' . implode('_', $conflicts) : '';
		return compact('status', 'reason', 'before', 'after');
	}

	public function normalize(string $field, string $value, string $decimal): ?string {
		if ($field === 'quantity') {
			if (!preg_match('/^[0-9]+$/D', $value)) {
				return null;
			}
			$digits = ltrim($value, '0') ?: '0';
			return strlen($digits) <= 10 && (int)$digits <= 2147483647 ? $digits : null;
		}

		$point = preg_quote($decimal, '/');
		if (!preg_match('/^([0-9]+)(?:' . $point . '([0-9]{1,4}))?$/D', $value, $parts)) {
			return null;
		}
		$whole = ltrim($parts[1], '0') ?: '0';
		return strlen($whole) <= 11 ? $whole . '.' . str_pad($parts[2] ?? '', 4, '0') : null;
	}
}
