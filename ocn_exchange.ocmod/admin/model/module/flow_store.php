<?php
namespace Opencart\Admin\Model\Extension\OcnExchange\Module;

use DomainException;
use Ocn\Exchange\Flow;

require_once __DIR__ . '/flow_schedule.php';
require_once DIR_EXTENSION . 'ocn_exchange/system/library/exchange/flow.php';

/** One atomic document per flow, including its schedule and bounded audit history. */
final class FlowStore extends \Opencart\System\Engine\Model {
	use FlowSchedule;
	private const PERMISSIONS = SchedulePolicy::PERMISSIONS;

	private const DIR = DIR_STORAGE . 'ocn_exchange/flows/';
	private const VERSIONS = 20;
	private const RUNS = 100;
	private const GRAPH_BYTES = 262144;

	private static function locked(callable $operation, bool $wait = false): mixed {
		if (!is_dir(self::DIR) && !@mkdir(self::DIR, 0700, true) && !is_dir(self::DIR)) {
			throw new DomainException('flow_store');
		}
		$lock = @fopen(self::DIR . 'worker.lock', 'c');
		if (!$lock) throw new DomainException('flow_store');
		try {
			if (!flock($lock, LOCK_EX | ($wait ? 0 : LOCK_NB))) throw new DomainException('task_busy');
			foreach (glob(self::DIR . '*.*') as $path) {
				if (preg_match('/^[a-f0-9]{32}\.tmp$/D', basename($path)) && !@unlink($path)) {
					throw new DomainException('flow_store');
				}
			}
			return $operation();
		} catch (\JsonException $e) {
			throw new DomainException('flow_store');
		} finally {
			fclose($lock);
		}
	}

	private static function ids(): array {
		$ids = [];
		foreach (glob(self::DIR . '*.json') as $path) {
			$id = basename($path, '.json');
			if (preg_match('/^[a-f0-9]{32}$/D', $id)) $ids[] = $id;
		}
		return $ids;
	}

	public static function purge(): void {
		if (!is_dir(self::DIR)) return;
		self::locked(static function () {
			foreach (self::ids() as $id) {
				if (!empty(self::read($id)['schedule']['running'])) throw new DomainException('task_busy');
			}
			self::clearDownloads();
			foreach (self::ids() as $id) {
				if (!@unlink(self::DIR . $id . '.json')) throw new DomainException('flow_store');
			}
			foreach (glob(self::DIR . 'work/*.tmp') as $path) {
				if (preg_match('/^[a-f0-9]{32}\.tmp$/D', basename($path)) && !@unlink($path)) {
					throw new DomainException('flow_store');
				}
			}
		});
	}

	private static function read(mixed $id): array {
		if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) throw new DomainException('flow_store');
		$json = @file_get_contents(self::DIR . $id . '.json');
		if (!$json) throw new DomainException('flow_store');
		$row = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
		if (($row['id'] ?? '') !== $id || empty($row['versions'][0]['graph'])) throw new DomainException('flow_store');
		return $row;
	}

	private static function write(array $row): void {
		$tmp = self::DIR . bin2hex(random_bytes(16)) . '.tmp';
		$json = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE, 64);
		try {
			if (@file_put_contents($tmp, $json) !== strlen($json)) throw new DomainException('flow_store');
			// On Windows, a short-lived reader can deny replacement. Keep the old file until rename succeeds.
			for ($attempt = 0; ; $attempt++) {
				if (@rename($tmp, self::DIR . $row['id'] . '.json')) break;
				if (PHP_OS_FAMILY !== 'Windows' || $attempt >= 6) throw new DomainException('flow_store');
				usleep(5000 << $attempt);
			}
		} finally {
			if (is_file($tmp)) @unlink($tmp);
		}
	}

	private function owner(bool $scheduled = false): int {
		$owner = (int)$this->user->getId();
		if (!$owner || !$this->config->get('module_exchange_status') || !$this->user->hasPermission('access', 'catalog/product')
			|| !$this->user->hasPermission('access', 'extension/ocn_exchange/module/exchange')
			|| !$this->user->hasPermission('access', 'extension/ocn_exchange/profile')) {
			throw new DomainException('error_permission');
		}
		foreach ($scheduled ? ['import','schedule'] : ['import'] as $permission) {
			$route = 'extension/ocn_exchange/' . $permission;
			if (!$this->user->hasPermission('access', $route) || !$this->user->hasPermission('modify', $route)) {
				throw new DomainException('error_permission');
			}
		}
		return $owner;
	}

	private function mine(mixed $id, int $owner, mixed $revision): array {
		$row = self::read($id);
		if ($row['owner'] !== $owner) throw new DomainException('error_permission');
		if ($revision !== null && (!is_scalar($revision) || (string)$revision !== (string)$row['revision'])) {
			throw new DomainException('flow_stale');
		}
		return $row;
	}

	private function summary(array $row): array {
		$schedule = null;
		if ($row['schedule'] && $this->user->hasPermission('access', 'extension/ocn_exchange/schedule')) {
			$schedule = $this->publicSchedule($row);
		}
		return ['id'=>$row['id'], 'revision'=>$row['revision'], 'name'=>$row['versions'][0]['name'],
			'updated'=>$row['updated'], 'schedule'=>$schedule];
	}

	private function listing(int $owner): array {
		$flows = [];
		foreach (self::ids() as $id) {
			$row = self::read($id);
			if ($row['owner'] === $owner) $flows[] = $this->summary($row);
		}
		usort($flows, static fn($a, $b)=>$b['updated'] <=> $a['updated']);
		return compact('flows');
	}

	// Only graph data belongs in version snapshots. Never persist renderer HTML or credentials.
	private function validateDocument(array $graph): void {
		if (array_diff(array_keys($graph), ['nodes','edges'])) throw new DomainException('flow_graph');
		foreach ($graph['edges'] as $edge) {
			if (array_diff(array_keys($edge), ['from','to','port'])) throw new DomainException('flow_graph');
		}
		foreach ($graph['nodes'] as $node) {
			if (array_diff(array_keys($node), ['id','type','config','x','y','group'])) throw new DomainException('flow_graph');
			if (isset($node['group']) && (!is_string($node['group']) || !preg_match('/^[^\x00-\x1f\x7f]{0,80}$/uD', $node['group']))) {
				throw new DomainException('flow_graph');
			}
			foreach (['x','y'] as $key) {
				$v = $node[$key] ?? 0;
				if ((!is_int($v) && !is_float($v)) || abs($v) > 100000) throw new DomainException('flow_graph');
			}
			$keys = match ($node['type']) {
				'source' => ['format','sheet','header','delimiter','encoding','store_id','language_id','since'],
				'output' => ['mode','key','store_id','language_id','fields','format','decimal','profile_id','download_images'],
				'currency' => ['field','from','to','value'],
				'dictionary' => ['field','entries','missing'],
				'text' => ['field','op'],
				'plugin' => ['field','block'],
				'merge' => ['key','field','mode'],
				'map' => ['fields'],
				'concat' => ['field','left','right','separator'],
				'replace' => ['field','find','value'],
				default => ['field','op','value']
			};
			foreach (($node['config'] ?? []) as $key => $value) {
				if (!in_array($key, $keys, true)) throw new DomainException('flow_graph');
				if ($key === 'fields') {
					if (!is_array($value) || ($node['type'] === 'output' && !array_is_list($value))) throw new DomainException('flow_field');
					foreach ($value as $field) if (!is_string($field)) throw new DomainException('flow_field');
				} elseif (!is_scalar($value)) throw new DomainException('flow_graph');
			}
		}
	}

	public function manage(string $action, array $data): array {
		$owner = $this->owner(in_array($action, ['schedule','unschedule','pause','resume','enqueue'], true));
		return self::locked(function () use ($owner, $action, $data) {
			if ($action === 'list') return $this->listing($owner);
			if ($action === 'validate') {
				$graph = $data['graph'] ?? null;
				if (!is_array($graph) || strlen(json_encode($graph, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE, 48)) > self::GRAPH_BYTES) {
					throw new DomainException('flow_graph');
				}
				new Flow($graph);
				$this->validateDocument($graph);
				return ['valid'=>true];
			}
			$id = $data['id'] ?? '';
			$read = in_array($action, ['load','history','runs'], true);
			if ($action === 'save' && $id === '') {
				if (!empty($data['revision'])) throw new DomainException('flow_stale');
				$row = ['id'=>bin2hex(random_bytes(16)), 'owner'=>$owner, 'revision'=>0, 'schedule'=>null, 'versions'=>[], 'runs'=>[]];
			} else {
				$row = $this->mine($id, $owner, $read ? null : ($data['revision'] ?? ''));
			}
			if ($action === 'history') {
				return ['history'=>array_map(static fn($v)=>array_diff_key($v, ['graph'=>true]), $row['versions'])];
			}
			if ($action === 'runs') return ['runs'=>$row['runs'], 'analytics'=>self::analytics($row['runs'])];
			if ($action === 'load') {
				$version = $data['version'] ?? '';
				foreach ($row['versions'] as $item) {
					if ($version === '' || (is_scalar($version) && (string)$version === (string)$item['version'])) {
						return ['flow'=>$item + $this->summary($row)];
					}
				}
				throw new DomainException('flow_stale');
			}
			if (!empty($row['schedule']['running']) && $action !== 'pause') throw new DomainException('task_busy');
			// Replacing or deleting a scheduled graph also removes its remote binding.
			if ($row['schedule']) {
				$this->owner(true);
				if ($action === 'save' && ($data['ocn_risk_ack'] ?? '') !== '1') throw new DomainException('error_risk_ack');
			}
			$row['revision']++;
			$row['updated'] = gmdate('Y-m-d H:i:s');
			switch ($action) {
				case 'save':
					$name = is_string($data['name'] ?? null) ? trim($data['name']) : '';
					$graph = $data['graph'] ?? null;
					if (!preg_match('/^[^\x00-\x1f\x7f]{1,80}$/uD', $name) || !is_array($graph)
						|| strlen(json_encode($graph, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE, 48)) > self::GRAPH_BYTES) {
						throw new DomainException('flow_store');
					}
					new Flow($graph);
					$this->validateDocument($graph);
					array_unshift($row['versions'], compact('name','graph') + ['updated'=>$row['updated'], 'version'=>$row['revision']]);
					$row['versions'] = array_slice($row['versions'], 0, self::VERSIONS);
					$row['schedule'] = null;
					break;
				case 'delete':
					if (($data['ocn_risk_ack'] ?? '') !== '1') throw new DomainException('error_risk_ack');
					if (!@unlink(self::DIR . $id . '.json')) throw new DomainException('flow_store');
					return $this->listing($owner);
				case 'schedule':
					$row['schedule'] = $this->schedule($row['versions'][0]['graph'], $data);
					break;
				case 'pause':
				case 'resume':
				case 'enqueue':
					$this->control($row, $action, $data);
					break;
				case 'unschedule':
					$row['schedule'] = null;
					break;
				default:
					throw new DomainException('flow_store');
			}
			self::write($row);
			return ['flow'=>$this->summary($row) + $row['versions'][0]];
		});
	}

	public function record(string $id, int $revision, array $result): void {
		$owner = $this->owner();
		self::locked(function () use ($id, $owner, $revision, $result) {
			$row = $this->mine($id, $owner, $revision);
			self::append($row, 'manual', $result);
			self::write($row);
		});
	}

	private static function append(array &$row, string $source, array $result, string $error = ''): void {
		$rows = (int)($result['rows'] ?? 0);
		$issues = (int)($result['issues'] ?? 0);
		$reason = $error ?: ($result['outcome'] ?? ($issues ? 'task_issues' : 'task_done'));
		$status = in_array($reason, ['task_done','auto_done','auto_unchanged'], true) ? 'ok' : 'error';
		$entry = compact('source','status','reason','rows','issues') + ['date'=>gmdate('Y-m-d H:i:s'), 'version'=>$row['versions'][0]['version']];
		foreach (['applied','missing','duration_ms'] as $key) $entry[$key] = (int)($result[$key] ?? 0);
		$entry['notification'] = 'off';
		foreach (['job','revision','operation'] as $key) {
			$value = $result[$key] ?? '';
			$entry[$key] = is_string($value) && preg_match('/^[a-f0-9]{32}$/D', $value) ? $value : '';
		}
		array_unshift($row['runs'], $entry);
		$row['runs'] = array_slice($row['runs'], 0, self::RUNS);
	}
}
