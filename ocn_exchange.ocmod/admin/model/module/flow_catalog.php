<?php
declare(strict_types=1);

namespace Opencart\Admin\Model\Extension\OcnExchange\Module;

use DomainException;

/** Keyset pagination with a fixed upper bound and batched multi-valued relations. */
final class FlowCatalog extends \Opencart\System\Engine\Model {
	private function since(string $value): string {
		if ($value === '') {
			return '';
		}
		if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T]([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?)?$/D', $value, $m)
			|| !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
			throw new DomainException('flow_input');
		}
		return sprintf('%s-%s-%s %s:%s:%s', $m[1], $m[2], $m[3], $m[4] ?? '00', $m[5] ?? '00', $m[6] ?? '00');
	}

	public function rows(array $config, int $limit, bool $narrow = false): \Generator {
		if (!$this->user->hasPermission('access', 'catalog/product')) {
			throw new DomainException('error_permission');
		}
		$categories = $this->user->hasPermission('access', 'catalog/category');
		$store = filter_var($config['store_id'] ?? 0, FILTER_VALIDATE_INT);
		$language = $config['language_id'] ?? '';
		$language = filter_var($language === '' ? $this->config->get('config_language_id') : $language, FILTER_VALIDATE_INT);
		$p = DB_PREFIX;
		if ($store === false || $store < 0 || $language < 1 || !is_string($config['since'] ?? '')
			|| ($store && !$this->db->query("SELECT store_id FROM {$p}store WHERE store_id=$store")->row)
			|| !$this->db->query("SELECT language_id FROM {$p}language WHERE language_id=$language")->row) {
			throw new DomainException('flow_input');
		}
		$since = $this->since($config['since'] ?? '');
		$delta = $since === '' ? '' : " AND (p.date_modified >= '$since' OR p.date_added >= '$since')";
		$max = (int)$this->db->query("SELECT MAX(product_id) AS id FROM {$p}product")->row['id'];
		$after = 0;
		while ($after < $max) {
			$page = $limit ? min($limit, 200) : 200;
			if ($narrow) {
				$rows = $this->db->query("SELECT p.product_id,p.model,p.price,p.quantity,p.status,p.image,p.manufacturer_id,p.date_added,p.date_modified
					FROM {$p}product p FORCE INDEX (PRIMARY) STRAIGHT_JOIN {$p}product_to_store s ON s.product_id=p.product_id AND s.store_id=$store
					WHERE p.master_id=0 AND p.product_id>$after AND p.product_id<=$max$delta
					ORDER BY p.product_id LIMIT 1000")->rows;
				if (!$rows) break;
				foreach ($rows as $row) {
					$after = (int)$row['product_id'];
					yield array_map(static fn($v) => html_entity_decode((string)$v, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $row);
				}
				continue;
			}
			$rows = $this->db->query("SELECT p.product_id,p.model,p.price,p.quantity,p.status,p.image,p.manufacturer_id,
				m.name AS manufacturer,p.date_added,p.date_modified,d.name,d.description
				FROM {$p}product p FORCE INDEX (PRIMARY) STRAIGHT_JOIN {$p}product_to_store s ON s.product_id=p.product_id AND s.store_id=$store
				LEFT JOIN {$p}product_description d ON d.product_id=p.product_id AND d.language_id=$language
				LEFT JOIN {$p}manufacturer m ON m.manufacturer_id=p.manufacturer_id
				WHERE p.master_id=0 AND p.product_id>$after AND p.product_id<=$max$delta
				ORDER BY p.product_id LIMIT $page")->rows;
			if (!$rows) {
				break;
			}
			$ids = implode(',', array_map('intval', array_column($rows, 'product_id')));
			$skus = $names = $keys = [];
			foreach ($this->db->query("SELECT product_id,value FROM {$p}product_code WHERE code='SKU' AND product_id IN ($ids)")->rows as $code) {
				if ($code['value'] !== '') {
					$skus[$code['product_id']][$code['value']] = $code['value'];
				}
			}
			if ($categories) {
				foreach ($this->db->query("SELECT c.product_id,c.category_id,d.name FROM {$p}product_to_category c
					JOIN {$p}category_to_store s ON s.category_id=c.category_id AND s.store_id=$store
					LEFT JOIN {$p}category_description d ON d.category_id=c.category_id AND d.language_id=$language
					WHERE c.product_id IN ($ids) ORDER BY c.product_id,c.category_id")->rows as $category) {
					$names[$category['product_id']][] = $category['name'];
					$keys[$category['product_id']][] = $category['category_id'];
				}
			}
			foreach ($rows as $row) {
				$after = (int)$row['product_id'];
				$values = $skus[$after] ?? [];
				$row['sku'] = count($values) === 1 ? reset($values) : '';
				$row['category_ids'] = implode(' | ', $keys[$after] ?? []);
				$row['category'] = $row['categories'] = implode(' | ', $names[$after] ?? []);
				yield array_map(static fn($v) => html_entity_decode((string)$v, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $row);
				if ($limit && --$limit === 0) {
					return;
				}
			}
		}
	}
}
