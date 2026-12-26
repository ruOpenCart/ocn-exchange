<?php
namespace Opencart\Admin\Model\Extension\OcnExchange\Module;

require_once __DIR__ . '/change.php';
require_once __DIR__ . '/product_layers.php';

/** Catalog mode only. The operation owns the transaction, journal and cache invalidation. */
class ProductExchange extends \Opencart\System\Engine\Model {
	private const PREFIX = 'extension/ocn_exchange/module/';

	private function encode(string $text): string {
		return htmlspecialchars($text, ENT_COMPAT, 'UTF-8');
	}

	private function decode(string $text): string {
		return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}

	private function validText(string $text, int $limit): bool {
		return trim($text) !== '' && !preg_match('/[\x00-\x1f\x7f]/', $text)
			&& mb_strlen($this->encode($text), 'UTF-8') <= $limit;
	}

	private function languages(int $language, int $store): array {
		$ids = array_map('intval', array_column($this->db->query('SELECT language_id FROM ' . DB_PREFIX . 'language')->rows, 'language_id'));
		if (!in_array($language, $ids, true) || $store < 0 || ($store && !$this->db->query('SELECT store_id FROM ' . DB_PREFIX . "store WHERE store_id=$store")->num_rows)) {
			throw new \DomainException('px_scope');
		}
		return $ids;
	}

	private function categories(array $values, int $language, int $store): array {
		$values = array_values(array_unique(array_filter($values, 'strlen')));
		if (!$values) {
			return [];
		}
		$this->load->model(self::PREFIX . 'category_exchange');
		return $this->model_extension_ocn_exchange_module_category_exchange->resolve($values, $language, $store);
	}

	/** One batch of product identities, translations and links. Lock in primary key order. */
	private function catalog(array $ids, int $language, bool $lock): array {
		$ids = array_unique(array_filter(array_map('intval', $ids)));
		if (!$ids) {
			return [];
		}
		sort($ids, SORT_NUMERIC);
		$list = implode(',', $ids);
		$p = DB_PREFIX;
		$suffix = $lock ? ' FOR UPDATE' : '';
		$result = [];
		$sql = "SELECT product_id,model,price,quantity,status,master_id FROM {$p}product FORCE INDEX (PRIMARY)
			WHERE product_id IN ($list) ORDER BY product_id" . $suffix;
		foreach ($this->db->query($sql)->rows as $row) {
			$result[$row['product_id']] = [
				'fields' => ['model' => $this->decode($row['model']), 'price' => (string)$row['price'],
					'quantity' => (string)$row['quantity'], 'status' => (string)$row['status']],
				'stores' => [], 'codes' => [], 'categories' => [], 'child' => (bool)$row['master_id'], 'dependent' => (bool)$row['master_id']
			];
		}
		$sql = "SELECT product_id,store_id FROM {$p}product_to_store WHERE product_id IN ($list) ORDER BY product_id,store_id" . $suffix;
		foreach ($this->db->query($sql)->rows as $row) {
			if (isset($result[$row['product_id']])) {
				$result[$row['product_id']]['stores'][] = (int)$row['store_id'];
			}
		}
		$sql = "SELECT product_id,value FROM {$p}product_code WHERE product_id IN ($list) AND code='SKU' ORDER BY product_id,product_code_id" . $suffix;
		foreach ($this->db->query($sql)->rows as $row) {
			if (isset($result[$row['product_id']])) {
				$result[$row['product_id']]['codes'][] = $this->decode($row['value']);
			}
		}
		$sql = "SELECT product_id,name FROM {$p}product_description WHERE product_id IN ($list) AND language_id=$language ORDER BY product_id" . $suffix;
		foreach ($this->db->query($sql)->rows as $row) {
			if (isset($result[$row['product_id']])) {
				$result[$row['product_id']]['fields']['name'] = $this->decode($row['name']);
			}
		}
		$sql = "SELECT product_id,category_id FROM {$p}product_to_category WHERE product_id IN ($list) ORDER BY product_id,category_id" . $suffix;
		foreach ($this->db->query($sql)->rows as $row) {
			if (isset($result[$row['product_id']])) {
				$result[$row['product_id']]['categories'][] = (int)$row['category_id'];
			}
		}
		$sql = "SELECT master_id AS id FROM {$p}product WHERE master_id IN ($list)
			UNION SELECT product_id AS id FROM {$p}product_option_value WHERE product_id IN ($list) AND subtract=1";
		foreach ($this->db->query($sql)->rows as $row) {
			if (isset($result[$row['id']])) {
				$result[$row['id']]['dependent'] = true;
			}
		}
		foreach ($result as &$product) {
			$codes = array_unique($product['codes']);
			$product['fields']['sku'] = count($codes) === 1 ? reset($codes) : '';
			$product['fields']['category'] = implode(' | ', $product['categories']);
			$product['identity'] = ['model' => $product['fields']['model'], 'sku' => Change::skuHash($codes)];
		}
		unset($product);
		return $result;
	}

	private function matches(array $rows): array {
		$result = [];
		foreach (['sku', 'model'] as $key) {
			$values = array_values(array_unique(array_filter(array_column($rows, $key), 'strlen')));
			$result[$key] = $values ? $this->model_extension_ocn_exchange_module_import_check->lookup($key, $values) : [];
		}
		return $result;
	}

	/** @return array<int,array> Keyed by the original line, including errors. */
	public function check(array $rows, array $config): array {
		$language = (int)$config['language_id'];
		$store = (int)$config['store_id'];
		$this->languages($language, $store);
		$key = $config['key'];
		$this->load->model(self::PREFIX . 'import_check');
		$check = $this->model_extension_ocn_exchange_module_import_check;
		$results = $check->check($rows, $key, $config['decimal'], true);
		$products = $this->catalog(array_column($results, 'product_id'), $language, false);
		// Informational category lists from our own export are not requested new links.
		foreach ($results as $line => $result) {
			if (!isset($result['source']) || !in_array($result['status'], ['changed','unchanged'], true)) {
				continue;
			}
			$source = $result['source'];
			$current = $products[$result['product_id']]['fields'] ?? [];
			if ($language !== $source['language_id'] || $store !== $source['store_id']) {
				$results[$line]['status'] = 'conflict';
				$results[$line]['reason'] = 'px_scope';
				continue;
			}
			foreach (['name','status','category'] as $field) {
				$value = $rows[$line][$field] ?? '';
				if ($value === '') {
					continue;
				}
				$old = (string)$source[$field];
				if ($value === $old || ($source['csv'] && $value === "'" . $old && preg_match('/^(?:[\t\r\n]|\s*[=+@-])/u', $old))) {
					$rows[$line][$field] = '';
				} elseif ($field !== 'category' && isset($current[$field]) && $current[$field] !== $old && $current[$field] !== $value) {
					$results[$line]['status'] = 'conflict';
					$results[$line]['reason'] = 'px_changed';
				}
			}
		}
		$categories = $this->categories(array_column($rows, 'category'), $language, $store);
		// ImportCheck already resolved the selected key. Only creations need the other key checked too.
		$candidates = [];
		foreach ($results as $line => $result) {
			if ($key !== 'product_id' && $result['reason'] === 'check_not_found') {
				$candidates[] = array_diff_key($rows[$line], [$key => true]);
			}
		}
		$matches = $this->matches($candidates);

		foreach ($results as $line => &$result) {
			$row = $rows[$line];
			$new = $result['reason'] === 'check_not_found' && $key !== 'product_id'
				&& ($row['product_id'] ?? '') === '' && ($row['export_id'] ?? '') === '';
			$result['meta'] = [];
			if (!$new && !in_array($result['status'], ['changed', 'unchanged'], true)) {
				continue;
			}

			$product = $products[$result['product_id']] ?? null;
			$category = $row['category'] ?? '';
			$category_id = (int)($categories[$category] ?? 0);
			$name = trim($row['name'] ?? '');
			$status = $row['status'] ?? '';
			$meta = ['language_id' => $language, 'store_id' => $store, 'category' => $category, 'add' => $category_id, 'key' => $key];
			$reason = '';
			$issue = 'error';
			if ($category !== '' && !$category_id) {
				$reason = 'px_category';
			} elseif (($new || ($row['name'] ?? '') !== '') && !$this->validText($name, 255)) {
				$reason = 'px_name';
			} elseif (!in_array($status, ['', '0', '1'], true)) {
				$reason = 'px_status';
			} elseif ($new) {
				$model = $row['model'] ?? '';
				$sku = $row['sku'] ?? '';
				$price = $check->normalize('price', trim($row['price'] ?? ''), $config['decimal']);
				$quantity = $check->normalize('quantity', trim($row['quantity'] ?? ''), $config['decimal']);
				if (!$this->validText($model, 64) || trim($model) !== $model) {
					$reason = 'px_model';
				} elseif ($sku !== '' && (!$this->validText($sku, 255) || trim($sku) !== $sku)) {
					$reason = 'px_sku';
				} elseif (isset($matches['model'][$model]) || ($sku !== '' && isset($matches['sku'][$sku]))) {
					$reason = 'px_exists';
					$issue = 'conflict';
				} elseif ($price === null || $quantity === null) {
					$reason = $price === null ? 'check_price' : 'check_quantity';
				} else {
					$result['before'] = [];
					$result['after'] = compact('name', 'model', 'sku', 'price', 'quantity') +
						['category' => $category_id ? (string)$category_id : '', 'status' => $status ?: '0'];
					$result['status'] = 'new';
				}
			} elseif (!$product || !in_array($store, $product['stores'], true) || !isset($product['fields']['name'])) {
				$reason = 'px_scope';
			} elseif ($product['child'] || $result['before']['price'] !== $product['fields']['price']
				|| $result['before']['quantity'] !== $product['fields']['quantity']
				|| (isset($result['identity']) && $result['identity'] !== $product['identity'])) {
				$reason = 'px_changed';
				$issue = 'conflict';
			} else {
				$before = $product['fields'];
				$after = array_replace($before, $result['after']);
				if ($name !== '') {
					$after['name'] = $name;
				}
				if ($status !== '') {
					$after['status'] = $status;
				}
				if ($category_id && !in_array($category_id, $product['categories'], true)) {
					$ids = [...$product['categories'], $category_id];
					sort($ids, SORT_NUMERIC);
					$after['category'] = implode(' | ', $ids);
				} else {
					$meta['add'] = 0;
				}
				$meta['identity'] = $product['identity'];
				$meta['stores'] = $product['stores'];
				$meta['key_value'] = $result['key_value'] ?? $row[$key];
				// The export writer prefixes dangerous CSV strings with an apostrophe.
				// ImportCheck removes that prefix but only returns key_value on a stock or price change.
				if ($key === 'model') {
					$meta['key_value'] = $before['model'];
				} elseif ($key === 'sku' && !in_array($meta['key_value'], $product['codes'], true)
					&& str_starts_with($meta['key_value'], "'") && in_array(substr($meta['key_value'], 1), $product['codes'], true)) {
					$meta['key_value'] = substr($meta['key_value'], 1);
				}
				$result['before'] = $before;
				$result['after'] = $after;
				$result['status'] = $after === $before ? 'unchanged' : 'changed';
			}
			$result['reason'] = $reason;
			if ($reason) {
				$result['status'] = $issue;
			} else {
				$result['meta'] = $meta;
			}
		}
		unset($result);
		$this->load->model(self::PREFIX . 'product_details');
		$results = $this->model_extension_ocn_exchange_module_product_details->check($rows, $results, $language, $store);
		return (new ProductLayers($this->registry))->check($rows, $results, $products, $store);
	}

	/** A batch always belongs to a single import, store and language. */
	public function apply(array $rows, bool $rollback, bool $preview): array {
		if (!$rows) {
			return [];
		}
		$meta = reset($rows)['meta'];
		$language = (int)$meta['language_id'];
		$store = (int)$meta['store_id'];
		$languages = $this->languages($language, $store);
		$this->load->model(self::PREFIX . 'import_check');
		$ids = array_map('intval', array_column($rows, 'product_id'));
		$products = $this->catalog($ids, $language, !$preview);
		$this->load->model(self::PREFIX . 'product_details');
		$details = $this->model_extension_ocn_exchange_module_product_details;
		$checks = $details->guard($rows, $language, $store, $rollback, $preview);
		$layers = new ProductLayers($this->registry);
		foreach ($layers->guard($rows, $products, $store, $rollback, $preview) as $line => $guard) {
			$guard['current'] = ($guard['current'] ?? []) + ($checks[$line]['current'] ?? []);
			$checks[$line] = $guard + ($checks[$line] ?? []);
		}
		$counts = array_count_values($ids);
		$lookups = $targets = $duplicates = [];
		foreach ($rows as $line => $row) {
			$meta = $row['meta'];
			if ($meta['add']) {
				$targets[] = $meta['category'];
			}
			if ($row['new']) {
				$lookups[] = $row['after'];
				foreach (['sku', 'model'] as $field) {
					$value = $row['after'][$field];
					if ($value !== '') {
						$duplicates[$field][$value][] = $line;
					}
				}
			} elseif ($meta['key'] !== 'product_id') {
				$lookups[] = [$meta['key'] => $meta['key_value']];
			}
		}
		$matches = $this->matches($lookups);
		$categories = $this->categories($targets, $language, $store);
		$results = $changes = $updates = $creates = [];
		foreach ($rows as $line => $row) {
			$id = (int)$row['product_id'];
			$meta = $row['meta'];
			$product = $products[$id] ?? null;
			$stores = $row['new'] ? [$store] : ($product['stores'] ?? []);
			$current = ($product['fields'] ?? []) + ($checks[$line]['current'] ?? []);
			$reason = '';
			if ($meta['language_id'] !== $language || $meta['store_id'] !== $store
				|| (isset($row['stores']) && $row['stores'] !== $stores)) {
				$reason = 'px_scope';
			} elseif ($meta['add'] && ($categories[$meta['category']] ?? 0) !== $meta['add']) {
				$reason = 'px_category';
			} elseif (isset($checks[$line]['reason'])) {
				$reason = $checks[$line]['reason'];
			} elseif ($row['new']) {
				if ($rollback || $id) {
					$reason = 'px_no_delete';
				}
				foreach (['sku', 'model'] as $field) {
					$value = $row['after'][$field];
					if ($value !== '' && (isset($matches[$field][$value]) || count($duplicates[$field][$value]) > 1)) {
						$reason = 'px_exists';
					}
				}
				if (!$reason) {
					$creates[$line] = $row;
				}
			} elseif (!$product || $counts[$id] !== 1 || $product['child']
				|| ($product['dependent'] && empty($meta['layers']['stock'])) || !isset($current['name'])
				|| $meta['identity'] !== $product['identity'] || $meta['stores'] !== $stores
				|| ($meta['key'] !== 'product_id' && ($matches[$meta['key']][$meta['key_value']] ?? null) !== $id)) {
				$reason = 'px_changed';
			} else {
				$from = $rollback ? $row['after'] : $row['before'];
				$to = $rollback ? $row['before'] : $row['after'];
				$patch = [];
				foreach (['name', 'status', 'category', 'price', 'quantity'] as $field) {
					if ($from[$field] !== $to[$field]) {
						if ($current[$field] !== $from[$field]) {
							$reason = 'px_changed';
							break;
						}
						$patch[$field] = $to[$field];
					}
				}
				if (!$reason) {
					if (isset($patch['price']) || isset($patch['quantity'])) {
						$changes[$line] = $row + $meta;
					}
					if (isset($patch['name']) || isset($patch['status']) || isset($patch['category']) || isset($checks[$line]['patch']) || isset($checks[$line]['layers'])) {
						$updates[$line] = $patch + ['product_id' => $id, 'add' => $meta['add']];
					}
				}
			}
			$results[$line] = ['product_id' => $id, 'status' => $reason ? 'conflict' : ($preview ? 'ready' : 'applied'),
				'reason' => $reason, 'stores' => $stores, 'current' => $current];
		}

		// All fields on a line share one decision. Any failed stock guard also cancels its metadata patch.
		if ($changes) {
			$this->load->model(self::PREFIX . 'change');
			foreach ($this->model_extension_ocn_exchange_module_change->apply($changes, $rollback, $preview) as $line => $result) {
				if ($result['status'] === 'conflict') {
					unset($updates[$line]);
					$results[$line]['status'] = 'conflict';
					$results[$line]['reason'] = $result['reason'];
				}
			}
		}
		if (!$preview) {
			if ($updates) {
				$this->edit($updates, $language, $rollback);
			}
			if ($creates) {
				$this->load->model('catalog/product');
				// Stock 4.1.0.4 has a URL for absent product 50. Never inherit or overwrite
				// orphan URLs. InnoDB does not reuse generated IDs after rollback.
				for ($attempt = 0; ; $attempt++) {
					$this->db->query('SAVEPOINT exchange_create');
					$prices = [];
					foreach ($creates as $line => $row) {
						$id = $this->create($row, $languages, $store);
						$results[$line]['product_id'] = $id;
						$prices[$id] = $row['after']['price'];
					}
					$list = "'" . implode("','", array_keys($prices)) . "'";
					$occupied = $this->db->query('SELECT seo_url_id FROM ' . DB_PREFIX . "seo_url
						WHERE `key`='product_id' AND `value` IN ($list) LIMIT 1 FOR UPDATE");
					if (!$occupied->num_rows) {
						$this->db->query('RELEASE SAVEPOINT exchange_create');
						break;
					}
					if ($attempt >= 2) {
						throw new \DomainException('px_seo_exists');
					}
					$this->db->query('ROLLBACK TO SAVEPOINT exchange_create');
				}
				// addProduct casts to float. Restore DECIMAL(15,4) from the checked text before commit.
				$this->update('product', 'price', $prices);
			}
			$patches = $nested = [];
			foreach ($checks as $line => $check) {
				if (isset($check['layers']) && $results[$line]['status'] === 'applied') {
					$nested[$line] = $check['layers'];
				}
				if (isset($check['patch']) && $results[$line]['status'] === 'applied') {
					$patches[$line] = $check['patch'];
					$patches[$line]['id'] = $results[$line]['product_id'];
				}
			}
			foreach ($layers->write($nested, $store) as $line => $values) {
				$results[$line]['layers_after'] = $values;
			}
			if ($patches) {
				foreach ($details->write($patches, $language, $store) as $line => $generated) {
					$results[$line]['details_after'] = $generated;
				}
			}
		}
		return $results;
	}

	private function create(array $row, array $languages, int $store): int {
		$values = $row['after'];
		$name = $this->encode($values['name']);
		$description = ['name' => $name, 'meta_title' => $name, 'description' => '', 'tag' => '', 'meta_description' => '', 'meta_keyword' => ''];
		return $this->model_catalog_product->addProduct([
			'master_id' => 0, 'model' => $this->encode($values['model']), 'image' => '', 'location' => '',
			'quantity' => $values['quantity'], 'price' => $values['price'], 'status' => $values['status'],
			'minimum' => 1, 'subtract' => 1, 'shipping' => 1, 'points' => 0, 'tax_class_id' => 0,
			'date_available' => date('Y-m-d'), 'manufacturer_id' => 0, 'sort_order' => 0,
			'weight' => 0, 'length' => 0, 'width' => 0, 'height' => 0,
			'stock_status_id' => (int)$this->config->get('config_stock_status_id'),
			'weight_class_id' => (int)$this->config->get('config_weight_class_id'),
			'length_class_id' => (int)$this->config->get('config_length_class_id'),
			'product_description' => array_fill_keys($languages, $description),
			'product_store' => [$store],
			'product_category' => $row['meta']['add'] ? [$row['meta']['add']] : [],
			'product_code' => $values['sku'] === '' ? [] : [['code' => 'SKU', 'value' => $this->encode($values['sku'])]]
		]);
	}

	private function edit(array $patches, int $language, bool $rollback): void {
		$names = $statuses = $links = $ids = [];
		foreach ($patches as $patch) {
			$id = $patch['product_id'];
			$ids[] = $id;
			if (isset($patch['name'])) {
				$names[$id] = $this->encode($patch['name']);
			}
			if (isset($patch['status'])) {
				$statuses[$id] = $patch['status'];
			}
			if ($patch['add']) {
				$links[] = "($id," . (int)$patch['add'] . ')';
			}
		}
		if ($names) {
			$this->update('product_description', 'name', $names, " AND language_id=$language");
		}
		if ($statuses) {
			$this->update('product', 'status', $statuses);
		}
		if ($links) {
			$table = DB_PREFIX . 'product_to_category';
			$list = implode(',', $links);
			$this->db->query($rollback ? "DELETE FROM $table WHERE (product_id,category_id) IN ($list)"
				: "INSERT INTO $table (product_id,category_id) VALUES $list");
			if ($this->db->countAffected() !== count($links)) {
				throw new \RuntimeException('Unexpected product category count');
			}
		}
		$this->db->query('UPDATE ' . DB_PREFIX . 'product SET date_modified=NOW() WHERE product_id IN (' . implode(',', $ids) . ')');
	}

	private function update(string $table, string $column, array $values, string $where = ''): void {
		$cases = [];
		foreach ($values as $id => $value) {
			$cases[] = "WHEN $id THEN '" . $this->db->escape($value) . "'";
		}
		$this->db->query('UPDATE ' . DB_PREFIX . "$table SET $column=CASE product_id " . implode(' ', $cases) .
			" ELSE $column END WHERE product_id IN (" . implode(',', array_keys($values)) . ')' . $where);
	}
}
