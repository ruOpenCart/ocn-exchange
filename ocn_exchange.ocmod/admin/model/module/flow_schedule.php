<?php
namespace Opencart\Admin\Model\Extension\OcnExchange\Module;

use DomainException;
use OcnExchange\Source;

require_once DIR_EXTENSION . 'ocn_exchange/system/library/source.php';
require_once __DIR__ . '/schedule_apply.php';
require_once __DIR__ . '/schedule_policy.php';
require_once __DIR__ . '/supplier.php';
require_once __DIR__ . '/flow_queue.php';
require_once __DIR__ . '/flow_queue_notify.php';

trait FlowSchedule {
	use FlowQueue, FlowQueueNotify, ScheduleApply;

	private function bindings(array $graph, array $data): array {
		$inputs = $outputs = [];
		foreach ($graph['nodes'] as $node) {
			if ($node['type'] === 'source' && ($node['config']['format'] ?? '') !== 'catalog') {
				$inputs[$node['id']] = $node['config'] ?? [];
			}
			if ($node['type'] === 'output') $outputs[] = $node['config'] ?? [];
		}
		$output = $outputs[0] ?? [];
		$mode = $output['mode'] ?? '';
		if (count($outputs) !== 1 || !in_array($mode, ['prices','products','categories'], true)
			|| !empty($output['download_images'])) throw new DomainException('flow_schedule');
		if ($mode === 'categories' && !$this->user->hasPermission('access', 'catalog/category')) {
			throw new DomainException('error_permission');
		}
		// 1.7 stored one binding directly in the schedule.
		$bindings = $data['sources'] ?? (count($inputs) === 1 ? [array_key_first($inputs)=>$data] : []);
		if (!is_array($bindings) || count($bindings) !== count($inputs)) throw new DomainException('flow_schedule');
		$sources = [];
		foreach ($inputs as $id=>$config) {
			$item = $bindings[$id] ?? null;
			if (!is_array($item)) throw new DomainException('flow_schedule');
			$source = [];
			foreach (['url','secret','pin'] as $key) {
				if (!is_string($item[$key] ?? '')) throw new DomainException('flow_schedule');
				$source[$key] = trim($item[$key] ?? '');
			}
			try {
				Source::validate($source['url'], $source['secret'], $source['pin']);
			} catch (\RuntimeException $e) {
				throw new DomainException($e->getMessage());
			}
			$format = strtolower(pathinfo($source['url'], PATHINFO_EXTENSION));
			if ($format !== ($config['format'] ?? $format)) throw new DomainException('flow_schedule');
			$sources[$id] = $source;
		}
		return [$sources, $output];
	}

	private function schedule(array $graph, array $data): array {
		$interval = filter_var($data['interval'] ?? '', FILTER_VALIDATE_INT);
		$min_rows = filter_var($data['min_rows'] ?? 1, FILTER_VALIDATE_INT);
		if (!in_array($interval, [15,60,360,1440], true) || $min_rows < 1 || $min_rows > 100000) {
			throw new DomainException('flow_schedule');
		}
		[$sources, $output] = $this->bindings($graph, $data);
		$options = [];
		if (!empty($data['auto_apply'])) {
			$profile = filter_var($output['profile_id'] ?? '', FILTER_VALIDATE_INT);
			if ($data['auto_apply'] !== '1' || $profile < 1 || $output['mode'] !== 'products'
				|| ($output['key'] ?? '') !== 'supplier_sku' || count($sources) !== 1) throw new DomainException('flow_schedule');
			self::acknowledge($data);
			$owner = $this->owner(true);
			$this->authorize($owner);
			$settings = $this->profileSettings($profile, $owner);
			if (($output['fields'] ?? []) !== array_values(array_diff($settings['mapping'], ['']))) {
				throw new DomainException('auto_profile');
			}
			$options = SchedulePolicy::limits($data) + ['auto_apply'=>true, 'profile_id'=>$profile,
				'fingerprint'=>SchedulePolicy::fingerprint($settings)];
		}
		$notify = ($data['notify'] ?? '') === '1';
		if ($notify) $options['notification_revision'] = $this->notificationTarget($output)[1]['revision'];
		return compact('sources','interval','min_rows','notify') + $options + [
			'enabled'=>true, 'state'=>'waiting', 'progress'=>0, 'next'=>time() + $interval * 60
		];
	}

	private function profileSettings(int $profile, int $owner): array {
		$row = $this->db->query('SELECT settings FROM ' . DB_PREFIX .
			"ocn_exchange_profile WHERE id=$profile AND user_id=$owner AND kind='import'")->row;
		if (!$row) throw new DomainException('auto_profile');
		return json_decode($row['settings'], true, flags: JSON_THROW_ON_ERROR);
	}

	private function publicSchedule(array $row): array {
		$task = $row['schedule'];
		$sources = $task['sources'] ?? [];
		if (!isset($task['sources'])) {
			foreach ($row['versions'][0]['graph']['nodes'] as $node) {
				if ($node['type'] === 'source') $sources[$node['id']] = $task;
			}
		}
		$public = array_intersect_key($task, array_flip(['interval','enabled','state','progress','min_rows',
			'notify','auto_apply','auto_rows','auto_price','auto_stock']));
		return $public + [
			'url'=>reset($sources)['url'] ?? '', 'sources'=>array_map(static fn($source)=>['url'=>$source['url']], $sources),
			'next'=>gmdate('Y-m-d H:i:s', $task['next']), 'state'=>$task['enabled'] ? 'waiting' : 'paused',
			'progress'=>0, 'min_rows'=>1, 'notify'=>false, 'auto_apply'=>false
		];
	}

	private function control(array &$row, string $action, array $data): void {
		$task = &$row['schedule'];
		if (!$task) throw new DomainException('flow_schedule');
		if ($action === 'pause') {
			$task['state'] = 'paused';
			$task['enabled'] = false;
			return;
		}
		if (($action === 'enqueue') !== $task['enabled'] || ($task['state'] ?? '') === 'queued') {
			throw new DomainException('task_busy');
		}
		if (!empty($task['auto_apply'])) {
			self::acknowledge($data);
			$this->guard($task + ['owner'=>$row['owner']]);
		}
		$task['enabled'] = true;
		$task['state'] = 'queued';
		$task['progress'] = 0;
		$task['next'] = time();
	}
}
