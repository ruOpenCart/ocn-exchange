<?php
namespace Opencart\Admin\Model\Extension\OcnExchange\Module;

require_once __DIR__ . '/detail_fields.php';

/** Product metadata. All catalog reads, locks and writes are per batch, never per product. */
class ProductDetails extends \Opencart\System\Engine\Model {
	private const EMPTY = [
		'image' => '', 'images' => [], 'attributes' => [], 'downloads' => [], 'manufacturer' => [0, ''],
		'meta_title' => '', 'meta_description' => '', 'meta_keyword' => '', 'seo_keyword' => []
	];

	private function decode(string $text): string {
		return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}

	private function encode(string $text): string {
		return htmlspecialchars($text, ENT_COMPAT, 'UTF-8');
	}

	private function json(mixed $data): string {
		return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	}

	private function quote(string $value): string {
		return "'" . $this->db->escape($value) . "'";
	}

	/** Keep raw text, sort orders and primary keys for exact compare-and-swap and undo. */
	private function loadState(array $ids, int $language, int $store, bool $lock, array $fields): array {
		DetailFields::checkAccess($this->user, array_keys($fields));
		$ids = array_unique(array_filter(array_map('intval', $ids)));
		if (!$ids || !$fields) {
			return [];
		}
		sort($ids, SORT_NUMERIC);
		$list = implode(',', $ids);
		$p = DB_PREFIX;
		$end = $lock ? ' FOR UPDATE' : '';
		$state = [];
		$sql = "SELECT p.product_id,p.image,p.manufacturer_id,m.name FROM {$p}product p
			LEFT JOIN {$p}manufacturer_to_store ms ON ms.manufacturer_id=p.manufacturer_id AND ms.store_id=$store
			LEFT JOIN {$p}manufacturer m ON m.manufacturer_id=ms.manufacturer_id
			WHERE p.product_id IN ($list) ORDER BY p.product_id";
		foreach ($this->db->query($sql . $end)->rows as $row) {
			$state[$row['product_id']] = [
				'image' => (string)$row['image'],
				'manufacturer' => [(int)$row['manufacturer_id'], (string)$row['name']]
			] + self::EMPTY;
		}
		if (isset($fields['meta_title']) || isset($fields['meta_description']) || isset($fields['meta_keyword'])) {
			$sql = "SELECT product_id,meta_title,meta_description,meta_keyword FROM {$p}product_description
				WHERE product_id IN ($list) AND language_id=$language ORDER BY product_id";
			foreach ($this->db->query($sql . $end)->rows as $row) {
				$id = $row['product_id'];
				unset($row['product_id']);
				if (isset($state[$id])) {
					$state[$id] = array_replace($state[$id], $row);
				}
			}
		}
		if (isset($fields['images']) || isset($fields['image'])) {
			$sql = "SELECT product_id,product_image_id,image,sort_order FROM {$p}product_image
				WHERE product_id IN ($list) ORDER BY product_id,sort_order,product_image_id";
			foreach ($this->db->query($sql . $end)->rows as $row) {
				if (isset($state[$row['product_id']])) {
					$state[$row['product_id']]['images'][] = [(int)$row['product_image_id'], $row['image'], (int)$row['sort_order']];
				}
			}
		}
		if (isset($fields['attributes'])) {
			$sql = "SELECT product_id,attribute_id,text FROM {$p}product_attribute
				WHERE product_id IN ($list) AND language_id=$language ORDER BY product_id,attribute_id";
			foreach ($this->db->query($sql . $end)->rows as $row) {
				if (isset($state[$row['product_id']])) {
					$state[$row['product_id']]['attributes'][(int)$row['attribute_id']] = $row['text'];
				}
			}
		}
		if (isset($fields['downloads'])) {
			$sql = "SELECT pd.product_id,pd.download_id,d.filename,d.mask,d.date_added
				FROM {$p}product_to_download pd LEFT JOIN {$p}download d ON d.download_id=pd.download_id
				WHERE pd.product_id IN ($list) ORDER BY pd.product_id,pd.download_id";
			foreach ($this->db->query($sql . $end)->rows as $row) {
				if (isset($state[$row['product_id']])) {
					$state[$row['product_id']]['downloads'][(int)$row['download_id']] = $this->downloadHash($row);
				}
			}
		}
		if (isset($fields['seo_keyword'])) {
			$values = "'" . implode("','", $ids) . "'";
			$sql = "SELECT seo_url_id,`value`,keyword,sort_order FROM {$p}seo_url
				WHERE `key`='product_id' AND `value` IN ($values) AND language_id=$language AND store_id=$store ORDER BY seo_url_id";
			foreach ($this->db->query($sql . $end)->rows as $row) {
				if (isset($state[$row['value']])) {
					$state[$row['value']]['seo_keyword'][] = [(int)$row['seo_url_id'], $row['keyword'], (int)$row['sort_order']];
				}
			}
		}
		return $state;
	}

	private function display(string $field, mixed $value): string {
		return match ($field) {
			'downloads' => $this->json(array_keys($value)),
			'images' => implode(' | ', array_column($value, 1)),
			'attributes' => $this->json((object)array_map([$this, 'decode'], $value)),
			'manufacturer' => $this->decode($value[1]),
			'seo_keyword' => count($value) === 1 ? $value[0][1] : '',
			'image' => $value,
			default => $this->decode($value)
		};
	}

	/** _state is private snapshot data; never include it among the exported columns. */
	public function read(array $ids, int $language, int $store, bool $lock = false, ?array $fields = null): array {
		$fields = $fields === null ? self::EMPTY : array_intersect_key(self::EMPTY, array_flip($fields));
		$result = [];
		foreach ($this->loadState($ids, $language, $store, $lock, $fields) as $id => $state) {
			$hashes = [];
			foreach (array_intersect_key($state, $fields) as $field => $value) {
				$result[$id][$field] = $this->display($field, $value);
				$hashes[$field] = hash('sha256', $this->json($value));
			}
			$result[$id]['_state'] = $this->json($hashes);
		}
		return $result;
	}

	private function image(string $path): bool {
		if (!str_starts_with($path, 'catalog/') || mb_strlen($path, 'UTF-8') > 255
			|| preg_match('~[\x00-\x1f\x7f\\\\:|?#]|/(?:\.{0,2})(?:/|$)~', $path)
			|| !in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['jpg','jpeg','png','gif','webp','avif'], true)) {
			return false;
		}
		$root = realpath(DIR_IMAGE . 'catalog');
		$file = realpath(DIR_IMAGE . $path);
		return $root && $file && str_starts_with($file, $root . DIRECTORY_SEPARATOR)
			&& is_file($file) && @getimagesize($file) !== false;
	}

	/** Parse only a flat JSON object. Count string tokens because json_decode silently overwrites duplicate keys. */
	private function attributes(string $value, array $previous): array {
		$object = json_decode($value, false, 3);
		if (!is_object($object) || preg_match_all('/"(?:[^"\\\\]++|\\\\.)*+"/s', $value) !== 2 * count((array)$object)) {
			throw new \DomainException('px_attributes');
		}
		foreach ($object as $id => $text) {
			if (!preg_match('/^[1-9][0-9]{0,9}$/D', $id) || $id > 2147483647 || !is_string($text)
				|| preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $text) || strlen($this->encode($text)) > 65535) {
				throw new \DomainException('px_attributes');
			}
			if (!isset($previous[$id]) || $text !== $this->decode($previous[$id])) {
				$previous[$id] = $this->encode($text);
			}
		}
		ksort($previous, SORT_NUMERIC);
		return $previous;
	}

	private function downloadHash(array $row): string {
		return hash('sha256', $this->json([$row['filename'], $row['mask'], $row['date_added']]));
	}

	private function downloads(string $text): array {
		$list = json_decode($text, false, 3);
		if (!is_array($list)) {
			throw new \DomainException('px_downloads');
		}
		$ids = [];
		foreach ($list as $id) {
			if (!is_int($id) || $id < 1 || $id > 2147483647 || isset($ids[$id])) {
				throw new \DomainException('px_downloads');
			}
			$ids[$id] = '';
		}
		ksort($ids, SORT_NUMERIC);
		return $ids;
	}

	private function target(string $field, string $text, mixed $old): mixed {
		switch ($field) {
			case 'downloads':
				return $this->downloads($text);
			case 'image':
				return $text;
			case 'images':
				$paths = array_map('trim', explode('|', $text));
				$existing = array_column($old, 0, 1);
				$items = [];
				foreach ($paths as $position => $path) {
					$items[] = [$existing[$path] ?? 0, $path, $position];
				}
				return $paths === array_column($old, 1) ? $old : $items;
			case 'attributes':
				return $this->attributes($text, $old);
			case 'manufacturer':
				return [0, $this->encode($text)];
			case 'seo_keyword':
				if (count($old) > 1) {
					throw new \DomainException('px_seo_exists');
				}
				if (mb_strlen($text, 'UTF-8') > 64 || !oc_validate_path($text) || preg_match('~(^/|//|/$)~', $text)) {
					throw new \DomainException('px_seo');
				}
				return [[$old[0][0] ?? 0, $text, $old[0][2] ?? 0]];
			default:
				if (trim($text) === '' || preg_match('/[\x00-\x1f\x7f]/', $text) || mb_strlen($this->encode($text), 'UTF-8') > 255) {
					throw new \DomainException('px_meta');
				}
				return $this->decode($old) === $text ? $old : $this->encode($text);
		}
	}

	/** Resolve exact manufacturer names within one store and reject ambiguous links. */
	private function manufacturers(array $names, int $store, bool $lock): array {
		$values = [];
		foreach ($names as $name) {
			$values[$name] = $this->quote($name);
			$encoded = $this->encode($name);
			$values[$encoded] = $this->quote($encoded);
		}
		if (!$values) {
			return [];
		}
		$p = DB_PREFIX;
		$sql = "SELECT m.manufacturer_id,m.name FROM {$p}manufacturer m JOIN {$p}manufacturer_to_store s
			ON s.manufacturer_id=m.manufacturer_id AND s.store_id=$store WHERE m.name IN (" . implode(',', $values) . ')';
		$matches = [];
		foreach ($this->db->query($sql . ($lock ? ' FOR UPDATE' : ''))->rows as $row) {
			$key = $this->decode($row['name']);
			$matches[$key][] = [(int)$row['manufacturer_id'], $row['name']];
		}
		return $matches;
	}

	/** OpenCart resolves the last path segment across all languages of the store. Use SQL collation. */
	private function seo(array $plans, int $store, bool $lock): array {
		$terms = $tails = [];
		foreach ($plans as $line => $plan) {
			if (isset($plan['to']['seo_keyword'][0])) {
				$path = explode('/', $plan['to']['seo_keyword'][0][1]);
				$tail = $this->quote(end($path));
				$terms[] = 'SELECT ' . (int)$line . " AS n, $tail AS slug";
				$tails[$tail] = $tail;
			}
		}
		if (!$terms) {
			return [];
		}
		$p = DB_PREFIX;
		$sql = "SELECT q.n,s.`key`,s.`value` FROM {$p}seo_url s JOIN (" . implode(' UNION ALL ', $terms) . ") q
			ON SUBSTRING_INDEX(s.keyword,'/',-1)=q.slug WHERE s.store_id=$store
			AND SUBSTRING_INDEX(s.keyword,'/',-1) IN (" . implode(',', $tails) . ')';
		$errors = [];
		foreach ($this->db->query($sql . ($lock ? ' FOR UPDATE' : ''))->rows as $row) {
			$id = $plans[$row['n']]['id'];
			if (!$id || $row['key'] !== 'product_id' || (string)$row['value'] !== (string)$id) {
				$errors[$row['n']] = 'px_seo_exists';
			}
		}
		return $errors;
	}

	/** Called both during dry run and under operation locks. Validate the target and its undo references. */
	private function validate(array &$plans, int $store, bool $lock): array {
		$errors = $names = $ids = $paths = $downloads = [];
		foreach ($plans as $line => $plan) {
			$to = $plan['to'];
			$from = $plan['from'];
			if (isset($to['image']) || isset($to['images'])) {
				$main = $to['image'] ?? $plan['state']['image'];
				$extras = array_column($to['images'] ?? $plan['state']['images'], 1);
				if (in_array('', $extras, true) || in_array($main, $extras, true) || count($extras) !== count(array_unique($extras))) {
					$errors[$line] = 'px_images';
				}
				foreach ([$from, $to] as $side) {
					$files = array_column($side['images'] ?? [], 1);
					if (($side['image'] ?? '') !== '') {
						$files[] = $side['image'];
					}
					foreach ($files as $file) {
						if (!($paths[$file] ??= $this->image($file))) {
							$errors[$line] ??= 'px_image';
						}
					}
				}
			}
			foreach ([$from, $to] as $side) {
				if (isset($side['manufacturer'])) {
					$name = $this->decode($side['manufacturer'][1]);
					if ($name !== '') {
						$names[$name] = $name;
					}
				}
				$ids += $side['attributes'] ?? [];
				$downloads += $side['downloads'] ?? [];
			}
		}
		$available = [];
		if ($ids) {
			$list = implode(',', array_map('intval', array_keys($ids)));
			$sql = 'SELECT attribute_id FROM ' . DB_PREFIX . "attribute WHERE attribute_id IN ($list)";
			$available = array_column($this->db->query($sql . ($lock ? ' FOR UPDATE' : ''))->rows, null, 'attribute_id');
		}
		$files = [];
		if ($downloads) {
			$list = implode(',', array_map('intval', array_keys($downloads)));
			$sql = 'SELECT download_id,filename,mask,date_added FROM ' . DB_PREFIX . "download WHERE download_id IN ($list) ORDER BY download_id";
			foreach ($this->db->query($sql . ($lock ? ' FOR UPDATE' : ''))->rows as $row) {
				$files[$row['download_id']] = $this->downloadHash($row);
			}
		}
		$manufacturers = $this->manufacturers($names, $store, $lock);
		foreach ($plans as $line => &$plan) {
			foreach (['from','to'] as $side) {
				foreach ($plan[$side]['downloads'] ?? [] as $id => $hash) {
					if (!isset($files[$id]) || ($hash !== '' && $hash !== $files[$id])) {
						$errors[$line] = $hash === '' ? 'px_downloads' : 'px_changed';
						break;
					}
					$plan[$side]['downloads'][$id] = $files[$id];
				}
				if (array_diff_key($plan[$side]['attributes'] ?? [], $available)) {
					$errors[$line] = 'px_attributes';
				}
				if (isset($plan[$side]['manufacturer'])) {
					$manufacturer = $plan[$side]['manufacturer'];
					if ($manufacturer === [0, '']) {
						continue;
					}
					$matches = $manufacturers[$this->decode($manufacturer[1])] ?? [];
					if (count($matches) !== 1 || ($manufacturer[0] && $matches[0] !== $manufacturer)) {
						$errors[$line] = 'px_manufacturer';
					} else {
						$plan[$side]['manufacturer'] = $matches[0];
					}
				}
			}
		}
		unset($plan);
		return $errors + $this->seo($plans, $store, $lock);
	}

	public function check(array $rows, array $results, int $language, int $store): array {
		$fields = $plans = [];
		foreach ($rows as $line => $row) {
			if (in_array($results[$line]['status'], ['changed','unchanged','new'], true)) {
				$fields += array_intersect_key(array_filter($row, 'strlen'), self::EMPTY);
			}
		}
		if (!$fields) {
			return $results;
		}
		$states = $this->loadState(array_column($results, 'product_id'), $language, $store, false, $fields);
		foreach ($results as $line => &$result) {
			if (!in_array($result['status'], ['changed','unchanged','new'], true)) {
				continue;
			}
			$id = (int)$result['product_id'];
			$state = $states[$id] ?? self::EMPTY;
			$source = $result['source']['details'] ?? [];
			$hashes = json_decode($source['_state'] ?? '{}', true) ?? [];
			$from = $to = [];
			try {
				foreach (array_intersect_key($rows[$line], $fields) as $field => $text) {
					if ($text === '') {
						continue;
					}
					$current = $this->display($field, $state[$field]);
					if (isset($result['source'])) {
						if (!isset($source[$field])) {
							throw new \DomainException('check_snapshot');
						}
						$old = $source[$field];
						if ($result['source']['csv'] && $text === "'" . $old && preg_match('/^(?:[\t\r\n]|\s*[=+@-])/u', $old)) {
							$text = $old;
						}
						if ($current !== $old || (isset($hashes[$field]) && $hashes[$field] !== hash('sha256', $this->json($state[$field])))) {
							if ($text === $old) {
								continue;
							}
							throw new \DomainException('px_changed');
						}
					}
					$from[$field] = $state[$field];
					$to[$field] = $this->target($field, $text, $state[$field]);
				}
				if ($to) {
					$plans[$line] = compact('from','to','state','id');
				}
			} catch (\DomainException $error) {
				$result['reason'] = $error->getMessage();
				$result['status'] = in_array($result['reason'], ['check_snapshot','px_changed','px_seo_exists'], true) ? 'conflict' : 'error';
			}
		}
		unset($result);
		$errors = $this->validate($plans, $store, false);
		foreach ($plans as $line => $plan) {
			$result = &$results[$line];
			if (isset($errors[$line])) {
				$result['reason'] = $errors[$line];
				$result['status'] = in_array($errors[$line], ['px_seo_exists','px_changed'], true) ? 'conflict' : 'error';
				continue;
			}
			$from = $to = [];
			foreach ($plan['to'] as $field => $next) {
				$previous = $plan['from'][$field];
				if ($result['status'] !== 'new') {
					$result['before'][$field] = $this->display($field, $previous);
				}
				$result['after'][$field] = $this->display($field, $next);
				if ($next !== $previous) {
					$from[$field] = $previous;
					$to[$field] = $next;
				}
			}
			if ($to) {
				$result['meta']['details'] = compact('from','to');
				if ($result['status'] !== 'new') {
					$result['status'] = 'changed';
				}
			}
		}
		unset($result);
		return $results;
	}

	/** Bind generated image and SEO IDs from the journal before comparing a rollback. */
	public function guard(array $rows, int $language, int $store, bool $rollback, bool $preview): array {
		$fields = $plans = $checks = $restore = [];
		foreach ($rows as $row) {
			$fields += array_intersect_key($row['after'], self::EMPTY);
			$fields += array_intersect_key($row['meta']['details']['to'] ?? [], self::EMPTY);
		}
		if (!$fields) {
			return [];
		}
		$states = $this->loadState(array_column($rows, 'product_id'), $language, $store, !$preview, $fields);
		foreach ($rows as $line => $row) {
			$id = (int)$row['product_id'];
			$state = $states[$id] ?? self::EMPTY;
			if (!$row['new']) {
				foreach (array_intersect_key($row['after'], self::EMPTY) as $field => $value) {
					$checks[$line]['current'][$field] = $this->display($field, $state[$field]);
				}
			}
			if (empty($row['meta']['details']) || ($rollback && $row['new'])) {
				continue;
			}
			$details = $row['meta']['details'];
			$from = $details[$rollback ? 'to' : 'from'];
			$to = $details[$rollback ? 'from' : 'to'];
			if ($rollback) {
				foreach (['images','seo_keyword'] as $field) {
					foreach ($from[$field] ?? [] as $index => $item) {
						if (!$item[0]) {
							$from[$field][$index][0] = $row['meta']['details_after'][$field][$index] ?? 0;
						}
					}
				}
			}
			foreach ($from as $field => $expected) {
				if ($state[$field] !== $expected) {
					$checks[$line]['reason'] = 'px_changed';
					continue 2;
				}
			}
			if ($rollback && isset($to['images'])) {
				foreach (array_diff(array_column($to['images'], 0), array_column($from['images'], 0)) as $key) {
					$restore[(int)$key] = $line;
				}
			}
			$plans[$line] = compact('id','state','from','to');
		}
		if ($restore) {
			$list = implode(',', array_keys($restore));
			$sql = 'SELECT product_image_id FROM ' . DB_PREFIX . "product_image WHERE product_image_id IN ($list)";
			foreach ($this->db->query($sql . ($preview ? '' : ' FOR UPDATE'))->rows as $image) {
				$checks[$restore[$image['product_image_id']]]['reason'] = 'px_changed';
			}
		}
		$errors = $this->validate($plans, $store, !$preview);
		foreach ($plans as $line => $plan) {
			if (isset($errors[$line])) {
				$checks[$line]['reason'] = $errors[$line];
			} else {
				$checks[$line]['patch'] = $plan;
			}
		}
		return $checks;
	}

	/** The enclosing transaction also covers product creation, stock changes and journal writes. */
	public function write(array $patches, int $language, int $store): array {
		$p = DB_PREFIX;
		$columns = $insert = $remove = $ids = $fields = [];
		foreach ($patches as $line => $patch) {
			$id = (int)$patch['id'];
			$ids[$line] = $id;
			$fields += $patch['to'];
			foreach ($patch['to'] as $field => $value) {
				$old = $patch['from'][$field];
				switch ($field) {
					case 'image':
						$columns['product']['image'][$id] = $this->quote($value);
						break;
					case 'manufacturer':
						$columns['product']['manufacturer_id'][$id] = (int)$value[0];
						break;
					case 'meta_title':
					case 'meta_keyword':
					case 'meta_description':
						$columns['product_description'][$field][$id] = $this->quote($value);
						break;
					case 'downloads':
						foreach (array_keys(array_diff_key($old, $value)) as $key) {
							$remove['product_to_download'][] = "($id," . (int)$key . ')';
						}
						foreach (array_keys(array_diff_key($value, $old)) as $key) {
							$insert['product_to_download'][] = "($id," . (int)$key . ')';
						}
						break;
					case 'attributes':
						foreach ($old as $attr => $text) {
							if (($value[$attr] ?? null) !== $text) {
								$remove['product_attribute'][] = "($id," . (int)$attr . ",$language)";
							}
						}
						foreach ($value as $attr => $text) {
							if (($old[$attr] ?? null) !== $text) {
								$insert['product_attribute'][] = "($id," . (int)$attr . ",$language," . $this->quote($text) . ')';
							}
						}
						break;
					case 'images':
						foreach ($old as $item) {
							$remove['product_image'][] = "($id," . (int)$item[0] . ')';
						}
						foreach ($value as [$key, $path, $sort]) {
							$insert['product_image'][] = "($id," . ($key ? (int)$key : 'NULL') . ',' . $this->quote($path) . ',' . (int)$sort . ')';
						}
						break;
					case 'seo_keyword':
						if ($old) {
							$remove['seo_url'][] = (int)$old[0][0];
						}
						if ($value) {
							[$key, $keyword, $sort] = $value[0];
							$insert['seo_url'][] = '(' . ($key ? (int)$key : 'NULL') . ",$store,$language,'product_id','$id',"
								. $this->quote($keyword) . ',' . (int)$sort . ')';
						}
						break;
				}
			}
		}
		DetailFields::checkAccess($this->user, array_keys($fields));
		foreach ($columns as $table => $values) {
			$scope = $table === 'product_description' ? " AND language_id=$language" : '';
			foreach ($values as $column => $data) {
				$cases = [];
				foreach ($data as $id => $value) {
					$cases[] = "WHEN $id THEN $value";
				}
				$this->db->query("UPDATE $p$table SET $column=CASE product_id " . implode(' ', $cases)
					. " ELSE $column END WHERE product_id IN (" . implode(',', array_keys($data)) . ')' . $scope);
			}
		}
		$keys = [
			'product_to_download' => '(product_id,download_id)',
			'product_image' => '(product_id,product_image_id)',
			'product_attribute' => '(product_id,attribute_id,language_id)',
			'seo_url' => 'seo_url_id'
		];
		foreach ($remove as $table => $values) {
			$this->db->query("DELETE FROM $p$table WHERE {$keys[$table]} IN (" . implode(',', $values) . ')');
			if ($this->db->countAffected() !== count($values)) {
				throw new \RuntimeException('Unexpected product details count');
			}
		}
		$names = [
			'product_to_download' => 'product_id,download_id',
			'product_image' => 'product_id,product_image_id,image,sort_order',
			'product_attribute' => 'product_id,attribute_id,language_id,text',
			'seo_url' => 'seo_url_id,store_id,language_id,`key`,`value`,keyword,sort_order'
		];
		foreach ($insert as $table => $values) {
			$this->db->query("INSERT INTO $p$table ({$names[$table]}) VALUES " . implode(',', $values));
		}
		// Read generated IDs in one batch. Do not infer them from LAST_INSERT_ID or auto_increment_increment.
		$actual = $this->loadState($ids, $language, $store, true, $fields);
		$generated = [];
		foreach ($patches as $line => $patch) {
			$id = $ids[$line];
			foreach ($patch['to'] as $field => $expected) {
				if ($field === 'images' || $field === 'seo_keyword') {
					foreach ($expected as $i => $item) {
						if (!$item[0]) {
							$generated[$line][$field][$i] = $expected[$i][0] = $actual[$id][$field][$i][0] ?? 0;
						}
					}
				}
				if (($actual[$id][$field] ?? null) !== $expected) {
					throw new \RuntimeException('Unexpected product details after write');
				}
			}
		}
		return $generated;
	}
}
