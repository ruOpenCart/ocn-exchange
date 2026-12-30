<?php
declare(strict_types=1);

// Isolated model test. SQLite exercises the queries, but does not simulate InnoDB locks.
namespace Opencart\System\Engine {
	class Model {
		public function __construct(public object $db, public object $user) {}
	}
}

namespace {
	use Opencart\Admin\Model\Extension\OcnExchange\Module\ProductDetails;
	use Opencart\Admin\Model\Extension\OcnExchange\Module\Profile;
	use Opencart\Admin\Model\Extension\OcnExchange\Module\ExportJob;

	if (PHP_SAPI !== 'cli') {
		exit;
	}

	define('DB_PREFIX', 'oc_');
	require __DIR__ . '/../ocn_exchange.ocmod/admin/model/module/product_details.php';
	require __DIR__ . '/../ocn_exchange.ocmod/admin/model/module/profile.php';
	require __DIR__ . '/../ocn_exchange.ocmod/admin/model/module/export_job.php';

	function expect(bool $ok, string $message): void {
		if (!$ok) {
			throw new RuntimeException($message);
		}
	}

	function denied(callable $call): void {
		try {
			$call();
		} catch (DomainException $e) {
			expect($e->getMessage() === 'error_permission', 'permission error');
			return;
		}
		throw new RuntimeException('Missing access check');
	}

	$user = new class {
		public bool $allowed = true;
		public function getId(): int {
			return 1;
		}
		public function hasPermission(string $type, string $route): bool {
			return $route !== 'catalog/download' || ($type === 'access' && $this->allowed);
		}
	};
	$db = new class {
		public PDO $pdo;
		private int $count;
		public function __construct() {
			$this->pdo = new PDO('sqlite::memory:');
		}
		public function query(string $sql): object {
			$stmt = $this->pdo->query(str_replace(' FOR UPDATE', '', $sql));
			$this->count = $stmt->rowCount();
			$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
			return (object)['rows' => $rows, 'row' => $rows[0] ?? []];
		}
		public function countAffected(): int {
			return $this->count;
		}
	};
	$db->pdo->exec("CREATE TABLE oc_product(product_id INTEGER PRIMARY KEY, image TEXT, manufacturer_id INTEGER);
		CREATE TABLE oc_manufacturer(manufacturer_id INTEGER, name TEXT);
		CREATE TABLE oc_manufacturer_to_store(manufacturer_id INTEGER, store_id INTEGER);
		CREATE TABLE oc_download(download_id INTEGER PRIMARY KEY, filename TEXT, mask TEXT, date_added TEXT);
		CREATE TABLE oc_product_to_download(product_id INTEGER, download_id INTEGER, PRIMARY KEY(product_id,download_id));
		INSERT INTO oc_product VALUES (7,'',0),(8,'',0);
		INSERT INTO oc_download VALUES (1,'private1','a','2026'),(2,'private2','b','2026'),(3,'private3','c','2026');
		INSERT INTO oc_product_to_download VALUES (7,1),(7,2),(8,2);");
	$model = new ProductDetails($db, $user);
	$profiles = new Profile($db, $user);
	$db->pdo->exec('CREATE TABLE oc_ocn_exchange_profile(id INTEGER, name TEXT, kind TEXT, settings TEXT, user_id INTEGER)');
	$insert = $db->pdo->prepare('INSERT INTO oc_ocn_exchange_profile VALUES (?,?,?,?,1)');
	$insert->execute([1, 'a', 'import', json_encode(['columns'=>['x'], 'mapping'=>['downloads']])]);
	$insert->execute([2, 'b', 'export', json_encode(['columns'=>['product_id','downloads']])]);
	$insert->execute([3, 'c', 'import', json_encode(['columns'=>['downloads'], 'mapping'=>['price']])]);
	$user->allowed = false;
	expect(array_column($profiles->all(), 'id') === [3], 'old profile without download mapping');
	denied(fn() => $profiles->label(2, 'export'));
	denied(fn() => $profiles->importSettings(1, ['x']));
	denied(fn() => (new ExportJob($db, $user))->start([], ['options'=>['header'=>['downloads'=>'Download IDs']]]));
	$user->allowed = true;
	expect(count($profiles->all()) === 3, 'profiles restored');
	$read = fn() => $model->read([7,8], 1, 0, false, ['downloads']);
	$original = $read();
	expect($original[7]['downloads'] === '[1,2]' && !str_contains(json_encode($original), 'private'), 'export');
	$check = fn(string $value) => $model->check([['downloads' => $value]], [[
		'status' => 'unchanged', 'product_id' => 7, 'new' => false,
		'source' => ['details' => $original[7], 'csv' => true]
	]], 1, 0)[0];
	foreach (['7','{}','[1,1]','[0]','[-1]','[2.5]','["1"]','[999]','[2147483648]','[true]'] as $invalid) {
		expect($check($invalid)['reason'] === 'px_downloads', $invalid);
	}
	expect($check('')['status'] === 'unchanged' && $check('[2,1]')['status'] === 'unchanged', 'blank or reordered');
	$user->allowed = false;
	denied($read);
	denied(fn() => $check('[]'));
	expect($check('')['status'] === 'unchanged', 'blank cell requests no links');
	$user->allowed = true;
	foreach (['[3,2]' => '[2,3]', '[]' => '[]'] as $input => $expected) {
		$row = json_decode(json_encode($check($input)), true);
		expect($row['status'] === 'changed' && $row['before']['downloads'] === '[1,2]' && $row['after']['downloads'] === $expected, 'compare');
		$guard = fn(bool $undo, bool $preview = false) => $model->guard([$row], 1, 0, $undo, $preview)[0];
		expect(isset($guard(false, true)['patch']) && $read() === $original, 'preview');
		$db->pdo->exec('INSERT INTO oc_product_to_download VALUES (7,3)');
		expect($guard(false)['reason'] === 'px_changed' && $check('[]')['status'] === 'conflict', 'link conflict');
		$db->pdo->exec('DELETE FROM oc_product_to_download WHERE product_id=7 AND download_id=3');
		if ($input !== '[]') {
			$db->pdo->exec("UPDATE oc_download SET filename='other' WHERE download_id=3");
			expect($guard(false)['reason'] === 'px_changed', 'new reference replaced');
			$db->pdo->exec("UPDATE oc_download SET filename='private3' WHERE download_id=3");
		}
		$patch = $guard(false)['patch'];
		$user->allowed = false;
		denied(fn() => $guard(false, true));
		denied(fn() => $guard(false));
		denied(fn() => $model->write([$patch], 1, 0));
		$user->allowed = true;
		expect($read() === $original, 'denied before any write');
		$model->write([$patch], 1, 0);
		expect($read()[7]['downloads'] === $expected && $read()[8] === $original[8], 'apply');
		$user->allowed = false;
		denied(fn() => $guard(true, true));
		denied(fn() => $guard(true));
		$user->allowed = true;
		$db->pdo->exec("UPDATE oc_download SET mask='changed' WHERE download_id=1");
		expect($guard(true)['reason'] === 'px_changed', 'rollback reference replaced');
		$db->pdo->exec("UPDATE oc_download SET mask='a' WHERE download_id=1");
		$model->write([$guard(true)['patch']], 1, 0);
		expect($read() === $original, 'rollback');
	}
	echo "Download links OK\n";
}
