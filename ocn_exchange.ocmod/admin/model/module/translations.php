<?php
namespace Opencart\Admin\Model\Extension\OcnExchange\Module;

/** Product text belongs to a language across all stores. Only edit existing translations. */
class Translations extends \Opencart\System\Engine\Model {
	private const FIELDS = ['name','description','meta_title','meta_description','meta_keyword'];

	public function read(array $ids, int $store, bool $lock): array {
		$ids = array_unique(array_filter(array_map('intval', $ids)));
		if (!$ids) {
			return [];
		}
		sort($ids, SORT_NUMERIC);
		$states = array_fill_keys($ids, ['translations' => []]);
		$p = DB_PREFIX;
		$end = $lock ? ' FOR UPDATE' : '';
		$languages = $codes = [];
		foreach ($this->db->query("SELECT language_id,code FROM {$p}language WHERE status=1 ORDER BY language_id" . $end)->rows as $language) {
			$code = $language['code'];
			if (!$code || isset($codes[$code])) {
				throw new \DomainException('px_translations');
			}
			$codes[$code] = true;
			$languages[$language['language_id']] = $code;
		}
		if (!$languages) {
			return $states;
		}
		$sql = 'SELECT product_id,language_id,' . implode(',', self::FIELDS) . " FROM {$p}product_description
			WHERE product_id IN (" . implode(',', $ids) . ') AND language_id IN (' . implode(',', array_map('intval', array_keys($languages)))
			. ') ORDER BY product_id,language_id';
		foreach ($this->db->query($sql . $end)->rows as $row) {
			$id = (int)$row['product_id'];
			unset($row['product_id']);
			$row['language_id'] = (int)$row['language_id'];
			$states[$id]['translations'][$languages[$row['language_id']]] = $row;
		}
		return $states;
	}

	private function decode(string $value): string {
		return html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}

	public function display(string $field, array $state): string {
		$output = [];
		foreach ($state as $code => $row) {
			unset($row['language_id']);
			$output[$code] = array_map([$this, 'decode'], $row);
		}
		return json_encode((object)$output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
	}

	public function target(string $field, string $text, array $state): array {
		$data = json_decode($text, false, 4);
		if (!is_object($data)) {
			throw new \DomainException('px_translations');
		}
		$strings = 0;
		foreach ($data as $code => $values) {
			$strings++;
			if (!isset($state[$code]) || !is_object($values) || !(array)$values) {
				throw new \DomainException('px_translations');
			}
			foreach ($values as $key => $value) {
				$strings += 2;
				if (!in_array($key, self::FIELDS, true) || !is_string($value)) {
					throw new \DomainException('px_translations');
				}
				// Preserve original entities and existing HTML verbatim when the cell is unchanged.
				if ($this->decode($state[$code][$key]) === $value) {
					continue;
				}
				// The storefront decodes description before rendering it. Accept plain text only.
				if (str_contains($value, '<') || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value)
					|| ($key !== 'description' && strpbrk($value, "\r\n\t") !== false)
					|| (in_array($key, ['name','meta_title'], true) && trim($value) === '')) {
					throw new \DomainException('px_translations');
				}
				$encoded = htmlspecialchars($value, ENT_COMPAT, 'UTF-8');
				if ($key !== 'description' && mb_strlen($encoded, 'UTF-8') > 255) {
					throw new \DomainException('px_translations');
				}
				$state[$code][$key] = $encoded;
			}
		}
		// Every language contributes one key and every field contributes a key and a string.
		// Count tokens in the original JSON to catch duplicates discarded by json_decode.
		if (preg_match_all('/"(?:[^"\\\\]++|\\\\.)*+"/s', $text) !== $strings) {
			throw new \DomainException('px_translations');
		}
		return $state;
	}

	public function write(array $patches, int $store): array {
		$ids = $changes = [];
		foreach ($patches as $line => $patch) {
			if (!isset($patch['to']['translations'])) {
				continue;
			}
			$id = $ids[$line] = (int)$patch['id'];
			foreach ($patch['to']['translations'] as $code => $row) {
				$language = (int)$row['language_id'];
				foreach (self::FIELDS as $key) {
					if ($row[$key] !== $patch['from']['translations'][$code][$key]) {
						$changes[$language][$key][$id] = $row[$key];
					}
				}
			}
		}
		// Update only changed fields, leaving tags, inactive languages and other rows untouched.
		$table = DB_PREFIX . 'product_description';
		foreach ($changes as $language => $columns) {
			$set = $products = [];
			foreach ($columns as $key => $values) {
				$cases = [];
				foreach ($values as $id => $value) {
					$products[$id] = $id;
					$cases[] = "WHEN $id THEN '" . $this->db->escape($value) . "'";
				}
				$set[] = "$key=CASE product_id " . implode(' ', $cases) . " ELSE $key END";
			}
			$this->db->query("UPDATE $table SET " . implode(',', $set) . " WHERE language_id=$language
				AND product_id IN (" . implode(',', $products) . ')');
		}
		$written = $this->read($ids, $store, true);
		foreach ($ids as $line => $id) {
			if ($written[$id]['translations'] !== $patches[$line]['to']['translations']) {
				throw new \DomainException('px_changed');
			}
		}
		return [];
	}
}
