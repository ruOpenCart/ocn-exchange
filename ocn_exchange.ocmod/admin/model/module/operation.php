<?php
namespace Opencart\Admin\Model\Extension\OcnExchange\Module;

use Ocn\Exchange\Csv;

/** Only this model advances a confirmed operation. Its journal is independent of the input file. */
class Operation extends \Opencart\System\Engine\Model {
	private const BATCH = 100;
	private const FINISHED = ['done', 'cancelled'];
	private const OP = DB_PREFIX . 'ocn_exchange_operation';
	private const LOG = DB_PREFIX . 'ocn_exchange_journal';

	public function install(): void {
		$this->db->query('CREATE TABLE IF NOT EXISTS ' . self::OP . " (
			operation CHAR(32) CHARACTER SET ascii PRIMARY KEY, user_id INT NOT NULL,
			source_id CHAR(32) CHARACTER SET ascii NOT NULL, kind VARCHAR(10) NOT NULL,
			state VARCHAR(12) NOT NULL, fingerprint CHAR(64) NOT NULL, proof CHAR(64) NOT NULL,
			format VARCHAR(8) NOT NULL, created DATETIME NOT NULL, finished DATETIME NULL,
			expires DATETIME NOT NULL, total INT NOT NULL, excluded INT NOT NULL,
			processed INT NOT NULL DEFAULT 0, applied INT NOT NULL DEFAULT 0,
			reversed INT NOT NULL DEFAULT 0, undo_id CHAR(32) NOT NULL DEFAULT '',
			INDEX(user_id,created), INDEX(source_id,kind), INDEX(expires)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		$this->db->query('CREATE TABLE IF NOT EXISTS ' . self::LOG . " (
			operation CHAR(32) CHARACTER SET ascii NOT NULL, line INT NOT NULL, product_id INT NOT NULL,
			status VARCHAR(16) NOT NULL, reason VARCHAR(64) NOT NULL, payload TEXT NOT NULL,
			reverted TINYINT NOT NULL DEFAULT 0, written DATETIME NULL,
			PRIMARY KEY(operation,line), INDEX(operation,status,line)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
	}

	public function uninstall(): void {
		$this->db->query('DROP TABLE IF EXISTS ' . self::LOG);
		$this->db->query('DROP TABLE IF EXISTS ' . self::OP);
	}

	private function id(mixed $value): string {
		if (!is_string($value) || !preg_match('/^[a-f0-9]{32}$/D', $value)) {
			throw new \DomainException('op_invalid');
		}
		return $value;
	}

	private function engine(): void {
		$tables = [DB_PREFIX . 'product', self::OP, self::LOG, DB_PREFIX . 'ocn_exchange_import', DB_PREFIX . 'ocn_exchange_result'];
		$names = $this->db->escape(implode(',', $tables));
		$count = $this->db->query("SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
			AND FIND_IN_SET(TABLE_NAME,'$names') AND ENGINE='InnoDB'")->row['n'];
		if ((int)$count !== count($tables)) {
			throw new \DomainException('op_engine');
		}
	}

	private function owned(string $id, bool $lock): array {
		$owner = (int)$this->user->getId();
		$row = $this->db->query('SELECT * FROM ' . self::OP . " WHERE operation='$id' AND user_id=$owner AND expires>UTC_TIMESTAMP()"
			. ($lock ? ' FOR UPDATE' : ''))->row;
		if (!$row) {
			throw new \DomainException('op_invalid');
		}
		return $row;
	}

	private function cleanup(): void {
		$op = self::OP;
		$log = self::LOG;
		$this->db->query("DELETE FROM $log WHERE operation IN (SELECT operation FROM $op WHERE expires<=UTC_TIMESTAMP()) LIMIT 10000");
		$this->db->query("DELETE FROM $op WHERE expires<=UTC_TIMESTAMP() AND NOT EXISTS
			(SELECT 1 FROM $log j WHERE j.operation=$op.operation) LIMIT 20");
	}

	public function execute(string $action, array $data, array $rights, int $days): array {
		if (!$rights['apply'] && !$rights['rollback']) {
			throw new \DomainException('error_permission');
		}
		$this->engine();
		if ($action === 'preview') {
			$this->cleanup();
		}
		$this->load->model('extension/ocn_exchange/module/change');
		$this->db->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
		$this->db->query('START TRANSACTION');
		$changed = [];
		try {
			if ($action === 'preview') {
				$kind = isset($data['rollback']) ? 'rollback' : 'apply';
				if (!$rights[$kind]) {
					throw new \DomainException('error_permission');
				}
				$response = $this->preview($kind, $data, $days);
			} else {
				$id = $this->id($data['operation'] ?? '');
				$row = $this->owned($id, true);
				if (!$rights[$row['kind']]) {
					throw new \DomainException('error_permission');
				}
				if ($action === 'confirm') {
					$this->confirm($row, $data, $days);
				} elseif ($row['state'] === 'preview') {
					throw new \DomainException('op_confirm');
				} elseif (!in_array($row['state'], self::FINISHED, true)) {
					if ($action === 'step' && $row['state'] === 'running') {
						// A retry carrying the same checkpoint must not advance to the next page.
						if ((string)($data['processed'] ?? '') === (string)$row['processed']) {
							$changed = $this->writePage($row);
						}
					} elseif (in_array($action, ['pause','resume','cancel'], true)) {
						$state = ['pause'=>'paused', 'resume'=>'running', 'cancel'=>'cancelled'][$action];
						$this->transition($row, $state);
					}
				}
				$response = $this->describe($this->owned($id, false));
			}
			$this->db->query('COMMIT');
		} catch (\Throwable $e) {
			$this->db->query('ROLLBACK');
			throw $e;
		}
		if ($changed) {
			try {
				$this->cache->delete('product');
				$this->event->trigger('extension/ocn_exchange/products/after', [$response['operation'], $response['type'], $changed]);
			} catch (\Throwable $error) {
				$this->log->write('OCN Exchange: post-commit callback failed ' . get_class($error));
			}
		}
		return $response;
	}

	private function source(string $id, bool $rollback): array {
		if ($rollback) {
			$parent = $this->owned($id, true);
			if (!$this->canUndo($parent)) {
				throw new \DomainException('op_invalid');
			}
			return [$parent['fingerprint'], $parent['format']];
		}
		$owner = (int)$this->user->getId();
		$job = $this->db->query('SELECT * FROM ' . DB_PREFIX . "ocn_exchange_import
			WHERE job='$id' AND user_id=$owner AND phase='ready' AND report_until>UTC_TIMESTAMP()
			AND file_until>UTC_TIMESTAMP() FOR UPDATE")->row;
		if (!$job) {
			throw new \DomainException('op_invalid');
		}
		$format = json_decode($job['config'], true, flags: JSON_THROW_ON_ERROR)['format'];
		return [hash('sha256', $owner . $id . $job['file_hash'] . $job['revision'] . $job['config']), $format, $job['revision']];
	}

	private function candidates(string $id, bool $rollback): \Generator {
		$last = 0;
		$sql = $rollback
			? 'SELECT line,product_id,payload AS comparison FROM ' . self::LOG . " WHERE operation='$id' AND status='applied' AND reverted=0"
			: 'SELECT line,product_id,comparison,warning FROM ' . DB_PREFIX . "ocn_exchange_result WHERE job='$id' AND status='changed'";
		while ($batch = $this->db->query($sql . " AND line>$last ORDER BY line LIMIT 500")->rows) {
			$rows = [];
			foreach ($batch as $item) {
				$last = (int)$item['line'];
				$rows[$last] = json_decode($item['comparison'], true, flags: JSON_THROW_ON_ERROR)
					+ ['product_id' => (int)$item['product_id'], 'warning' => $item['warning'] ?? ''];
			}
			yield $rows;
		}
	}

	private function preview(string $kind, array $data, int $days): array {
		$op = self::OP;
		$log = self::LOG;
		$rollback = $kind === 'rollback';
		$source = $this->id($data[$rollback ? 'rollback' : 'job'] ?? '');
		$owner = (int)$this->user->getId();
		$origin = $this->source($source, $rollback);
		[$fingerprint, $format] = $origin;
		if (!$rollback && ($data['revision'] ?? '') !== $origin[2]) {
			throw new \DomainException('op_invalid');
		}
		// A recalculation revokes all old confirmation tokens for this source.
		foreach ($this->db->query("SELECT operation FROM $op WHERE kind='$kind' AND source_id='$source' AND state='preview' FOR UPDATE")->rows as $old) {
			$this->db->query("DELETE FROM $log WHERE operation='{$old['operation']}'");
			$this->db->query("DELETE FROM $op WHERE operation='{$old['operation']}'");
		}
		$id = bin2hex(random_bytes(16));
		$excluded = $external = $total = 0;
		if (!$rollback) {
			$excluded = (int)$this->db->query('SELECT COUNT(*) AS n FROM ' . DB_PREFIX .
				"ocn_exchange_result WHERE job='$source' AND status NOT IN ('unchanged','changed')")->row['n'];
		}
		$sample = $storeIds = [];
		foreach ($this->candidates($source, $rollback) as $rows) {
			$checks = $this->model_extension_ocn_exchange_module_change->apply($rows, $rollback, true);
			$values = [];
			foreach ($checks as $line => $check) {
				$row = $rows[$line];
				$row['stores'] = $check['stores'];
				$this->refreshUnchanged($row, $check['current']);
				if ($check['status'] === 'ready') {
					$total++;
					foreach ($check['stores'] as $store) {
						$storeIds[$store] = $store;
					}
					if (!$rollback && $row['warning'] !== '') {
						$external++;
					}
				} else {
					$excluded++;
				}
				if (count($sample) < 20) {
					$sample[] = ['number' => $line, 'product_id' => $row['product_id'],
						'before' => $row[$rollback ? 'after' : 'before'], 'after' => $row[$rollback ? 'before' : 'after'],
						'reason' => $check['reason'] ? $this->language->get($check['reason']) : ''];
				}
				$payload = $this->db->escape(json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
				$status = $check['status'] === 'ready' ? 'pending' : 'excluded';
				$values[] = "('$id',$line,{$row['product_id']},'$status','{$check['reason']}','$payload')";
			}
			$this->db->query("INSERT INTO $log (operation,line,product_id,status,reason,payload) VALUES " . implode(',', $values));
		}
		$stores = [];
		if (isset($storeIds[0])) {
			$stores[] = $this->config->get('config_name') . ' (#0)';
		}
		if ($storeIds) {
			$list = implode(',', $storeIds);
			foreach ($this->db->query('SELECT name,store_id FROM ' . DB_PREFIX . "store WHERE store_id IN ($list)")->rows as $store) {
				$stores[] = html_entity_decode($store['name'], ENT_QUOTES, 'UTF-8') . ' (#' . $store['store_id'] . ')';
			}
		}
		$token = $total && (!$excluded || ($data['skip'] ?? '') === '1') ? bin2hex(random_bytes(32)) : '';
		$proof = $token === '' ? '' : hash('sha256', $token . $fingerprint . $id);
		$this->db->query("INSERT INTO $op SET operation='$id',user_id=$owner,source_id='$source',kind='$kind',
			state='preview',fingerprint='$fingerprint',proof='$proof',format='$format',created=UTC_TIMESTAMP(),
			expires=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 30 MINUTE),total=$total,excluded=$excluded");
		$expires = $this->db->query("SELECT DATE_ADD(UTC_TIMESTAMP(),INTERVAL $days DAY) AS until_date")->row['until_date'];
		return ['operation'=>$id, 'type'=>$kind, 'state'=>'preview', 'rows'=>$sample] + compact('total','excluded','external','stores','token','expires');
	}

	private function refreshUnchanged(array &$row, array $current): void {
		foreach (['price','quantity'] as $field) {
			if ($current && $row['before'][$field] === $row['after'][$field]) {
				$row['before'][$field] = $row['after'][$field] = $current[$field];
			}
		}
	}

	private function confirm(array $row, array $data, int $days): void {
		$id = $row['operation'];
		$token = $data['token'] ?? '';
		if (($data['confirm'] ?? '') !== '1' || !is_string($token) || !$row['proof']
			|| !hash_equals($row['proof'], hash('sha256', $token . $row['fingerprint'] . $id))) {
			throw new \DomainException('op_confirm');
		}
		if ($row['state'] !== 'preview') {
			return;
		}
		$source = $row['source_id'];
		$rollback = $row['kind'] === 'rollback';
		[$fingerprint] = $this->source($source, $rollback);
		if (!hash_equals($row['fingerprint'], $fingerprint)) {
			throw new \DomainException('op_invalid');
		}
		if ($rollback) {
			// The parent journal must survive a paused rollback even at its retention boundary.
			$this->db->query('UPDATE ' . self::OP . " SET undo_id='$id',
				expires=GREATEST(expires,DATE_ADD(UTC_TIMESTAMP(),INTERVAL $days DAY) + INTERVAL 1 MINUTE) WHERE operation='$source'");
		} else {
			$this->db->query('UPDATE ' . DB_PREFIX . "ocn_exchange_import SET phase='submitted' WHERE job='$source'");
		}
		$this->db->query('UPDATE ' . self::OP . " SET state='running',created=UTC_TIMESTAMP(),
			expires=DATE_ADD(UTC_TIMESTAMP(),INTERVAL $days DAY) WHERE operation='$id'");
	}

	private function writePage(array $operation): array {
		$op = self::OP;
		$log = self::LOG;
		$id = $operation['operation'];
		$rollback = $operation['kind'] === 'rollback';
		$rows = [];
		$page = $this->db->query("SELECT line,payload FROM $log WHERE operation='$id' AND status='pending'
			ORDER BY line LIMIT " . self::BATCH . ' FOR UPDATE')->rows;
		foreach ($page as $record) {
			$rows[(int)$record['line']] = json_decode($record['payload'], true, flags: JSON_THROW_ON_ERROR);
		}
		if (!$rows) {
			throw new \DomainException('op_invalid');
		}
		$checks = $this->model_extension_ocn_exchange_module_change->apply($rows, $rollback, false);
		$affected = $updates = $completed = [];
		foreach ($checks as $line => $check) {
			$row = $rows[$line];
			$this->refreshUnchanged($row, $check['current']);
			$row['current'] = $check['current'];
			if ($check['status'] === 'applied') {
				$completed[] = $line;
				$affected[] = (int)$row['product_id'];
			}
			$payload = $this->db->escape(json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
			$updates[] = "('$id',$line,{$row['product_id']},'{$check['status']}','{$check['reason']}','$payload',UTC_TIMESTAMP())";
		}
		$this->db->query("INSERT INTO $log (operation,line,product_id,status,reason,payload,written) VALUES " . implode(',', $updates) .
			' ON DUPLICATE KEY UPDATE status=VALUES(status),reason=VALUES(reason),payload=VALUES(payload),written=VALUES(written)');
		$count = count($completed);
		if ($rollback && $count) {
			$source = $operation['source_id'];
			$this->db->query("UPDATE $log SET reverted=1 WHERE operation='$source' AND status='applied' AND reverted=0 AND line IN (" . implode(',', $completed) . ')');
			if ($this->db->countAffected() !== $count) {
				throw new \DomainException('op_invalid');
			}
			$this->db->query("UPDATE $op SET reversed=reversed+$count WHERE operation='$source' AND undo_id='$id'");
			if (!$this->db->countAffected()) {
				throw new \DomainException('op_invalid');
			}
		}
		$processed = (int)$operation['processed'] + count($rows);
		$this->db->query("UPDATE $op SET processed=$processed,applied=applied+$count WHERE operation='$id'");
		if ($processed === (int)$operation['total']) {
			$this->transition($operation, 'done');
		}
		return $affected;
	}

	private function transition(array $row, string $state): void {
		$finished = in_array($state, self::FINISHED, true);
		$op = self::OP;
		$id = $row['operation'];
		$this->db->query("UPDATE $op SET state='$state'" . ($finished ? ',finished=UTC_TIMESTAMP()' : '') . " WHERE operation='$id'");
		if ($finished && $row['kind'] === 'rollback') {
			$this->db->query("UPDATE $op SET undo_id='' WHERE operation='{$row['source_id']}' AND undo_id='$id'");
		}
	}

	private function canUndo(array $row): bool {
		return $row['kind'] === 'apply' && in_array($row['state'], self::FINISHED, true)
			&& $row['undo_id'] === '' && (int)$row['applied'] > (int)$row['reversed'];
	}

	private function describe(array $row): array {
		$end = $row['finished'] ? strtotime($row['finished'] . ' UTC') : time();
		return [
			'operation' => $row['operation'], 'type' => $row['kind'], 'state' => $row['state'],
			'total' => (int)$row['total'], 'processed' => (int)$row['processed'], 'applied' => (int)$row['applied'],
			'conflicts' => (int)$row['processed'] - (int)$row['applied'], 'excluded' => (int)$row['excluded'],
			'operator' => (int)$row['user_id'], 'created' => $row['created'], 'expires' => $row['expires'],
			'seconds' => max(0, $end - strtotime($row['created'] . ' UTC')), 'format' => strtoupper($row['format']),
			'can_rollback' => $this->canUndo($row)
		];
	}

	public function history(int $page): array {
		$op = self::OP;
		$where = 'user_id=' . (int)$this->user->getId() . " AND state<>'preview' AND expires>UTC_TIMESTAMP()";
		$count = $this->db->query("SELECT COUNT(*) AS n FROM $op WHERE $where")->row['n'];
		$pages = max(1, (int)ceil($count / 20));
		$page = max(1, min($pages, $page));
		$offset = ($page - 1) * 20;
		$rows = array_map([$this, 'describe'], $this->db->query("SELECT * FROM $op WHERE $where
			ORDER BY created DESC,operation DESC LIMIT $offset,20")->rows);
		return compact('rows', 'page', 'pages');
	}

	private function reportRows(array $operation): \Generator {
		$id = $operation['operation'];
		$rollback = $operation['kind'] === 'rollback';
		$last = 0;
		$log = self::LOG;
		while ($batch = $this->db->query("SELECT * FROM $log WHERE operation='$id' AND line>$last AND status IN ('applied','conflict')
			ORDER BY line LIMIT 250")->rows) {
			foreach ($batch as $record) {
				$last = (int)$record['line'];
				$row = json_decode($record['payload'], true, flags: JSON_THROW_ON_ERROR);
				$from = $row['current'];
				$to = $record['status'] === 'applied' ? $row[$rollback ? 'before' : 'after'] : $from;
				yield [(string)$last, (string)$record['product_id'], $from['price'] ?? '', $to['price'] ?? '',
					$from['quantity'] ?? '', $to['quantity'] ?? '', $this->language->get('op_' . $record['status']),
					$record['reason'] ? $this->language->get($record['reason']) : '', $record['written']];
			}
		}
	}

	public function report(string $id): void {
		$row = $this->owned($this->id($id), false);
		if ($row['state'] === 'preview') {
			throw new \DomainException('op_invalid');
		}
		require_once DIR_EXTENSION . 'ocn_exchange/system/library/exchange/bootstrap.php';
		$header = [$this->language->get('text_import_row'), $this->language->get('column_product_id')];
		foreach (['price','quantity'] as $field) {
			foreach (['before','after'] as $phase) {
				$header[] = $this->language->get('column_' . $field) . ' / ' . $this->language->get('op_' . $phase);
			}
		}
		array_push($header, $this->language->get('column_result'), $this->language->get('text_import_reason'), 'UTC');
		header('Content-Type: text/csv; charset=utf-8');
		header('Content-Disposition: attachment; filename="' . $row['kind'] . '-' . substr($id, 0, 8) . '.csv"');
		header('Cache-Control: private, no-store');
		header('X-Content-Type-Options: nosniff');
		(new Csv())->write('php://output', array_fill(0, count($header), 'text'), $this->reportRows($row), $header);
	}
}
