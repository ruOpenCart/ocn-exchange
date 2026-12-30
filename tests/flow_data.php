<?php
declare(strict_types=1);

namespace Opencart\System\Engine {
	class Model {
		public function __construct(protected object $registry) {}
		public function __get(string $key): mixed { return $this->registry->$key; }
	}
}

namespace OcnExchange {
	// Deterministic transport with real Source URL, DNS, byte-limit and TLS options.
	function dns_get_record(string $name, int $flags): array {
		return [['ip'=>'93.184.216.34']];
	}
	function curl_init(): object { return new \stdClass(); }
	function curl_setopt_array(object $curl, array $options): bool {
		\check(!$options[CURLOPT_FOLLOWLOCATION] && $options[CURLOPT_SSL_VERIFYHOST] === 2
			&& $options[CURLOPT_SSL_VERIFYPEER] && $options[CURLOPT_PROXY] === ''
			&& $options[CURLOPT_RESOLVE] === ['shop.example:443:93.184.216.34'], 'Transport');
		$curl->writer = $options[CURLOPT_WRITEFUNCTION];
		return true;
	}
	function curl_exec(object $curl): bool {
		$data = $GLOBALS['fixture'];
		return ($curl->writer)($curl, $data) === strlen($data);
	}
	function curl_getinfo(object $curl, int $key): int { return 200; }
	function curl_errno(object $curl): int { return 0; }
}

namespace {
	use Opencart\Admin\Model\Extension\OcnExchange\Module\FlowRunner;
	use Ocn\Exchange\FlowImages;

	define('DIR_STORAGE', sys_get_temp_dir() . '/ocn-data-' . bin2hex(random_bytes(8)) . '/');
	define('DIR_IMAGE', DIR_STORAGE . 'image/');
	define('DB_PREFIX', 'test_');
	require_once __DIR__ . '/../ocn_exchange.ocmod/admin/model/module/flow_runner.php';

	function check(bool $pass, string $message): void {
		if (!$pass) throw new RuntimeException($message);
	}

	function fail(callable $action, string $reason): void {
		try {
			$action();
		} catch (DomainException $e) {
			check($reason === $e->getMessage(), $e->getMessage());
			return;
		}
		throw new RuntimeException("Expected $reason");
	}

	function graph(array $source, array $output): array {
		return ['nodes'=>[['id'=>'src','type'=>'source','config'=>$source], ['id'=>'end','type'=>'output','config'=>$output]],
			'edges'=>[['from'=>'src','to'=>'end']]];
	}

	$db = new class {
		public int $total = 205;
		public bool $access = true;
		public function hasPermission(string $type, string $route): bool { return $this->access; }
		public function query(string $sql): object {
			if (str_contains($sql, 'test_currency WHERE status=1 AND value>0')) {
				return (object)['rows'=>[['code'=>'USD','value'=>'1.00000000'],['code'=>'EUR','value'=>'0.90000000']]];
			}
			if (str_contains($sql, 'test_language WHERE language_id=2') || str_contains($sql, 'test_store WHERE store_id=3')) {
				return (object)['row'=>['id'=>1]];
			}
			if (str_contains($sql, 'MAX(product_id)')) return (object)['row'=>['id'=>$this->total]];
			if (str_contains($sql, 'test_product_code')) {
				return (object)['rows'=>[['product_id'=>1,'value'=>'007'],['product_id'=>2,'value'=>'a'],['product_id'=>2,'value'=>'b']]];
			}
			if (str_contains($sql, 'test_product_to_category')) {
				return (object)['rows'=>[['product_id'=>1,'category_id'=>4,'name'=>'A &amp; B']]];
			}
			check(str_contains($sql, 's.store_id=3') && str_contains($sql, 'd.language_id=2')
				&& str_contains($sql, "p.date_modified >= '2026-02-01 15:10:00'") && preg_match('/p.product_id>(\d+)/', $sql, $after)
				&& preg_match('/LIMIT (\d+)/', $sql, $limit) && $limit[1] <= 200, 'Catalog query');
			$rows = [];
			for ($id = $after[1] + 1; $id <= min($this->total, $after[1] + $limit[1]); $id++) {
				$rows[] = ['product_id'=>$id,'name'=>'Test','price'=>'100','model'=>'P','quantity'=>1];
			}
			return (object)['rows'=>$rows];
		}
	};

	$runner = new FlowRunner((object)['db'=>$db,'user'=>$db]);
	$input = tempnam(sys_get_temp_dir(), 'ocnd');
	$files = ['src'=>['name'=>'test.json','tmp_name'=>$input]];
	$source = ['format'=>'catalog','store_id'=>3,'language_id'=>2,'since'=>'2026-02-01T15:10'];
	$output = ['mode'=>'file','format'=>'json','fields'=>['sku','price']];
	$work = DIR_STORAGE . 'ocn_exchange/flows/work/';
	try {
		$g = graph($source, $output);
		$g['nodes'][] = ['id'=>'fx','type'=>'currency','config'=>['field'=>'price','from'=>'USD','to'=>'EUR']];
		$g['edges'] = [['from'=>'src','to'=>'fx'],['from'=>'fx','to'=>'end']];
		$result = $runner->run($g, [], [], 10, false);
		$rows = $result['trace']['end']['rows'];
		check($result['trace']['end']['origins'][9] === 'src:10', 'Source lineage');
		check(count($rows) === 10 && $rows[0]['sku'] === '007' && $rows[1]['sku'] === '' && $rows[0]['category_ids'] === '4'
			&& $rows[0]['categories'] === 'A & B' && (float)$rows[0]['price'] === 90.0 && !file_exists(DIR_STORAGE), 'Catalog');
		$db->access = false;
		fail(fn()=>$runner->run($g, [], [], 10, false), 'error_permission');
		$db->access = true;
		fail(fn()=>$runner->run(graph(['since'=>'2025-02-29'] + $source, $output), [], [], 10, false), 'flow_input');
		$result = $runner->run($g, [], [], 10, true);
		check(count(json_decode(file_get_contents($result['download']), true)) === 205, 'Catalog pages');
		unlink($result['download']);
		fail(fn()=>$runner->run($g, [], [], 10, true, false, static fn(int $percent)=>throw new DomainException('cancelled')), 'cancelled');
		check(glob($work . '*') === [], 'Cancelled work');
		$json = graph(['format'=>'json'], $output);
		file_put_contents($input, '[{"sku":"001","price":10.1200},{"price":13,"sku":"a\"b"}]');
		$result = $runner->run($json, $files, [], 10, true);
		check(file_get_contents($result['download']) === '[{"sku":"001","price":"10.1200"},{"sku":"a\"b","price":"13"}]', 'JSON');
		unlink($result['download']);
		foreach (['[{"sku":["a"]}]','[{"sku":"a"},]','[{"sku":"1"},{"price":"2"}]','[{"sku":123}]garbage'] as $bad) {
			file_put_contents($input, $bad);
			fail(fn()=>$runner->run($json, $files, [], 10, false), 'error_import_structure');
		}
		file_put_contents($input, '[{"sku":1,"\u0073ku":2}]');
		fail(fn()=>$runner->run($json, $files, [], 10, false), 'error_import_header');
		file_put_contents($input, str_repeat(' ', 8388609));
		fail(fn()=>$runner->run($json, $files, [], 10, false), 'flow_limit');

		$image = graph(['format'=>'json'], ['mode'=>'products','download_images'=>true,'fields'=>['sku','image']]);
		file_put_contents($input, '[{"sku":"1","image":"https://127.0.0.1/a.png"}]');
		fail(fn()=>$runner->run($image, $files, [], 10, true), 'flow_image_confirm');
		fail(fn()=>$runner->run($image, $files, [], 10, false), 'flow_image');
		if (extension_loaded('gd') && extension_loaded('curl')) {
			$url = 'https://shop.example/a.png';
			file_put_contents($input, json_encode([['sku'=>'1','image'=>$url]]));
			$fixture = 'invalid';
			fail(fn()=>$runner->run($image, $files, [], 10, false), 'flow_image');
			$fixture = str_repeat('a',4194305);
			fail(fn()=>$runner->run($image, $files, [], 10, false), 'flow_limit');
			ob_start();
			imagepng(imagecreatetruecolor(4, 4));
			$fixture = ob_get_clean() . 'marker';
			$runner->run($image, $files, [], 10, false);
			check(!is_dir(DIR_IMAGE), 'Preview wrote a file');
			mkdir(DIR_IMAGE . 'catalog', 0700, true);
			$images = new FlowImages();
			$row = iterator_to_array($images->rows([['images'=>"$url | $url"]], ['images'], true))[0];
			[$a, $b] = explode('|', $row['images']);
			$images->save();
			check($a === $b && is_file(DIR_IMAGE . $a) && !str_contains(file_get_contents(DIR_IMAGE . $a), 'marker'), 'Re-encode');
			unlink(DIR_IMAGE . $a);
		}
		if (in_array('--large', $argv, true)) {
			$db->total = 100000;
			$result = $runner->run($g, [], [], 10, true);
			check($result['rows'] === 100000, 'Catalog 100k');
			unlink($result['download']);
			$merge = graph([], $output);
			$merge['nodes'][] = ['id'=>'other','type'=>'source'];
			$merge['nodes'][] = ['id'=>'m','type'=>'merge','config'=>['key'=>'sku','field'=>'price','mode'=>'min']];
			$merge['edges'] = [['from'=>'src','to'=>'m'],['from'=>'other','to'=>'m'],['from'=>'m','to'=>'end']];
			$second = tempnam(sys_get_temp_dir(), 'ocnd');
			try {
				$csv = [];
				foreach (['src'=>$input,'other'=>$second] as $id=>$path) {
					$stream = fopen($path,'wb');
					fwrite($stream,"sku;price\n");
					$price = $id === 'src' ? 9 : 7;
					for ($i=1; $i<=100000; $i++) fwrite($stream,"S$i;$price\n");
					fclose($stream);
					$csv[$id] = ['name'=>'prices.csv','tmp_name'=>$path];
				}
				$progress = 0;
				$result = $runner->run($merge, $csv, [], 10, true, false, function(int $value) use (&$progress) {
					check($value >= $progress, 'Progress');
					$progress = $value;
				});
				check($result['rows'] === 100000 && $result['trace']['end']['rows'][0]['price'] === '7' && $progress === 85, 'Merge');
				unlink($result['download']);
				echo '100k catalog + 2 x 100k CSV OK, peak bytes ' . memory_get_peak_usage(true) . "\n";
			} finally {
				unlink($second);
			}
		}
		echo "Flow data OK\n";
	} finally {
		unlink($input);
		foreach ([$work, DIR_STORAGE . 'ocn_exchange/flows', DIR_STORAGE . 'ocn_exchange',
			DIR_IMAGE . 'catalog/ocn_exchange', DIR_IMAGE . 'catalog', DIR_IMAGE, DIR_STORAGE] as $dir) {
			if (is_dir($dir)) rmdir($dir);
		}
	}
}
