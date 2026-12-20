<?php
namespace Opencart\Admin\Model\Extension\OcnExchange\Module;

/** Category plans refer to existing IDs and use negative, local IDs for new rows until creation. */
class CategoryExchange extends \Opencart\System\Engine\Model {
	private const SEP = ' > ';

	private function tree(int $language, bool $lock = false): array {
		$p = DB_PREFIX;
		$suffix = $lock ? ' FOR UPDATE' : '';
		$nodes = [];
		$sql = "SELECT c.category_id, c.parent_id, c.status, d.name FROM {$p}category c
			LEFT JOIN {$p}category_description d ON d.category_id=c.category_id AND d.language_id=$language
			ORDER BY c.category_id" . $suffix;
		foreach ($this->db->query($sql)->rows as $row) {
			$nodes[(int)$row['category_id']] = [
				'name' => html_entity_decode((string)$row['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
				'parent' => (int)$row['parent_id'], 'status' => (string)$row['status'], 'stores' => []
			];
		}
		foreach ($this->db->query("SELECT category_id, store_id FROM {$p}category_to_store ORDER BY category_id, store_id" . $suffix)->rows as $row) {
			if (isset($nodes[$row['category_id']])) {
				$nodes[$row['category_id']]['stores'][] = (int)$row['store_id'];
			}
		}
		return $nodes;
	}

	/** Resolve from parent_id, without SQL path concatenation or a recursive query per row. */
	private function chain(array $nodes, int $id): array {
		$chain = [];
		while ($id !== 0) {
			if (isset($chain[$id])) {
				throw new \DomainException('category_cycle');
			}
			if (!isset($nodes[$id])) {
				throw new \DomainException('category_parent');
			}
			$chain[$id] = $id;
			$id = $nodes[$id]['parent'];
		}
		return array_reverse($chain);
	}

	private function path(array $nodes, int $id): string {
		$parts = [];
		foreach ($this->chain($nodes, $id) as $ancestor) {
			$name = $nodes[$ancestor]['name'];
			if ($name === '' || str_contains($name, self::SEP)) {
				throw new \DomainException('category_name');
			}
			$parts[] = $name;
		}
		return implode(self::SEP, $parts);
	}

	private function index(array $nodes): array {
		$paths = [];
		foreach ($nodes as $id => $node) {
			try {
				$path = $this->path($nodes, $id);
				$paths[$path][] = $id;
			} catch (\DomainException) {
				// A broken branch must not prevent imports in another branch.
			}
		}
		return $paths;
	}

	private function canonical(string $path): string {
		if ($path === '') {
			return '';
		}
		$parts = array_map('trim', explode(self::SEP, $path));
		if (in_array('', $parts, true)) {
			throw new \DomainException('category_path_invalid');
		}
		return implode(self::SEP, $parts);
	}

	private function id(string $value): int {
		if (!preg_match('/^(0|[1-9][0-9]{0,9})$/D', $value) || $value > 2147483647) {
			throw new \DomainException('category_id_invalid');
		}
		return (int)$value;
	}

	private function unique(array $matches): int {
		if (count($matches) > 1) {
			throw new \DomainException('category_ambiguous');
		}
		return $matches[0] ?? 0;
	}

	public function resolve(array $values, int $language_id, int $store_id): array {
		if (!$values) {
			return [];
		}
		$nodes = $this->tree($language_id);
		$paths = $this->index($nodes);
		$result = [];
		foreach ($values as $raw) {
			$value = trim((string)$raw);
			try {
				$id = ctype_digit($value) ? $this->id($value) : $this->unique($paths[$this->canonical($value)] ?? []);
				$result[$raw] = in_array($store_id, $nodes[$id]['stores'] ?? [], true) ? $id : 0;
			} catch (\DomainException) {
				$result[$raw] = 0;
			}
		}
		return $result;
	}

	private function fields(array $nodes, int $id): array {
		return ['name' => $nodes[$id]['name'], 'category_path' => $this->path($nodes, $id), 'status' => $nodes[$id]['status']];
	}

	private function draft(array $row, array $nodes, array $paths, int $store): array {
		$row = array_map('trim', $row) + array_fill_keys(['category_id', 'category_path', 'name', 'parent_id', 'parent_path', 'status'], '');
		$path = $this->canonical($row['category_path']);
		$parentPath = $this->canonical($row['parent_path']);
		$id = $row['category_id'] !== '' ? $this->id($row['category_id']) : $this->unique($paths[$path] ?? []);
		if ($row['category_id'] !== '' && (!$id || !isset($nodes[$id]))) {
			throw new \DomainException('category_unknown');
		}
		if ($id && $path !== '' && $this->path($nodes, $id) !== $path) {
			throw new \DomainException('category_mismatch');
		}
		if ($id && !in_array($store, $nodes[$id]['stores'], true)) {
			throw new \DomainException('category_store');
		}
		$name = $row['name'];
		if (!$id && $path !== '') {
			$parts = explode(self::SEP, $path);
			$leaf = array_pop($parts);
			$prefix = implode(self::SEP, $parts);
			if (($name !== '' && $name !== $leaf) || ($parentPath !== '' && $parentPath !== $prefix)) {
				throw new \DomainException('category_mismatch');
			}
			$name = $leaf;
			$parentPath = $prefix;
		}
		if ($name === '') {
			$name = $nodes[$id]['name'] ?? '';
		}
		if ($name === '' || mb_strlen($this->encode($name), 'UTF-8') > 255 || str_contains($name, self::SEP)
			|| preg_match('/[\x00-\x1F]/', $name)) {
			throw new \DomainException('category_name');
		}
		$status = $row['status'] === '' ? ($nodes[$id]['status'] ?? '0') : $row['status'];
		if (!in_array($status, ['0', '1'], true)) {
			throw new \DomainException('category_status');
		}
		$parent = null;
		if ($row['parent_id'] !== '') {
			$parent = $this->id($row['parent_id']);
			if ($parent && !isset($nodes[$parent])) {
				throw new \DomainException('category_parent');
			}
			if ((!$id && $path !== '' || $parentPath !== '') && $this->path($nodes, $parent) !== $parentPath) {
				throw new \DomainException('category_mismatch');
			}
		} elseif ($parentPath === '') {
			$parent = $nodes[$id]['parent'] ?? 0;
		}
		if ($parent !== null) {
			$parentPath = $this->path($nodes, $parent);
		}
		$destination = ($parentPath === '' ? '' : $parentPath . self::SEP) . $name;
		return compact('id', 'name', 'status', 'parent', 'parentPath', 'destination');
	}

	private function invalid(string $code): array {
		$conflict = in_array($code, ['category_duplicate', 'category_mismatch', 'category_ambiguous'], true);
		return ['status' => $conflict ? 'conflict' : 'error', 'reason' => $code, 'product_id' => 0,
			'before' => [], 'after' => [], 'order' => 0, 'meta' => []];
	}

	public function check(array $rows, array $config): array {
		$language = (int)$config['language_id'];
		$store = (int)$config['store_id'];
		if (!$this->db->query('SELECT language_id FROM ' . DB_PREFIX . "language WHERE language_id=$language")->rows
			|| ($store && !$this->db->query('SELECT store_id FROM ' . DB_PREFIX . "store WHERE store_id=$store")->rows)) {
			throw new \DomainException('catalog_scope');
		}
		$nodes = $this->tree($language);
		$paths = $this->index($nodes);
		$planned = $nodes;
		$drafts = $lines = $destinations = $result = [];
		$next = -1;
		foreach ($rows as $line => $row) {
			try {
				$draft = $this->draft($row, $nodes, $paths, $store);
				$id = $draft['id'] ?: $next--;
				$drafts[$line] = ['ref' => $id] + $draft;
				$lines[$id][] = $line;
				$destinations[$draft['destination']][] = $id;
			} catch (\DomainException $e) {
				$result[$line] = $this->invalid($e->getMessage());
			}
		}

		// Resolve all references before traversing the proposed graph, even for child-first files.
		foreach ($drafts as $line => $draft) {
			$id = $draft['ref'];
			try {
				if (count($lines[$id]) > 1) {
					throw new \DomainException('category_duplicate');
				}
				$parent = $draft['parent'];
				if ($parent === null) {
					$path = $draft['parentPath'];
					$parent = $this->unique($paths[$path] ?? $destinations[$path] ?? []);
					if (!$parent) {
						throw new \DomainException('category_parent');
					}
				}
				$planned[$id] = ['name' => $draft['name'], 'status' => $draft['status'],
					'parent' => $parent, 'stores' => $nodes[$id]['stores'] ?? [$store]];
			} catch (\DomainException $e) {
				$result[$line] = $this->invalid($e->getMessage());
			}
		}

		$finalPaths = $this->index($planned);
		foreach ($drafts as $line => $draft) {
			if (isset($result[$line])) {
				continue;
			}
			$id = $draft['ref'];
			try {
				$chain = $this->chain($planned, $id);
				$parent = $planned[$id]['parent'];
				$old = $nodes[$id]['parent'] ?? 0;
				$before = $id > 0 ? $this->fields($nodes, $id) : [];
				$after = $this->fields($planned, $id);
				if ($parent && ($id < 0 || $old !== $parent) && array_diff($planned[$id]['stores'], $planned[$parent]['stores'])) {
					throw new \DomainException('category_store');
				}
				if (($id < 0 || $before['category_path'] !== $after['category_path'])
					&& count($finalPaths[$after['category_path']] ?? []) > 1) {
					throw new \DomainException('category_duplicate');
				}
				$changed = $id < 0 || $before['name'] !== $after['name'] || $before['status'] !== $after['status'] || $old !== $parent;
				$meta = ['language_id' => $language, 'store_id' => $store, 'old' => $old, 'parent' => max(0, $parent),
					'parent_line' => $parent < 0 ? $lines[$parent][0] : 0,
					'pending' => $parent < 0, 'path' => $this->path($planned, $parent), 'stores' => $planned[$id]['stores']];
				$result[$line] = ['status' => $id < 0 ? 'new' : ($changed ? 'changed' : 'unchanged'), 'reason' => '',
					'product_id' => max(0, $id), 'before' => $before, 'after' => $after, 'order' => count($chain), 'meta' => $meta];
			} catch (\DomainException $e) {
				$result[$line] = $this->invalid($e->getMessage());
			}
		}
		// Excluding a rejected parent must never turn its child into a root category.
		uasort($result, static fn(array $a, array $b) => $a['order'] <=> $b['order']);
		foreach ($result as $line => $item) {
			$parentLine = $item['meta']['parent_line'] ?? 0;
			if ($parentLine && $result[$parentLine]['status'] !== 'new') {
				$result[$line] = $this->invalid('category_parent');
			}
		}
		ksort($result, SORT_NUMERIC);
		return $result;
	}

	private function encode(string $value): string {
		return htmlspecialchars($value, ENT_COMPAT, 'UTF-8');
	}

	/** Match preceding pages by journal line, never by a similarly named category alone. */
	private function createdParents(array $rows, string $operation): array {
		$lines = [];
		foreach ($rows as $row) {
			$line = (int)$row['meta']['parent_line'];
			if ($line && !isset($rows[$line])) {
				$lines[$line] = $line;
			}
		}
		if (!$lines) {
			return [];
		}
		$sql = 'SELECT line, product_id FROM ' . DB_PREFIX . "ocn_exchange_journal WHERE operation='" . $this->db->escape($operation)
			. "' AND status='applied' AND line IN (" . implode(',', $lines) . ')';
		return array_map('intval', array_column($this->db->query($sql)->rows, 'product_id', 'line'));
	}

	/** Caller controls the transaction and orders rows by depth (reverse order for rollback). */
	public function apply(array $rows, bool $rollback, bool $preview): array {
		if (!$rows) {
			return [];
		}
		$language = (int)reset($rows)['meta']['language_id'];
		$nodes = $this->tree($language, !$preview);
		$paths = $this->index($nodes);
		$children = [];
		foreach ($nodes as $nodeId => $node) {
			$children[$node['parent']][$nodeId] = $nodeId;
		}
		$languages = array_map('intval', array_column($this->db->query('SELECT language_id FROM ' . DB_PREFIX . 'language')->rows, 'language_id'));
		$stores = array_merge([0], array_map('intval', array_column($this->db->query('SELECT store_id FROM ' . DB_PREFIX . 'store')->rows, 'store_id')));
		$result = [];
		$next = -1;
		$operation = reset($rows)['operation'] ?? '';
		$created = !$preview && !$rollback && $operation !== '' ? $this->createdParents($rows, $operation) : [];
		foreach ($rows as $line => $row) {
			$meta = $row['meta'];
			$id = (int)$row['product_id'];
			$new = (bool)$row['new'];
			$current = [];
			$bound = $new ? [$meta['store_id']] : ($nodes[$id]['stores'] ?? []);
			$reason = '';
			try {
				if ($new && $rollback) {
					throw new \DomainException('category_no_delete');
				}
				if ($language !== $meta['language_id'] || !in_array($language, $languages, true)
					|| !in_array($meta['store_id'], $stores, true) || !$new && !isset($nodes[$id])) {
					throw new \DomainException('category_unknown');
				}
				$current = $new ? [] : $this->fields($nodes, $id);
				if ($bound !== $meta['stores'] || isset($row['stores']) && $row['stores'] !== $bound) {
					throw new \DomainException('category_store');
				}
				$from = $rollback ? $row['after'] : $row['before'];
				$to = $rollback ? $row['before'] : $row['after'];
				$parent = $meta['parent'];
				if ($meta['pending']) {
					$parent = $this->unique($paths[$meta['path']] ?? []);
					$parentLine = $meta['parent_line'];
					$priorPagePreview = $preview && !$rollback && !isset($rows[$parentLine]);
					$expectedParent = $rollback ? $parent : ($created[$parentLine] ?? null);
					if ($priorPagePreview ? $parent !== 0 : (!$parent || $expectedParent !== $parent)) {
						throw new \DomainException('category_parent');
					}
				}
				$expected = $rollback ? $parent : $meta['old'];
				$target = $rollback ? $meta['old'] : $parent;
				if (!$new && ($nodes[$id]['parent'] !== $expected || $current['name'] !== $from['name']
					|| ($from['status'] !== $to['status'] && $current['status'] !== $from['status']))) {
					throw new \DomainException('category_stale');
				}
				if ($target && !isset($nodes[$target])) {
					throw new \DomainException('category_parent');
				}
				if ($target && ($new || $expected !== $target) && array_diff($bound, $nodes[$target]['stores'])) {
					throw new \DomainException('category_store');
				}
				if (!$preview && !$rollback && $this->path($nodes, $target) !== $meta['path']) {
					throw new \DomainException('category_stale');
				}
				if (!$new && in_array($id, $this->chain($nodes, $target), true)) {
					throw new \DomainException('category_cycle');
				}
				$destination = $to['category_path'];
				if (($new || $from['name'] !== $to['name'] || $expected !== $target)
					&& array_diff($paths[$destination] ?? [], [$id])) {
					throw new \DomainException('category_duplicate');
				}
				if (!$new && $from['status'] === $to['status']) {
					$to['status'] = $current['status'];
				}
				if ($new) {
					// In preview a parent may still be pending on a preceding page.
					$id = $preview ? $next-- : $this->create($to, $target, $bound, $languages);
					$created[$line] = $id;
					$nodes[$id] = ['name' => $to['name'], 'status' => $to['status'], 'parent' => $target, 'stores' => $bound];
					$children[$target][$id] = $id;
					$paths[$destination][] = $id;
				} else {
					$move = $nodes[$id]['parent'] !== $target;
					$rename = $current['name'] !== $to['name'];
					$branch = [];
					if ($move || $rename) {
						$stack = [$id];
						while ($stack) {
							$child = array_pop($stack);
							$branch[$child] = $this->path($nodes, $child);
							foreach ($children[$child] ?? [] as $nextId) {
								$stack[] = $nextId;
							}
						}
					}
					if (!$preview) {
						$this->edit($id, $language, $current, $to, $move ? $target : null, $nodes, $children);
					}
					unset($children[$nodes[$id]['parent']][$id]);
					$children[$target][$id] = $id;
					$nodes[$id]['name'] = $to['name'];
					$nodes[$id]['status'] = $to['status'];
					$nodes[$id]['parent'] = $target;
					foreach ($branch as $child => $oldPath) {
						$paths[$oldPath] = array_values(array_diff($paths[$oldPath] ?? [], [$child]));
						$paths[$this->path($nodes, $child)][] = $child;
					}
				}
			} catch (\DomainException $e) {
				$reason = $e->getMessage();
			}
			$result[$line] = ['product_id' => max(0, $id), 'status' => $reason !== '' ? 'conflict' : ($preview ? 'ready' : 'applied'),
				'reason' => $reason, 'stores' => $bound, 'current' => $current];
		}
		return $result;
	}

	private function create(array $to, int $parent, array $stores, array $languages): int {
		$this->load->model('catalog/category');
		$name = $this->encode($to['name']);
		$description = ['name' => $name, 'meta_title' => $name, 'description' => '', 'meta_description' => '', 'meta_keyword' => ''];
		try {
			return $this->model_catalog_category->addCategory([
				'parent_id' => $parent, 'category_description' => array_fill_keys($languages, $description),
				'category_store' => $stores, 'category_seo_url' => [], 'image' => '', 'sort_order' => 0, 'status' => (int)$to['status']
			]);
		} catch (\DomainException $error) {
			// A third-party event may have failed after insertion. Roll back the entire batch.
			throw new \RuntimeException('Category creation failed', 0, $error);
		}
	}

	private function edit(int $id, int $language, array $current, array $to, ?int $parent, array $nodes, array $children): void {
		$p = DB_PREFIX;
		$set = [];
		if ($parent !== null) {
			$this->move($id, $parent, $nodes, $children);
			$set[] = "parent_id=$parent";
		}
		if ($current['status'] !== $to['status']) {
			$set[] = 'status=' . (int)$to['status'];
		}
		if ($set) {
			$this->db->query("UPDATE {$p}category SET " . implode(',', $set) . " WHERE category_id=$id");
		}
		if ($current['name'] !== $to['name']) {
			$name = $this->db->escape($this->encode($to['name']));
			$this->db->query("UPDATE {$p}category_description SET name='$name' WHERE category_id=$id AND language_id=$language");
		}
	}

	/** Rebuild only the moved branch. Keep existing SEO keywords, layouts, filters and descriptions. */
	private function move(int $id, int $parent, array $nodes, array $children): void {
		$p = DB_PREFIX;
		$old = $this->chain($nodes, $id);
		$prefix = [...$this->chain($nodes, $parent), $id];
		$paths = [];
		$stack = [[$id, []]];
		while ($stack) {
			[$child, $suffix] = array_pop($stack);
			$paths[$child] = [...$prefix, ...$suffix];
			foreach ($children[$child] ?? [] as $next) {
				$stack[] = [$next, [...$suffix, $next]];
			}
		}
		// Finish validation before the first write so a conflict cannot leave a partial branch.
		foreach ($paths as $chain) {
			if (strlen(implode('_', $chain)) > 255) {
				throw new \DomainException('category_depth');
			}
		}
		foreach (array_chunk($paths, 100, true) as $chunk) {
			$tuples = $cases = $keys = [];
			foreach ($chunk as $child => $chain) {
				foreach ($chain as $level => $ancestor) {
					$tuples[] = "($child,$ancestor,$level)";
				}
				$before = implode('_', [...$old, ...array_slice($chain, count($prefix))]);
				$after = implode('_', $chain);
				$keys[] = "'$before'";
				$cases[] = "WHEN '$before' THEN '$after'";
			}
			$this->db->query("DELETE FROM {$p}category_path WHERE category_id IN (" . implode(',', array_keys($chunk)) . ')');
			$this->db->query("INSERT INTO {$p}category_path (category_id, path_id, level) VALUES " . implode(',', $tuples));
			$this->db->query("UPDATE {$p}seo_url SET value=CASE value " . implode(' ', $cases)
				. " ELSE value END WHERE `key`='path' AND value IN (" . implode(',', $keys) . ')');
		}
	}
}
