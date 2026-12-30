<?php
use Opencart\System\Engine;
use Opencart\System\Library;
use Opencart\Admin\Model\Extension\OcnExchange\Module\Schedule;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

ini_set('display_errors', '0');
try {
	$queued = ($argv[1] ?? '') === '--queue';
	if ($argc > 2 || ($argc === 2 && !$queued && !preg_match('/^--run=([a-f0-9]{32})$/D', $argv[1], $match))) {
		throw new InvalidArgumentException();
	}
	require dirname(__DIR__, 3) . '/config.php';
	require_once DIR_SYSTEM . 'startup.php';
	$autoloader = new Engine\Autoloader();
	$autoloader->register('Opencart\\System', DIR_SYSTEM);
	$autoloader->register('Opencart\Admin\Model\Extension\OcnExchange', __DIR__ . '/../admin/model/');
	$registry = new Engine\Registry();
	$registry->set('autoloader', $autoloader);
	$config = new Engine\Config();
	$registry->set('config', $config);
	$config->set('application', 'Admin');
	$db = new Library\DB(DB_DRIVER, DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, DB_PORT,
		defined('DB_SSL_KEY') ? DB_SSL_KEY : '', defined('DB_SSL_CERT') ? DB_SSL_CERT : '', defined('DB_SSL_CA') ? DB_SSL_CA : '');
	$registry->set('db', $db);
	foreach ($db->query('SELECT * FROM ' . DB_PREFIX . "setting WHERE store_id=0 AND code IN ('config','module_exchange')")->rows as $setting) {
		$config->set($setting['key'], $setting['serialized'] ? json_decode($setting['value'], true) : $setting['value']);
	}
	if (!$config->get('module_exchange_status') || $config->get('config_maintenance')) exit(0);
	$registry->set('event', new Engine\Event($registry));
	$registry->set('log', new Library\Log('ocn_exchange.log'));
	$registry->set('cache', new Library\Cache(defined('CACHE_ENGINE') ? CACHE_ENGINE : 'file', 3600));
	$registry->set('factory', new Engine\Factory($registry));
	$registry->set('load', new Engine\Loader($registry));
	$language = new Library\Language($config->get('config_language_admin') ?: 'en-gb');
	$language->addPath('extension/ocn_exchange', __DIR__ . '/../admin/language/');
	foreach (['exchange','catalog_exchange','supplier','schedule_status'] as $name) {
		$language->load('extension/ocn_exchange/module/' . $name);
	}
	$registry->set('language', $language);
	exit((new Schedule($registry))->worker($match[1] ?? '', $queued));
} catch (Throwable $e) {
	$busy = $e->getMessage() === 'task_busy';
	fwrite(STDERR, $busy ? "task_busy\n" : "task_failed\n");
	exit($busy ? 2 : 1);
}
