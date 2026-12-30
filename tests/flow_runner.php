<?php
declare(strict_types=1);

namespace Opencart\System\Engine {
	class Model {
		public function __construct(protected object $registry) {}
		public function __get(string $key): mixed { return $this->registry->$key; }
	}
}

namespace {
	use Opencart\Admin\Model\Extension\OcnExchange\Module\FlowRunner;
	use Opencart\Admin\Model\Extension\OcnExchange\Module\ImportJob;
	use Opencart\Admin\Model\Extension\OcnExchange\Module\Profile;
	use Ocn\Exchange\ImportReader;
	use Ocn\Exchange\StreamWriter;

	define('DIR_STORAGE', sys_get_temp_dir() . '/ocn-runner-' . bin2hex(random_bytes(8)) . '/');
	define('DB_PREFIX', 'test_');
	require_once __DIR__ . '/../ocn_exchange.ocmod/admin/model/module/flow_runner.php';

	function check(bool $pass, string $message): void {
		if (!$pass) throw new RuntimeException($message);
	}

	function failure(FlowRunner $runner, callable $call, string $reason, string $node): void {
		try {
			$call();
		} catch (DomainException $e) {
			check($e->getMessage() === $reason && $runner->errorNode() === $node, $e->getMessage() . '@' . $runner->errorNode());
			return;
		}
		throw new RuntimeException('Missing failure ' . $reason);
	}

	function graph(array $output, array $source = []): array {
		return ['nodes'=>[['id'=>'input','type'=>'source','config'=>$source], ['id'=>'end','type'=>'output','config'=>$output]],
			'edges'=>[['from'=>'input','to'=>'end','port'=>'yes']]];
	}

	$registry = new stdClass();
	$runner = new FlowRunner($registry);
	$fields = ['product_id', 'sku', 'price', 'quantity'];
	$output = ['mode'=>'file','fields'=>$fields];
	$input = tempnam(sys_get_temp_dir(), 'ocnf');
	$files = ['input'=>['name'=>'goods.CSV','tmp_name'=>$input]];
	$work = DIR_STORAGE . 'ocn_exchange/flows/work/';
	try {
		$result = $runner->run(graph($output), [], [], 10, false);
		check($result['rows'] === 10 && $result['trace']['end']['rows'][4]['quantity'] === '0'
			&& $result['trace']['end']['rows'][1]['price'] === '120' && !isset($result['download']), 'Demo');
		failure($runner, fn()=>$runner->run(graph($output), [], [], 10, true), 'flow_input', 'input');
		file_put_contents($input, "ignored\nsku,price,product_id,quantity\n" . str_repeat("=test,100,7,3\n", 13));
		$config = ['header'=>2,'delimiter'=>','];
		$result = $runner->run(graph($output, $config), $files, [], 10, false);
		check($result['rows'] === 10 && !is_dir($work), 'Preview must be bounded and read-only');
		foreach (['csv','xlsx','xml','yml'] as $format) {
			$result = $runner->run(graph($output + ['format'=>$format], $config), $files, [], 10, true);
			$download = $result['download'];
			try {
				check($result['rows'] === 13 && count($result['trace']['input']['rows']) === 10, 'Full count ' . $format);
				$rows = iterator_to_array((new ImportReader($download, $format))->rows(0));
				$row = array_combine($rows[1], $rows[2]);
				check(count($rows) === 14 && $row['price'] === '100' && $row['sku'] === ($format === 'csv' ? "'=test" : '=test'), $format);
				check($format === 'yml' || $rows[1] === $fields, 'Column order');
			} finally {
				unlink($download);
			}
		}

		(new StreamWriter())->writeSheets($input, [
			['name'=>'Skip','types'=>['text'],'header'=>['other'],'rows'=>[['other']]],
			['name'=>'Read','types'=>['text'],'header'=>['sku'],'rows'=>[['0004']]]
		]);
		$book = ['input'=>['name'=>'book.xlsx','tmp_name'=>$input]];
		$result = $runner->run(graph(['fields'=>['sku']], ['sheet'=>1]), $book, [], 10, false);
		check($result['trace']['end']['rows'][0]['sku'] === '0004', 'Sheet selection and leading zero');

		file_put_contents($input, "sku;sku\n1;2\n");
		failure($runner, fn()=>$runner->run(graph($output), $files, [], 10, true), 'error_import_header', 'input');
		file_put_contents($input, "sku;price\n1;2\n");
		failure($runner, fn()=>$runner->run(graph($output), $files, [], 10, true), 'flow_field', 'end');
		failure($runner, fn()=>$runner->run(graph(['fields'=>['bad/>'],'mode'=>'file','format'=>'xml']), $files, [], 10, true), 'flow_field', 'end');

		$mapped = graph(['mode'=>'prices','key'=>'sku','fields'=>['sku','price']]);
		$mapped['nodes'][] = ['id'=>'map','type'=>'map','config'=>['fields'=>['Артикул'=>'sku','Стоимость'=>'price']]];
		$mapped['edges'] = [['from'=>'input','to'=>'map'],['from'=>'map','to'=>'end']];
		file_put_contents($input, "Артикул;Стоимость\n001;500\n");
		$result = $runner->run($mapped, $files, [], 10, false);
		check($result['trace']['end']['rows'][0] === ['sku'=>'001','price'=>'500'], 'Import profile mapping');
		file_put_contents($input, "name\n" . str_repeat(str_repeat('Я', 12000) . "\n", 50));
		$result = $runner->run(graph($output), $files, [], 50, false);
		check($result['rows'] === 50 && $result['trace']['end']['count'] === 50
			&& strlen(json_encode($result['trace'])) <= 3 * 1024 * 1024, 'Trace budget');
		file_put_contents($input, "sku;price\n1;2\n");
		$registry->user = new class {
			public function getId(): int { return 7; }
			public function hasPermission(string $type, string $route): bool { return true; }
		};
		$registry->db = new class {
			public string $update = '';
			public function escape(string $value): string { return $value; }
			public function query(string $sql): object {
				if (str_starts_with($sql, 'DELETE FROM test_ocn_exchange_result ')) return new stdClass();
				if (str_starts_with($sql, 'UPDATE test_ocn_exchange_import ')) {
					$this->update = $sql;
					return new stdClass();
				}
				check(str_contains($sql, 'WHERE id=5 AND user_id=7'), 'Private profile');
				return (object)['row'=>['name'=>'Supplier', 'kind'=>'import','settings'=>json_encode([
					'format'=>'csv','supplier'=>'1','columns'=>['sku','price'],'mapping'=>['supplier_sku','price'],
					'mode'=>'products','key'=>'supplier_sku','store_id'=>'0','language_id'=>'1',
					'markup'=>'10','step'=>'1','rounding'=>'nearest','sku_map'=>'1=7'
				])]];
			}
		};
		$supplier = graph(['profile_id'=>5,'mode'=>'products','fields'=>['supplier_sku','price']]);
		$result = $runner->run($supplier, $files, [], 10, false);
		check($result['trace']['input']['rows'][0] === ['supplier_sku'=>'1','price'=>'2'], 'Supplier mapping');
		$registry->load = new class {
			public function model(string $route): void { check(str_ends_with($route, '/profile'), 'Profile lookup'); }
		};
		$registry->model_extension_ocn_exchange_module_profile = new Profile($registry);
		[, $snapshot] = $registry->model_extension_ocn_exchange_module_profile->importSettings(5, ['sku','price']);
		$config = ['columns'=>$snapshot['mapping'],'total'=>1,'widest'=>2] + $snapshot;
		$start = new ReflectionMethod(ImportJob::class, 'start');
		$job = new ImportJob($registry);
		$start->invoke($job, 'test', ['config'=>$config], ['profile_id'=>5] + $snapshot, $snapshot);
		check(str_contains($registry->db->update, '"supplier_rules"') && str_contains($registry->db->update, '"profile":"Supplier"'), 'Supplier rules');
		try {
			$start->invoke($job, 'test', ['config'=>$config], ['profile_id'=>5] + $snapshot, ['markup'=>'50'] + $snapshot);
			throw new RuntimeException('Stale supplier profile accepted');
		} catch (DomainException $e) {
			check($e->getMessage() === 'supplier_profile_changed', 'Stale profile');
		}
		file_put_contents($input, "price;sku\n1;2\n");
		failure($runner, fn()=>$runner->run($supplier, $files, [], 10, false), 'catalog_profile_headers', 'input');
		check(glob($work . '*') === [], 'Temporary files after failure');
		echo "Flow runner OK\n";
	} finally {
		unlink($input);
		foreach ([$work, DIR_STORAGE . 'ocn_exchange/flows', DIR_STORAGE . 'ocn_exchange', DIR_STORAGE] as $dir) {
			if (is_dir($dir)) rmdir($dir);
		}
	}
}
