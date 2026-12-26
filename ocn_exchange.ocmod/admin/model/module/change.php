<?php
namespace Opencart\Admin\Model\Extension\OcnExchange\Module;

/** The caller owns the READ COMMITTED transaction, log, checkpoint and post-commit cache invalidation. */
class Change extends \Opencart\System\Engine\Model {
	/** Hash distinct decoded SKU values, independent of DB order and duplicate code rows. */
	public static function skuHash(array $codes): string {
		$codes = array_values(array_unique(array_map('strval', $codes), SORT_STRING));
		sort($codes, SORT_STRING);
		return hash('sha256', json_encode($codes, JSON_THROW_ON_ERROR));
	}

	/**
	 * Only verified server-side comparisons are accepted. Input and output are keyed by source line.
	 * Every changed field on a line must pass before the product joins a write batch.
	 */
	public function apply(array $rows, bool $rollback, bool $preview): array {
		if (!$rows) {
			return [];
		}
		$ids = array_map(static fn(array $row): int => (int)$row['product_id'], $rows);
		$counts = array_count_values($ids);
		$sorted = array_keys($counts);
		sort($sorted, SORT_NUMERIC);
		$list = implode(',', $sorted);
		$p = DB_PREFIX;
		$lock = $preview ? '' : ' FOR UPDATE';

		// Lock only the selected product IDs in primary-key order, not the full catalog.
		$sql = "SELECT product_id, master_id, model, price, quantity FROM {$p}product FORCE INDEX (PRIMARY)
			WHERE product_id IN ($list) ORDER BY product_id" . $lock;
		$products = array_column($this->db->query($sql)->rows, null, 'product_id');

		$stores = $codes = [];
		$sql = "SELECT product_id, store_id FROM {$p}product_to_store FORCE INDEX (PRIMARY)
			WHERE product_id IN ($list) ORDER BY product_id, store_id" . $lock;
		foreach ($this->db->query($sql)->rows as $store) {
			$stores[$store['product_id']][] = (int)$store['store_id'];
		}
		$sql = "SELECT product_id, value FROM {$p}product_code FORCE INDEX (product_id)
			WHERE product_id IN ($list) AND code='SKU' ORDER BY product_id, product_code_id" . $lock;
		foreach ($this->db->query($sql)->rows as $code) {
			$codes[$code['product_id']][] = html_entity_decode($code['value'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
		}

		// Foreign relationships and alternate keys lack suitable indexes on stock OpenCart.
		// Read them after acquiring the product locks, without locking unrelated product rows.
		$sql = "SELECT master_id AS id FROM {$p}product WHERE master_id IN ($list)
			UNION SELECT product_id AS id FROM {$p}product_option_value WHERE product_id IN ($list) AND subtract=1";
		$dependent = array_fill_keys(array_column($this->db->query($sql)->rows, 'id'), true);
		$matches = $this->matches($rows);

		$results = $batches = [];
		foreach ($rows as $line => $row) {
			$id = $ids[$line];
			$currentStores = $stores[$id] ?? [];
			$product = $products[$id] ?? null;
			$reason = '';
			if (!$product) {
				$reason = 'change_missing';
			} elseif ($counts[$id] > 1) {
				$reason = 'change_duplicate';
			} elseif ($product['master_id'] || (isset($dependent[$id]) && empty($row['layers']['stock']))) {
				$reason = 'change_dependent';
			} elseif (isset($row['stores']) && $row['stores'] !== $currentStores) {
				$reason = 'change_stores';
			} elseif (($row['identity']['model'] ?? null) !== html_entity_decode($product['model'], ENT_QUOTES | ENT_HTML5, 'UTF-8')
				|| ($row['identity']['sku'] ?? null) !== self::skuHash($codes[$id] ?? [])) {
				$reason = 'change_identity';
			} elseif (($row['key'] ?? 'product_id') !== 'product_id'
				&& ($matches[$row['key']][$row['key_value'] ?? ''] ?? null) !== $id) {
				$reason = 'change_key';
			} else {
				$from = $rollback ? $row['after'] : $row['before'];
				$to = $rollback ? $row['before'] : $row['after'];
				$changes = [];
				foreach (['price', 'quantity'] as $field) {
					if (!isset($from[$field], $to[$field])) {
						$reason = 'change_invalid';
						break;
					}
					if ($from[$field] === $to[$field]) {
						continue;
					}
					if ((string)$product[$field] !== $from[$field]) {
						$reason = 'change_' . $field;
						break;
					}
					if (!$this->valid($field, $to[$field], $rollback)) {
						$reason = 'change_invalid';
						break;
					}
					$changes[$field] = $to[$field];
				}
				if (!$reason && !$changes) {
					$reason = 'change_invalid';
				}
				if (!$reason && !$preview) {
					$batches[implode(',', array_keys($changes))][$id] = $changes;
				}
			}
			$results[$line] = [
				'status' => $reason ? 'conflict' : ($preview ? 'ready' : 'applied'),
				'reason' => $reason,
				'stores' => $currentStores,
				'current' => $product ? ['price' => (string)$product['price'], 'quantity' => (string)$product['quantity']] : []
			];
		}

		foreach ($batches as $batch) {
			$this->write($batch);
		}
		return $results;
	}

	private function matches(array $rows): array {
		$search = $matches = [];
		foreach ($rows as $row) {
			if (in_array($row['key'] ?? '', ['model', 'sku'], true) && trim($row['key_value'] ?? '') !== '') {
				$search[$row['key']][] = $row['key_value'];
			}
		}
		if ($search) {
			$this->load->model('extension/ocn_exchange/module/import_check');
			foreach ($search as $field => $values) {
				$matches[$field] = $this->model_extension_ocn_exchange_module_import_check->lookup($field, $values);
			}
		}
		return $matches;
	}

	/** A rollback can restore a negative balance that was present before the import. */
	private function valid(string $field, mixed $value, bool $rollback): bool {
		if (!is_string($value) || (!$rollback && str_starts_with($value, '-'))) {
			return false;
		}
		if ($field === 'price') {
			return (bool)preg_match('/^-?(?:0|[1-9][0-9]{0,10})\.[0-9]{4}$/D', $value);
		}
		return preg_match('/^(?:0|-?[1-9][0-9]{0,9})$/D', $value) && $value >= -2147483648 && $value <= 2147483647;
	}

	/** At most three statements per page. Price-only changes omit quantity entirely and vice versa. */
	private function write(array $batch): void {
		$assignments = [];
		foreach (array_keys(reset($batch)) as $field) {
			$cases = [];
			foreach ($batch as $id => $changes) {
				$cases[] = "WHEN $id THEN " . $changes[$field];
			}
			$assignments[] = "$field = CASE product_id " . implode(' ', $cases) . " ELSE $field END";
		}
		$sql = 'UPDATE ' . DB_PREFIX . 'product SET ' . implode(', ', $assignments)
			. ', date_modified = NOW() WHERE product_id IN (' . implode(',', array_keys($batch)) . ')';
		$this->db->query($sql);
		if ($this->db->countAffected() !== count($batch)) {
			throw new \RuntimeException('Unexpected number of changed products');
		}
	}
}
