<?php
/** Offline persistence and worker tests. No OpenCart install or external connections. */
namespace Opencart\System\Engine {
	class Model {
		public function __construct(protected object $registry) {}
		public function __get(string $key): object { return $this->registry->$key; }
	}
}

namespace {
	use Opencart\Admin\Model\Extension\OcnExchange\Module\FlowStore;
	use Opencart\Admin\Model\Extension\OcnExchange\Module\Schedule;

	function check(bool $ok, string $label): void {
		if (!$ok) throw new RuntimeException($label);
	}
	function fails(string $key, callable $operation): void {
		try {
			$operation();
		} catch (DomainException $e) {
			if ($key === $e->getMessage()) return;
			throw $e;
		}
		throw new RuntimeException("Missing $key");
	}

	define('DB_PREFIX', 'test_');
	define('DIR_STORAGE', sys_get_temp_dir() . '/ocn-flow-' . bin2hex(random_bytes(8)) . '/');
	define('DIR_EXTENSION', DIR_STORAGE);
	$root = __DIR__ . '/../ocn_exchange.ocmod/';
	$lib = DIR_EXTENSION . 'ocn_exchange/system/library/';
	$flows = DIR_STORAGE . 'ocn_exchange/flows/';
	$tasks = DIR_STORAGE . 'ocn_exchange/schedules/';
	mkdir($lib . 'exchange', 0700, true);
	try {
		copy($root . 'system/library/source.php', $lib . 'source.php');
		copy($root . 'system/library/exchange/flow.php', $lib . 'exchange/flow.php');
		require $root . 'admin/model/module/flow_store.php';
		require $root . 'admin/model/module/schedule.php';
		$registry = new class {
			public object $config;
			public object $user;
			public object $db;
			public function set(string $key, object $object): void { $this->$key = $object; }
		};
		$registry->config = new class {
			public function get(string $key): bool { return $key === 'module_exchange_status'; }
		};
		$registry->db = new class {
			public function query(string $sql): object {
				check(str_contains($sql, 'u.user_id=4 AND u.status=1'), 'worker owner');
				return (object)['row'=>[]]; // Owner no longer active.
			}
		};
		$user = $registry->user = new class {
			public int $id = 4;
			public string $deny = '';
			public function getId(): int { return $this->id; }
			public function hasPermission(string $type, string $route): bool { return "$type:$route" !== $this->deny; }
		};
		$store = new FlowStore($registry);
		$worker = new Schedule($registry);
		$graph = ['nodes'=>[
			['id'=>'a','type'=>'source','config'=>['format'=>'csv']],
			['id'=>'b','type'=>'output','config'=>['mode'=>'prices']]
		], 'edges'=>[['from'=>'a','to'=>'b','port'=>'yes']]];
		$new = ['name'=>'Прайс','graph'=>$graph];
		$one = $store->manage('save', $new)['flow'];
		$id = $one['id'];
		$ref = ['id'=>$id,'revision'=>'1'];
		check($one['revision'] === 1 && $one['graph'] === $graph, 'create');
		$user->id++;
		check(!$store->manage('list', [])['flows'], 'owner list');
		fails('error_permission', fn()=>$store->manage('load', $ref));
		fails('error_permission', fn()=>$store->record($id, 1, []));
		$user->id--;
		$user->deny = 'access:extension/ocn_exchange/profile';
		fails('error_permission', fn()=>$store->manage('save', $new));
		$user->deny = 'modify:extension/ocn_exchange/schedule';
		fails('error_permission', fn()=>$store->manage('schedule', $ref));
		$user->deny = '';
		fails('flow_store', fn()=>$store->manage('load', ['id'=>'../']));
		fails('flow_graph', fn()=>$store->manage('save', ['graph'=>[]] + $new));
		fails('flow_stale', fn()=>$store->manage('save', ['id'=>$id] + $new));
		$lock = fopen($flows . 'worker.lock', 'c');
		flock($lock, LOCK_EX);
		try {
			fails('task_busy', fn()=>$store->manage('save', $new));
		} finally {
			fclose($lock);
		}
		$store->record($id, 1, ['rows'=>42,'issues'=>1,'trace'=>['private'],'job'=>str_repeat('a', 32),'revision'=>str_repeat('b', 32)]);
		$run = $store->manage('runs', $ref)['runs'][0];
		check($run['rows'] === 42 && $run['reason'] === 'task_issues' && !isset($run['trace']), 'run fields');
		$task = $ref + ['url'=>'https://example.org/feed.csv','interval'=>'60','secret'=>'DEMO'];
		fails('source_blocked', fn()=>$store->manage('schedule', ['url'=>'https://127.0.0.1/feed.csv'] + $task));
		fails('flow_schedule', fn()=>$store->manage('schedule', ['auto_apply'=>'1'] + $task));
		fails('flow_schedule', fn()=>$store->manage('schedule', ['url'=>'https://example.org/feed.xlsx'] + $task));
		$result = $store->manage('schedule', $task)['flow'];
		check(!isset($result['schedule']['secret']) && $result['schedule']['enabled'], 'redact');
		fails('flow_stale', fn()=>$store->record($id, 1, []));
		fails('flow_stale', fn()=>$store->manage('unschedule', $ref));
		check($worker->worker('') === 0 && $registry->user === $user, 'skip future');
		check($worker->worker($id) === 1, 'revoked user');
		$registry->user = $user;
		check(!$store->manage('load', $ref)['flow']['schedule']['enabled'], 'disable on permission loss');
		check($store->manage('runs', $ref)['runs'][0]['reason'] === 'error_permission', 'worker journal');
		$store->manage('unschedule', ['revision'=>2] + $ref);
		$store->manage('schedule', ['revision'=>3,'url'=>'sftp://example.org/feed.csv','pin'=>str_repeat('A',43)] + $task);
		fails('error_risk_ack', fn()=>$store->manage('save', ['revision'=>4] + $new + $ref));
		$changed = $store->manage('save', ['name'=>'Updated','revision'=>4,'ocn_risk_ack'=>'1'] + $new + $ref)['flow'];
		check(!$changed['schedule'] && $changed['version'] === 5, 'invalidate binding');
		check($store->manage('load', ['version'=>1] + $ref)['flow']['name'] === $new['name'], 'version');
		check(count($store->manage('history', $ref)['history']) === 2, 'history');
		fails('error_risk_ack', fn()=>$store->manage('delete', $changed));
		check(!$store->manage('delete', $changed + ['ocn_risk_ack'=>'1'])['flows'], 'delete');
		$other = $new;
		$other['graph']['nodes'][1]['config']['mode'] = 'file';
		$version = $store->manage('save', $other)['flow'];
		fails('flow_schedule', fn()=>$store->manage('schedule', $version + $task));
		$other['graph']['nodes'][] = ['type'=>'source','id'=>'c','config'=>['format'=>'csv']];
		$other['graph']['edges'][] = ['from'=>'c','to'=>'b'];
		$other['graph']['nodes'][1]['config']['mode'] = 'prices';
		$version = $store->manage('save', $other + $version)['flow'];
		fails('flow_schedule', fn()=>$store->manage('schedule', $version + $task));
		for ($i = 0; $i < 20; $i++) {
			$version = $store->manage('save', $new + $version)['flow'];
		}
		check(count($store->manage('history', $version)['history']) === 20, 'version limit');
		fails('flow_stale', fn()=>$store->manage('load', ['version'=>1] + $version));
		for ($i = 0; $i < 101; $i++) {
			$store->record($version['id'], $version['revision'], ['rows'=>$i]);
		}
		$runs = $store->manage('runs', $version)['runs'];
		check(count($runs) === 100 && $runs[0]['rows'] === 100 && $runs[99]['rows'] === 1, 'journal limit');
		mkdir($flows . 'work');
		touch($flows . 'work/' . $version['id'] . '.tmp');
		touch($flows . 'work/keep.tmp');
		FlowStore::purge();
		check(!glob($flows . '*.json'), 'purge');
		check(glob($flows . 'work/*.tmp') === [$flows . 'work/keep.tmp'], 'selective cleanup');
		echo "Flow storage OK\n";
	} finally {
		foreach ([$flows . 'work/',$flows,$tasks,$lib . 'exchange/',$lib,DIR_STORAGE . 'ocn_exchange/system/',DIR_STORAGE . 'ocn_exchange/',DIR_STORAGE] as $dir) {
			if (!is_dir($dir)) continue;
			foreach (glob($dir . '*') as $path) {
				if (is_file($path)) unlink($path);
			}
			rmdir(realpath($dir));
		}
	}
}
