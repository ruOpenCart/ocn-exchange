<?php
declare(strict_types=1);

use Ocn\Exchange\ApiService;
use Ocn\Exchange\ApiStore;

if (PHP_SAPI !== 'cli') exit(1);

function check(bool $ok, string $message): void {
	if (!$ok) throw new RuntimeException($message);
}

final class LocalDb {
	private PDO $db;
	private int $affected = 0;

	public function __construct() {
		$this->db = new PDO('sqlite::memory:');
	}

	public function query(string $sql): object {
		$sql = str_replace([' FOR UPDATE','START TRANSACTION','NOW()','UTC_TIMESTAMP()-INTERVAL 30 DAY','UTC_TIMESTAMP()'],
			['','BEGIN','CURRENT_TIMESTAMP',"datetime('now', '-30 days')",'CURRENT_TIMESTAMP'], $sql);
		if (str_contains($sql, 'information_schema.TABLES')) $sql = 'SELECT 5 AS n';
		if (str_starts_with($sql, 'SET TRANSACTION')) $sql = 'SELECT 1';
		if (str_starts_with($sql, 'DELETE FROM oc_ocn_exchange_api_write')) $sql = str_replace(' LIMIT 100', '', $sql);
		$result = $this->db->query($sql);
		$this->affected = $result->rowCount();
		$rows = $result->fetchAll(PDO::FETCH_ASSOC);
		return (object)['rows' => $rows, 'row' => $rows[0] ?? []];
	}

	public function escape(string $value): string { return substr($this->db->quote($value), 1, -1); }
	public function countAffected(): int { return $this->affected; }
}

$installed = ($argv[1] ?? '') === '--installed';
if ($installed) {
	require getcwd() . '/config.php';
	check(DB_HOSTNAME === '127.0.0.1' && DB_DATABASE === 'exchange_lab' && DB_PREFIX === 'oc_', 'isolated lab required');
	require DIR_SYSTEM . 'startup.php';
	$loader = new Opencart\System\Engine\Autoloader();
	$loader->register('Opencart\\System', DIR_SYSTEM);
	$db = new Opencart\System\Library\DB(DB_DRIVER, DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (string)DB_PORT);
	$root = DIR_EXTENSION . 'ocn_exchange/';
} else {
	define('DB_PREFIX', 'oc_');
	$db = new LocalDb();
	$root = __DIR__ . '/../ocn_exchange.ocmod/';
}
require $root . 'system/library/exchange/api.php';

// Shadow the lab tables for this connection only. No fixture can outlive the process.
$tables = [
	'product' => 'product_id INT PRIMARY KEY,model TEXT,master_id INT,price TEXT,quantity INT,status INT,date_modified DATETIME',
	'product_to_store' => 'product_id INT,store_id INT',
	'product_option_value' => 'product_id INT,subtract INT',
	'order' => 'order_id INT,store_id INT,customer_id INT,order_status_id INT,total TEXT,currency_code TEXT,currency_value TEXT,date_added DATETIME',
	'customer' => 'customer_id INT,store_id INT,customer_group_id INT,firstname TEXT,lastname TEXT,email TEXT,status INT,password TEXT',
	'ocn_exchange_mutex' => 'id INT PRIMARY KEY',
	'ocn_exchange_api_sync' => 'stream TEXT PRIMARY KEY,accepted TEXT,after_id INT,pending TEXT,pending_after INT,revisions TEXT',
	'ocn_exchange_api_seen' => 'stream TEXT,entity INT,revision TEXT,PRIMARY KEY(stream,entity)',
	'ocn_exchange_api_write' => 'request_hash TEXT PRIMARY KEY,payload_hash TEXT,revision TEXT,created DATETIME'
];
foreach ($tables as $table => $schema) {
	if ($installed && str_starts_with($table, 'ocn_exchange_')) {
		$ddl = $db->query("SHOW CREATE TABLE oc_$table")->row['Create Table'];
		check(str_starts_with($ddl, 'CREATE TABLE '), 'installed schema');
		$db->query('CREATE TEMPORARY TABLE ' . substr($ddl, 13));
	} else {
		$db->query("CREATE TEMPORARY TABLE oc_$table ($schema)");
	}
}
$db->query('INSERT INTO oc_ocn_exchange_mutex VALUES (1)');
foreach (['products', 'orders', 'customers'] as $stream) {
	$db->query("INSERT INTO oc_ocn_exchange_api_sync VALUES ('$stream','',0,'',0,'[]')");
}
$db->query("INSERT INTO oc_product VALUES (1,'fixture',0,'1.0000',10,1,CURRENT_TIMESTAMP),(2,'private',0,'2.0000',0,1,CURRENT_TIMESTAMP)");
$db->query("INSERT INTO oc_product_to_store VALUES (1,0),(2,1)");
$db->query("INSERT INTO oc_order VALUES (1,0,5,1,'10','USD','1',CURRENT_TIMESTAMP),(2,1,6,1,'5','USD','1',CURRENT_TIMESTAMP)");
$db->query("INSERT INTO oc_customer VALUES (5,0,1,'A','B','a@example.invalid',1,''),(6,1,1,'X','Y','b@example.invalid',1,'')");
$config = new class {
	public array $flags = ['config_store_id' => 0, 'module_exchange_status' => 1];
	public function get(string $name): mixed { return $this->flags[$name] ?? ''; }
};
$cache = new class {
	public int $cleared = 0;
	public function delete(string $key): void { $this->cleared++; }
};
$service = new ApiService(new ApiStore($db), $config, $cache);
$token = bin2hex(random_bytes(32));
$headers = ['HTTPS' => '1','SERVER_PORT' => '443','HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'];
$call = static function (int $expected, string $resource = 'products', string $action = 'list', mixed $body = [], array $extra = [])
	use ($service, $token, $headers): array {
	$server = $extra + $headers + ['REQUEST_METHOD' => $action === 'list' ? 'GET' : 'POST'];
	[$status, $data] = $service->handle($server, compact('resource','action'), hash('sha256', $token),
		static fn() => is_string($body) ? $body : json_encode($body));
	check($status === $expected, "$resource/$action expected $expected got $status " . ($data['error'] ?? ''));
	return $data;
};
$call(404);
$prefix = 'module_ocn_exchange_api_';
$config->flags[$prefix . 'status'] = 1;
$config->flags['config_store_id'] = 1;
$call(404);
$config->flags['config_store_id'] = 0;
$call(401, extra: ['HTTP_AUTHORIZATION' => '']);
$call(401, extra: ['HTTP_AUTHORIZATION' => 'Bearer ' . bin2hex(random_bytes(32))]);
$call(403, extra: ['SERVER_PORT' => '80', 'HTTP_X_FORWARDED_PROTO' => 'https']);
$call(403);
$config->flags[$prefix . 'products_read'] = '1';
$call(403, 'customers');
$call(403, 'orders');
$call(403, 'products', 'update');
$call(413, 'products', 'changes', str_repeat(' ', 4097));
$call(400, 'products', 'changes', '{');
$call(415, 'products', 'changes', [], ['CONTENT_TYPE' => 'text/plain']);
$config->flags[$prefix . 'orders_read'] = 1;
check(count($call(200, 'orders')['items']) === 1, 'order scope');
$call(403, 'customers');
$config->flags[$prefix . 'customers_read'] = 1;
$customers = $call(200, 'customers')['items'];
check(count($customers) === 1 && !isset($customers[0]['password']), 'customer scope');
$call(403, 'customers', 'update');
$config->flags[$prefix . 'products_write'] = 1;
$list = $call(200)['items'];
check(count($list) === 1, 'product scope');
$changes = static fn(string $checkpoint) => $call(200, 'products', 'changes', compact('checkpoint'));
$start = $changes('');
$retry = $changes('');
check($start['items'] === $list && $retry['items'] === $list, 'lost response');
$call(409, 'products', 'changes', ['checkpoint' => $start['checkpoint']]);
$empty = $changes($retry['checkpoint']);
check(!$empty['items'], 'unchanged');
$patch = ['product_id' => 1, 'revision' => $list[0]['revision'], 'quantity' => 5, 'price' => '2.0000', 'confirm' => true];
$key = ['HTTP_IDEMPOTENCY_KEY' => bin2hex(random_bytes(16))];
$call(400, 'products', 'update', $patch);
foreach ([['quantity' => -1], ['price' => '1e5'], ['price' => null], ['confirm' => false], ['customer_id' => 1]] as $bad) {
	$call(422, 'products', 'update', $bad + $patch, $key);
}
$db->query('UPDATE oc_product SET quantity=9 WHERE product_id=1');
$call(409, 'products', 'update', $patch, $key);
$delta = $changes($empty['checkpoint']);
check(count($delta['items']) === 1 && $delta['items'][0]['quantity'] === 9, 'order without modified date');
$patch['revision'] = $delta['items'][0]['revision'];
$db->query('INSERT INTO oc_product_to_store VALUES (1,1)');
$call(409, 'products', 'update', $patch, $key);
$db->query('DELETE FROM oc_product_to_store WHERE product_id=1 AND store_id=1');
$db->query('INSERT INTO oc_product_option_value VALUES (1,1)');
$call(409, 'products', 'update', $patch, $key);
$db->query('DELETE FROM oc_product_option_value WHERE product_id=1');
if (!$installed) {
	$db->query("CREATE TEMP TRIGGER fail_receipt BEFORE INSERT ON oc_ocn_exchange_api_write
		BEGIN SELECT RAISE(ABORT,'receipt failure'); END");
	$error = $call(503, 'products', 'update', $patch, $key);
	check($error === ['error'=>'unavailable'] && $call(200)['items'][0]['quantity'] === 9, 'atomic rollback');
	$db->query('DROP TRIGGER fail_receipt');
}
$ok = $call(200, 'products', 'update', $patch, $key);
check(!$ok['replayed'] && $cache->cleared === 1 && $call(200)['items'][0]['quantity'] === 5, 'write');
$db->query('UPDATE oc_product SET quantity=4 WHERE product_id=1');
check($call(200, 'products', 'update', $patch, $key)['replayed'] && $call(200)['items'][0]['quantity'] === 4, 'safe replay');
$call(409, 'products', 'update', ['quantity' => 1] + $patch, $key);
$db->query('DELETE FROM oc_product_to_store WHERE product_id=1');
$removed = $changes($delta['checkpoint']);
check($removed['items'] === [['product_id'=>1, 'removed'=>true]], 'removed');
check(!$changes($removed['checkpoint'])['items'], 'removed acknowledged');
for ($i = 3; $i <= 104; $i++) {
	$db->query("INSERT INTO oc_product VALUES ($i,'sample',0,'1.0000',0,1,CURRENT_TIMESTAMP)");
	$db->query("INSERT INTO oc_product_to_store VALUES ($i,0)");
}
$page = $changes('reset');
check(count($page['items']) === 100 && $page['more'], 'first page');
$page = $changes($page['checkpoint']);
check(count($page['items']) === 2 && !$page['more'], 'last page');
$page = $changes($page['checkpoint']);
check(!$page['items'] && $page['more'], 'empty intermediate page');
echo "Exchange API checks OK\n";
