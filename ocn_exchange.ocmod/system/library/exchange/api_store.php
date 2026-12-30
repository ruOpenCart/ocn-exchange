<?php
declare(strict_types=1);

namespace Ocn\Exchange;

/** A single consumer per stream. Store only IDs and digests, never full personal data. */
final class ApiStore {
	private const PREFIX = DB_PREFIX . 'ocn_exchange_api_';
	private const SIZE = 100;

	public function __construct(private object $db) {}

	private function transaction(callable $run): array {
		$this->db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
		$this->db->query('START TRANSACTION');
		try {
			$result = $run();
			$this->db->query('COMMIT');
			return $result;
		} catch (\Throwable $e) {
			$this->db->query('ROLLBACK');
			throw $e;
		}
	}

	private function source(string $resource): array {
		$p = DB_PREFIX;
		return match ($resource) {
			'products' => ['product_id', 'p.product_id,p.model,p.master_id,p.price,p.quantity,p.status,p.date_modified',
				"{$p}product p JOIN {$p}product_to_store s ON s.product_id=p.product_id WHERE s.store_id=0"],
			'orders' => ['order_id', 'p.order_id,p.customer_id,p.order_status_id,p.total,p.currency_code,p.currency_value,p.date_added',
				"`{$p}order` p WHERE p.store_id=0 AND p.order_status_id>0"],
			'customers' => ['customer_id', 'p.customer_id,p.customer_group_id,p.firstname,p.lastname,p.email,p.status',
				"{$p}customer p WHERE p.store_id=0"]
		};
	}

	private function item(array $row): array {
		foreach (['product_id','master_id','quantity','status','order_id','order_status_id','customer_id','customer_group_id'] as $field) {
			if (isset($row[$field])) {
				$row[$field] = (int)$row[$field];
			}
		}
		$row['revision'] = hash('sha256', json_encode($row, JSON_THROW_ON_ERROR));
		return $row;
	}

	public function page(string $resource, int $after): array {
		[$id, $fields, $from] = $this->source($resource);
		$rows = $this->db->query("SELECT $fields FROM $from AND p.$id>$after ORDER BY p.$id LIMIT " . (self::SIZE + 1))->rows;
		$more = count($rows) > self::SIZE;
		if ($more) {
			array_pop($rows);
		}
		return ['items' => array_map([$this, 'item'], $rows), 'after' => $more ? (int)end($rows)[$id] : null];
	}

	/** Only acknowledge the preceding page after the client presents its checkpoint. */
	public function changes(string $resource, string $checkpoint): array {
		[$id] = $this->source($resource);
		return $this->transaction(function () use ($resource, $checkpoint, $id): array {
			$p = self::PREFIX;
			$row = $this->db->query("SELECT * FROM {$p}sync WHERE stream='$resource' FOR UPDATE")->row;
			if (!$row) {
				throw new ApiError('not_installed', 503);
			}
			$after = (int)$row['after_id'];
			if ($checkpoint === 'reset') {
				$this->db->query("DELETE FROM {$p}seen WHERE stream='$resource'");
				$after = 0;
				$checkpoint = '';
			} elseif ($checkpoint !== '' && $checkpoint === $row['pending']) {
				$after = (int)$row['pending_after'];
				$replace = $remove = [];
				foreach (json_decode($row['revisions'], true, 3, JSON_THROW_ON_ERROR) as $entity => $revision) {
					$entity = (int)$entity;
					if ($revision === null) {
						$remove[] = $entity;
					} else {
						$replace[] = "('$resource',$entity,'" . $this->db->escape($revision) . "')";
					}
				}
				if ($replace) {
					$this->db->query("REPLACE INTO {$p}seen (stream,entity,revision) VALUES " . implode(',', $replace));
				}
				if ($remove) {
					$this->db->query("DELETE FROM {$p}seen WHERE stream='$resource' AND entity IN (" . implode(',', $remove) . ')');
				}
			} elseif ($checkpoint !== $row['accepted']) {
				throw new ApiError('checkpoint_conflict', 409);
			}

			// Merge two keyset pages to include records removed from the visible scope.
			$page = $this->page($resource, $after);
			$current = array_column($page['items'], null, $id);
			$seen = $this->db->query("SELECT entity,revision FROM {$p}seen WHERE stream='$resource'
				AND entity>$after ORDER BY entity LIMIT " . (self::SIZE + 1))->rows;
			$known = array_column($seen, 'revision', 'entity');
			$keys = array_keys($current + $known);
			sort($keys, SORT_NUMERIC);
			$more = $page['after'] !== null || count($keys) > self::SIZE;
			$items = $revisions = [];
			$next = 0;
			foreach (array_slice($keys, 0, self::SIZE) as $entity) {
				$next = (int)$entity;
				$revision = $current[$entity]['revision'] ?? null;
				if (($known[$entity] ?? null) !== $revision) {
					$items[] = $current[$entity] ?? [$id => $next, 'removed' => true];
					$revisions[$entity] = $revision;
				}
			}
			$next = $more ? $next : 0;
			$token = bin2hex(random_bytes(16));
			$json = $this->db->escape(json_encode($revisions, JSON_THROW_ON_ERROR));
			$this->db->query("UPDATE {$p}sync SET accepted='$checkpoint',after_id=$after,pending='$token',
				pending_after=$next,revisions='$json' WHERE stream='$resource'");
			return ['items' => $items, 'checkpoint' => $token, 'more' => $more];
		});
	}

	public function update(string $key, array $data): array {
		$p = DB_PREFIX;
		$log = self::PREFIX . 'write';
		$names = "{$p}product,{$p}product_to_store,{$p}product_option_value,{$p}ocn_exchange_mutex,$log";
		$count = $this->db->query("SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
			AND FIND_IN_SET(TABLE_NAME,'" . $this->db->escape($names) . "') AND ENGINE='InnoDB'")->row['n'];
		if ((int)$count !== 5) {
			throw new ApiError('innodb_required', 503);
		}
		return $this->transaction(function () use ($p, $key, $data, $log): array {
			if (!$this->db->query("SELECT id FROM {$p}ocn_exchange_mutex WHERE id=1 FOR UPDATE")->row) {
				throw new ApiError('not_installed', 503);
			}
			$payload = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
			$this->db->query("DELETE FROM $log WHERE created<UTC_TIMESTAMP()-INTERVAL 30 DAY LIMIT 100");
			$prior = $this->db->query("SELECT payload_hash,revision FROM $log WHERE request_hash='$key' FOR UPDATE")->row;
			$id = (int)$data['product_id'];
			if ($prior) {
				if (!hash_equals($prior['payload_hash'], $payload)) {
					throw new ApiError('key_conflict', 409);
				}
				return ['product_id' => $id, 'revision' => $prior['revision'], 'replayed' => true];
			}
			[, $fields, $from] = $this->source('products');
			$select = "SELECT $fields FROM $from AND p.product_id=$id FOR UPDATE";
			$row = $this->db->query($select)->row;
			if (!$row || !hash_equals($this->item($row)['revision'], $data['revision'])) {
				throw new ApiError('revision_conflict', 409);
			}
			$stores = $this->db->query("SELECT store_id FROM {$p}product_to_store WHERE product_id=$id FOR UPDATE")->rows;
			if (count($stores) !== 1 || $row['master_id']
				|| $this->db->query("SELECT product_id FROM {$p}product WHERE master_id=$id LIMIT 1")->row
				|| $this->db->query("SELECT product_id FROM {$p}product_option_value WHERE product_id=$id AND subtract=1 LIMIT 1")->row) {
				throw new ApiError('dependent_or_shared', 409);
			}
			$set = [];
			foreach (['price', 'quantity'] as $field) {
				if (isset($data[$field]) && (string)$data[$field] !== (string)$row[$field]) {
					$set[] = "$field='" . $this->db->escape((string)$data[$field]) . "'";
				}
			}
			if ($set) {
				$this->db->query("UPDATE {$p}product SET " . implode(',', $set) . ",date_modified=NOW() WHERE product_id=$id");
				if ($this->db->countAffected() !== 1) {
					throw new ApiError('revision_conflict', 409);
				}
				$row = $this->db->query($select)->row;
			}
			$revision = $this->item($row)['revision'];
			$this->db->query("INSERT INTO $log (request_hash,payload_hash,revision,created)
				VALUES ('$key','$payload','$revision',UTC_TIMESTAMP())");
			return ['product_id' => $id, 'revision' => $revision, 'replayed' => false];
		});
	}
}
