<?php
namespace Opencart\Admin\Model\Extension\OcnExchange\Module;

use DomainException;
use OcnExchange\Source;

require_once DIR_EXTENSION . 'ocn_exchange/system/library/source.php';

trait FlowSchedule {
	private function sourceId(array $graph, string $url): string {
		$sources = $outputs = [];
		foreach ($graph['nodes'] as $node) {
			if ($node['type'] === 'source') $sources[] = $node;
			if ($node['type'] === 'output') $outputs[] = $node;
		}
		$mode = $outputs[0]['config']['mode'] ?? '';
		$extension = strtolower(pathinfo($url, PATHINFO_EXTENSION));
		if (count($sources) !== 1 || count($outputs) !== 1 || !in_array($mode, ['prices','products','categories'], true)
			|| $extension !== ($sources[0]['config']['format'] ?? $extension)) {
			throw new DomainException('flow_schedule');
		}
		if ($mode === 'categories' && !$this->user->hasPermission('access', 'catalog/category')) {
			throw new DomainException('error_permission');
		}
		return $sources[0]['id'];
	}

	private function schedule(array $graph, array $data): array {
		foreach (['url','secret','pin'] as $key) {
			if (!is_string($data[$key] ?? '')) throw new DomainException('flow_schedule');
		}
		$url = trim($data['url'] ?? '');
		$secret = trim($data['secret'] ?? '');
		$pin = trim($data['pin'] ?? '');
		$interval = filter_var($data['interval'] ?? '', FILTER_VALIDATE_INT);
		if (!in_array($interval, [15,60,360,1440], true) || !empty($data['auto_apply'])) {
			throw new DomainException('flow_schedule');
		}
		try {
			Source::validate($url, $secret, $pin);
		} catch (\RuntimeException $e) {
			throw new DomainException($e->getMessage());
		}
		$this->sourceId($graph, $url);
		return compact('url','secret','pin','interval') + ['enabled'=>true, 'next'=>time() + $interval * 60];
	}

	/** Schedule holds the shared CLI worker lock. Keep the selected version immutable while running. */
	public function worker(string $only, callable $asOwner): int {
		if (PHP_SAPI !== 'cli') throw new DomainException('error_permission');
		if (!$only && !is_dir(self::DIR)) return 0;
		$failed = false;
		foreach ($only ? [$only] : self::ids() as $id) {
			$ok = self::locked(function () use ($id, $only, $asOwner) {
				if (!$only && !is_file(self::DIR . $id . '.json')) return true;
				$row = self::read($id);
				$task = $row['schedule'];
				if (!$task && $only) throw new DomainException('task_invalid');
				if (!$task || !$task['enabled'] || (!$only && $task['next'] > time())) return true;
				$asOwner($row['owner']);
				return $this->executeFlow($row);
			});
			if (!$ok) $failed = true;
		}
		return $failed ? 1 : 0;
	}

	private function executeFlow(array $row): bool {
		$task = $row['schedule'];
		$graph = $row['versions'][0]['graph'];
		$row['schedule']['next'] = time() + $task['interval'] * 60;
		// Crash recovery: a terminated process leaves a failed run and a future retry time.
		self::append($row, 'schedule', [], 'task_interrupted');
		self::write($row);
		array_shift($row['runs']);
		$tmp = self::DIR . bin2hex(random_bytes(16)) . '.part';
		try {
			if ($this->owner(true) !== $row['owner']) throw new DomainException('error_permission');
			if ($this->config->get('config_maintenance')) throw new DomainException('task_maintenance');
			$node = $this->sourceId($graph, $task['url']);
			Source::fetch($task['url'], $task['secret'], $task['pin'], $tmp);
			require_once __DIR__ . '/flow_runner.php';
			$settings = ['file_days'=>(int)$this->config->get('module_exchange_file_days'),
				'report_days'=>(int)$this->config->get('module_exchange_report_days')];
			$files = [$node=>['tmp_name'=>$tmp, 'name'=>basename($task['url'])]];
			$result = (new FlowRunner($this->registry))->run($graph, $files, $settings, 10, true);
			self::append($row, 'schedule', $result);
		} catch (\Throwable $e) {
			$reason = Schedule::reason($e);
			if ($reason === 'error_permission') $row['schedule']['enabled'] = false;
			self::append($row, 'schedule', [], $reason);
		} finally {
			if (is_file($tmp)) @unlink($tmp);
		}
		$row['schedule']['next'] = time() + $task['interval'] * 60;
		self::write($row);
		$entry = $row['runs'][0];
		echo $row['id'] . ' ' . $entry['reason'] . ' ' . $entry['rows'] . PHP_EOL;
		return $entry['status'] === 'ok';
	}
}
