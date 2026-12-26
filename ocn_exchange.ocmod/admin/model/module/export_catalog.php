<?php
namespace Opencart\Admin\Model\Extension\OcnExchange\Module;

/** One row per product, ordered by ID. All filter values come from the validated export job. */
class ExportCatalog extends \Opencart\System\Engine\Model {
	public function options(): array {
		$language_id = (int)$this->config->get('config_language_id');
		$stores = $this->choices('SELECT store_id AS id, name FROM ' . DB_PREFIX . 'store ORDER BY name, store_id');
		array_unshift($stores, ['id' => 0, 'name' => $this->text((string)$this->config->get('config_name'))]);

		$languages = $this->choices('SELECT language_id AS id, name FROM ' . DB_PREFIX . 'language ORDER BY sort_order, name');
		$manufacturers = $this->choices('SELECT manufacturer_id AS id, name FROM ' . DB_PREFIX . 'manufacturer ORDER BY name, manufacturer_id');
		$categories = !$this->user->hasPermission('access', 'catalog/category') ? [] : $this->choices("SELECT cp.category_id AS id, GROUP_CONCAT(cd.name ORDER BY cp.level SEPARATOR ' > ') AS name"
			. ' FROM ' . DB_PREFIX . 'category_path cp JOIN ' . DB_PREFIX . 'category_description cd'
			. ' ON cd.category_id = cp.path_id AND cd.language_id = ' . $language_id
			. ' GROUP BY cp.category_id ORDER BY name, cp.category_id');

		return compact('stores', 'languages', 'categories', 'manufacturers', 'language_id');
	}

	private function choices(string $sql): array {
		$choices = [];
		foreach ($this->db->query($sql)->rows as $row) {
			$choices[] = ['id' => (int)$row['id'], 'name' => $this->text($row['name'])];
		}
		return $choices;
	}

	private function text(string $value): string {
		return html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}

	/** Shared by the counter and each page. Multi-valued relationships never multiply rows. */
	private function selection(array $filters): string {
		$sql = ' FROM ' . DB_PREFIX . 'product p'
			. ' JOIN ' . DB_PREFIX . 'product_to_store ps ON ps.product_id = p.product_id AND ps.store_id = ' . (int)$filters['store_id']
			. ' LEFT JOIN ' . DB_PREFIX . 'product_description pd ON pd.product_id = p.product_id AND pd.language_id = ' . (int)$filters['language_id']
			. ' LEFT JOIN ' . DB_PREFIX . 'manufacturer m ON m.manufacturer_id = p.manufacturer_id'
			. ' WHERE p.master_id = 0';
		if (empty($filters['layers'])) {
			$sql .= ' AND p.product_id NOT IN (SELECT master_id FROM ' . DB_PREFIX . 'product WHERE master_id > 0)'
				. ' AND p.product_id NOT IN (SELECT product_id FROM ' . DB_PREFIX . 'product_option_value WHERE subtract = 1 AND product_id > 0)';
		}

		if ($filters['ids']) {
			$sql .= ' AND p.product_id IN (' . implode(',', array_map('intval', $filters['ids'])) . ')';
		}
		if ($filters['category_id']) {
			$sql .= ' AND p.product_id IN (SELECT pc.product_id FROM ' . DB_PREFIX . 'product_to_category pc'
				. ' JOIN ' . DB_PREFIX . 'category_to_store cts ON cts.category_id=pc.category_id AND cts.store_id=' . (int)$filters['store_id'];
			if ($filters['subcategories']) {
				$sql .= ' JOIN ' . DB_PREFIX . 'category_path cp ON cp.category_id = pc.category_id WHERE cp.path_id = ';
			} else {
				$sql .= ' WHERE pc.category_id = ';
			}
			$sql .= (int)$filters['category_id'] . ')';
		}
		if ($filters['manufacturer_id']) {
			$sql .= ' AND p.manufacturer_id = ' . (int)$filters['manufacturer_id'];
		}
		if ($filters['status'] !== '') {
			$sql .= ' AND p.status = ' . (int)$filters['status'];
		}
		if ($filters['stock'] !== '') {
			$sql .= $filters['stock'] === 'in' ? ' AND p.quantity > 0' : ' AND p.quantity <= 0';
		}
		foreach (['name' => 'pd.name', 'model' => 'p.model'] as $key => $column) {
			if ($filters[$key] !== '') {
				$sql .= " AND LOCATE('" . $this->db->escape($filters[$key]) . "', " . $column . ') > 0';
			}
		}
		if ($filters['sku'] !== '') {
			$sql .= ' AND p.product_id IN (SELECT product_id FROM ' . DB_PREFIX . "product_code WHERE code = 'SKU'"
				. " AND CAST(value AS BINARY) = CAST('" . $this->db->escape($filters['sku']) . "' AS BINARY))";
		}
		return $sql;
	}

	public function countProducts(array $filters): array {
		if (($filters['entity'] ?? '') === 'categories') {
			$row = $this->db->query('SELECT COUNT(*) AS total, MAX(c.category_id) AS max_id' . $this->categorySelection($filters))->row;
			return ['total' => (int)$row['total'], 'max_id' => (int)$row['max_id']];
		}
		$row = $this->db->query('SELECT COUNT(*) AS total, MAX(p.product_id) AS max_id' . $this->selection($filters))->row;
		return ['total' => (int)$row['total'], 'max_id' => (int)$row['max_id']];
	}

	public function products(array $filters, int $after, int $max, int $limit): array {
		if (($filters['entity'] ?? '') === 'categories') {
			return $this->categories($filters, $after, $max, $limit);
		}
		$sql = 'SELECT p.product_id, p.model, pd.name, p.price, p.quantity, p.status, m.name AS manufacturer,'
			. ' p.subtract, p.stock_status_id, p.date_modified' . $this->selection($filters)
			. ' AND p.product_id > ' . $after . ' AND p.product_id <= ' . $max
			. ' ORDER BY p.product_id LIMIT ' . $limit;
		$rows = $this->db->query($sql)->rows;
		if (!$rows) {
			return [];
		}

		// Load both sets for the entire page, without GROUP_CONCAT truncating exported values.
		$ids = implode(',', array_map('intval', array_column($rows, 'product_id')));
		$codes = [];
		$sql = 'SELECT product_id, value FROM ' . DB_PREFIX . "product_code WHERE code = 'SKU' AND product_id IN ($ids)";
		foreach ($this->db->query($sql)->rows as $code) {
			if ($code['value'] !== '' && ($filters['sku'] === '' || $filters['sku'] === $code['value'])) {
				$codes[$code['product_id']][$code['value']] = $code['value'];
			}
		}

		$categories = [];
		$sql = 'SELECT pc.product_id, cd.name FROM ' . DB_PREFIX . 'product_to_category pc'
			. ' JOIN ' . DB_PREFIX . 'category_to_store cts ON cts.category_id=pc.category_id AND cts.store_id=' . (int)$filters['store_id']
			. ' JOIN ' . DB_PREFIX . 'category_description cd ON cd.category_id = pc.category_id'
			. ' AND cd.language_id = ' . (int)$filters['language_id']
			. ' WHERE pc.product_id IN (' . $ids . ') ORDER BY pc.product_id, cd.name, pc.category_id';
		foreach ($this->db->query($sql)->rows as $category) {
			$categories[$category['product_id']][] = $this->text($category['name']);
		}

		$result = [];
		foreach ($rows as $row) {
			$id = $row['product_id'];
			$values = $codes[$id] ?? [];
			// An ambiguous SKU must never silently become a lookup key.
			$row['sku'] = count($values) === 1 ? $this->text(reset($values)) : '';
			$row['category'] = implode(' | ', $categories[$id] ?? []);
			foreach (['name', 'model', 'manufacturer'] as $key) {
				$row[$key] = $this->text((string)$row[$key]);
			}
			$result[] = array_map('strval', $row);
		}
		return $result;
	}

	private function categorySelection(array $filters): string {
		$p = DB_PREFIX;
		$sql = " FROM {$p}category c JOIN {$p}category_to_store cs ON cs.category_id=c.category_id
			JOIN {$p}category_description cd ON cd.category_id=c.category_id WHERE cs.store_id=" . (int)$filters['store_id'] .
			' AND cd.language_id=' . (int)$filters['language_id'];
		if ($filters['category_id']) {
			$id = (int)$filters['category_id'];
			$sql .= $filters['subcategories']
				? " AND c.category_id IN (SELECT category_id FROM {$p}category_path WHERE path_id=$id)"
				: " AND c.category_id=$id";
		}
		if ($filters['ids']) {
			$sql .= ' AND c.category_id IN (' . implode(',', array_map('intval', $filters['ids'])) . ')';
		}
		if ($filters['status'] !== '') {
			$sql .= ' AND c.status=' . (int)$filters['status'];
		}
		if ($filters['name'] !== '') {
			$sql .= " AND LOCATE('" . $this->db->escape($filters['name']) . "',cd.name)>0";
		}
		return $sql;
	}

	private function categories(array $filters, int $after, int $max, int $limit): array {
		$p = DB_PREFIX;
		$rows = $this->db->query('SELECT c.category_id, c.parent_id, c.status, cd.name' . $this->categorySelection($filters)
			. " AND c.category_id>$after AND c.category_id<=$max ORDER BY c.category_id LIMIT $limit")->rows;
		if (!$rows) {
			return [];
		}
		$ids = implode(',', array_map('intval', array_column($rows, 'category_id')));
		$paths = [];
		foreach ($this->db->query("SELECT cp.category_id,cd.name FROM {$p}category_path cp JOIN {$p}category_description cd
			ON cd.category_id=cp.path_id WHERE cp.category_id IN ($ids) AND cd.language_id=" . (int)$filters['language_id']
			. ' ORDER BY cp.category_id,cp.level')->rows as $part) {
			$paths[$part['category_id']][] = $this->text($part['name']);
		}
		foreach ($rows as &$row) {
			$row = array_map('strval', $row);
			$row['name'] = $this->text($row['name']);
			$path = $paths[$row['category_id']] ?? [$row['name']];
			$row['category_path'] = implode(' > ', $path);
			array_pop($path);
			$row['parent_path'] = implode(' > ', $path);
		}
		return $rows;
	}
}
