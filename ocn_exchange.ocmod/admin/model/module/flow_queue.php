<?php
namespace Opencart\Admin\Model\Extension\OcnExchange\Module;

use DomainException;
use OcnExchange\Source;

trait FlowQueue {
	private static function analytics(array $runs): array {
		$stats = ['total'=>count($runs), 'ok'=>0, 'errors'=>0];
		foreach ($runs as $run) $stats[$run['status'] === 'ok' ? 'ok' : 'errors']++;
		foreach (['rows','issues','applied','missing','duration_ms'] as $key) {
			$stats[$key] = array_sum(array_column($runs, $key));
		}
		return $stats;
	}

	private static function clearDownloads(): void {
		foreach (glob(self::DIR . '*.part') as $path) {
			if (preg_match('/^[a-f0-9]{32}\.part$/D', basename($path)) && !@unlink($path)) {
				throw new DomainException('flow_store');
			}
		}
	}

	/** Schedule holds the CLI lock. Release the document lock between checkpoints for live controls. */
	public function worker(string $only, callable $asOwner, bool $queued = false): int {
		if (PHP_SAPI !== 'cli') throw new DomainException('error_permission');
		if (!$only && !is_dir(self::DIR)) return 0;
		self::clearDownloads();
		$failed = false;
		foreach ($only ? [$only] : self::ids() as $id) {
			$row = self::locked(function () use ($id, $only, $queued, &$failed) {
				if (!$only && !is_file(self::DIR . $id . '.json')) return null;
				$row = self::read($id);
				$task = &$row['schedule'];
				if (!$task && $only) throw new DomainException('task_invalid');
				if (!$task) return null;
				if (!empty($task['running'])) {
					// The last worker died, possibly after COMMIT. Never replay its automatic operation.
					$task['running'] = false;
					$task['enabled'] = false;
					$task['state'] = 'paused';
					self::append($row, 'schedule', [], 'task_interrupted');
					self::write($row);
					$failed = true;
					return null;
				}
				if (!$task['enabled'] || (!$only && $task['next'] > time())
					|| ($queued && ($task['state'] ?? '') !== 'queued')) return null;
				$task['running'] = true;
				$task['state'] = 'running';
				$task['progress'] = 1;
				self::write($row);
				return $row;
			}, true);
			if ($row && !$this->executeFlow($row, $asOwner)) $failed = true;
		}
		return $failed ? 1 : 0;
	}

	private static function progress(string $id, int $value): void {
		self::locked(static function () use ($id, $value) {
			$row = self::read($id);
			if (!$row['schedule']['enabled']) throw new DomainException('task_stopped');
			if ($value <= $row['schedule']['progress']) return;
			$row['schedule']['progress'] = $value;
			self::write($row);
		}, true);
	}

	/** Compare IDs, not just counts. A replacement item cannot hide a missing product. */
	private function coverage(array $row, array $output, array &$result): array {
		$task = $row['schedule'];
		$job = $result['job'];
		if (!preg_match('/^[a-f0-9]{32}$/D', $job)) throw new DomainException('task_failed');
		$expected = $task['baseline'] ?? [];
		$profile = (int)($output['profile_id'] ?? 0);
		if ($profile) {
			$rules = Supplier::compile($this->profileSettings($profile, $row['owner']));
			$expected = array_values(array_unique($rules['codes']));
		}
		$ids = [];
		if ($output['mode'] !== 'categories') {
			$ids = array_map('intval', array_column($this->db->query('SELECT DISTINCT product_id FROM ' . DB_PREFIX .
				"ocn_exchange_result WHERE job='$job' AND product_id>0 AND status NOT IN ('error','conflict')")->rows, 'product_id'));
		}
		$result['missing'] = count(array_diff($expected, $ids));
		if ($result['issues']) throw new DomainException('task_issues');
		if ($result['missing'] || $result['rows'] < ($task['min_rows'] ?? 1)) throw new DomainException('task_incomplete');
		return $profile ? [] : $ids;
	}

	private function executeFlow(array $row, callable $asOwner): bool {
		$start = hrtime(true);
		$id = $row['id'];
		$task = $row['schedule'];
		$graph = $row['versions'][0]['graph'];
		$files = $result = $output = $baseline = [];
		$reason = '';
		try {
			$asOwner($row['owner']);
			if ($this->owner(true) !== $row['owner']) throw new DomainException('error_permission');
			if ($this->config->get('config_maintenance')) throw new DomainException('task_maintenance');
			[$sources, $output] = $this->bindings($graph, $task);
			if (!empty($task['auto_apply'])) $this->guard($task + ['owner'=>$row['owner']]);
			foreach ($sources as $node=>$source) {
				self::progress($id, 2 + intdiv(count($files) * 28, count($sources)));
				$tmp = self::DIR . bin2hex(random_bytes(16)) . '.part';
				$files[$node] = ['tmp_name'=>$tmp, 'name'=>basename($source['url'])];
				Source::fetch($source['url'], $source['secret'], $source['pin'], $tmp);
			}
			self::progress($id, 30);
			require_once __DIR__ . '/flow_runner.php';
			$settings = ['file_days'=>(int)$this->config->get('module_exchange_file_days'),
				'report_days'=>(int)$this->config->get('module_exchange_report_days')];
			$result = (new FlowRunner($this->registry))->run($graph, $files, $settings, 10, true, false,
				static fn(int $percent)=>self::progress($id, 30 + intdiv(min(100, $percent) * 60, 100)));
			self::progress($id, 95);
			$baseline = $this->coverage($row, $output, $result);
		} catch (\Throwable $e) {
			$reason = Schedule::reason($e);
		} finally {
			foreach ($files as $file) {
				if (is_file($file['tmp_name'])) @unlink($file['tmp_name']);
			}
		}

		// A pause and an automatic commit serialize here. Resume starts from a fresh download.
		$entry = self::locked(function () use ($id, $start, $reason, $result, $baseline) {
			$row = self::read($id);
			$task = &$row['schedule'];
			$auto = !empty($task['auto_apply']);
			if (!$task['enabled']) {
				$task['running'] = false;
				self::write($row);
				return null;
			}
			if (!$reason && $auto) {
				try {
					$operation = $task + ['protect_stock'=>true, 'owner'=>$row['owner'], 'job'=>$result['job'], 'revision'=>$result['revision']];
					$result['outcome'] = $this->apply($operation, (int)$this->config->get('module_exchange_report_days'));
					$result['applied'] = $operation['applied'] ?? 0;
					$result['operation'] = $operation['operation'] ?? '';
				} catch (\Throwable $e) {
					$reason = Schedule::reason($e);
				}
			}
			if (!$reason) $task['baseline'] = $baseline;
			if ($reason && ($auto || $reason === 'error_permission')) $task['enabled'] = false;
			$task['state'] = $task['enabled'] ? 'waiting' : 'paused';
			$task['running'] = false;
			$task['progress'] = 100;
			$task['next'] = time() + $task['interval'] * 60;
			$result['duration_ms'] = (int)((hrtime(true) - $start) / 1000000);
			self::append($row, 'schedule', $result, $reason);
			self::write($row);
			return $row['runs'][0];
		}, true);
		if (!$entry) return true;
		if (!empty($task['notify'])) $this->notifyFlow($row, $output, $entry);
		echo $id . ' ' . $entry['reason'] . ' ' . $entry['rows'] . PHP_EOL;
		return $entry['status'] === 'ok';
	}
}
