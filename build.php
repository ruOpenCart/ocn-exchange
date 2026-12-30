<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
	exit;
}
$root = __DIR__ . '/ocn_exchange.ocmod/';
$dist = __DIR__ . '/dist';
$deps = 'system/library/exchange/deps/';
function metadata(string $path): array {
	return json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
}
$package = metadata($root . 'install.json');
$kit = metadata($root . 'system/library/kit/kit.json');
if ($package['code'] !== 'ocn_exchange' || $kit['package'] !== $package['code'] || !$kit['files']) {
	throw new RuntimeException('Invalid package');
}
if (($package['ocn']['release']['repository'] ?? '') !== 'ruOpenCart/ocn-exchange'
	|| ($package['ocn']['release']['asset'] ?? '') !== $package['code'] . '.ocmod.zip') {
	throw new RuntimeException('Invalid release source');
}
$files = ['install.json', 'system/library/kit/kit.json'];
foreach (['controller/module', 'model/module', 'language/ru-ru/module', 'language/en-gb/module'] as $dir) {
	$files[] = 'admin/' . $dir . '/exchange.php';
}
$files[] = 'admin/view/template/module/exchange.twig';
$files[] = 'admin/controller/export.php';
$files[] = 'admin/model/module/export_catalog.php';
$files[] = 'admin/model/module/export_job.php';
$files[] = 'admin/view/javascript/exchange.js';
$files[] = 'admin/controller/import.php';
$files[] = 'admin/model/module/import_job.php';
$files[] = 'admin/model/module/import_check.php';
$files[] = 'admin/view/javascript/import.js';
$files[] = 'admin/controller/operation.php';
$files[] = 'admin/model/module/operation.php';
$files[] = 'admin/model/module/change.php';
$files[] = 'admin/view/javascript/operations.js';
$files[] = 'admin/view/javascript/profiles.js';
$files[] = 'admin/controller/profile.php';
foreach (['admin/controller/flow_actions.php', 'admin/view/javascript/drawflow.min.js', 'admin/view/javascript/flow.js',
	'admin/view/stylesheet/drawflow.min.css', 'admin/view/stylesheet/flow.css', 'admin/view/template/module/flow.twig',
	'admin/model/module/flow_runner.php', 'admin/model/module/flow_store.php', 'admin/model/module/flow_schedule.php',
	'admin/model/module/flow_queue.php', 'admin/model/module/flow_queue_notify.php', 'admin/model/module/flow_catalog.php',
	'admin/model/module/api.php', 'catalog/controller/module/api.php', 'system/library/exchange/api.php', 'system/library/exchange/api_store.php',
	'system/library/exchange/flow_json.php', 'system/library/exchange/flow_images.php',
	'system/library/exchange/flow_blocks.php', 'system/library/exchange/flow_merge.php',
	'system/library/exchange/flow.php', 'system/library/licenses/drawflow.txt'] as $component) {
	$files[] = $component;
}
$files[] = 'admin/controller/schedule.php';
$files[] = 'admin/model/module/schedule.php';
$files[] = 'admin/model/module/schedule_apply.php';
$files[] = 'admin/model/module/schedule_policy.php';
$files[] = 'admin/view/javascript/schedule.js';
$files[] = 'system/schedule.php';
$files[] = 'system/library/source.php';
foreach (['ru-ru', 'en-gb'] as $locale) {
	$files[] = 'admin/language/' . $locale . '/module/flow.php';
	$files[] = 'admin/language/' . $locale . '/module/schedule.php';
	$files[] = 'admin/language/' . $locale . '/module/schedule_status.php';
}
foreach (['product_exchange', 'product_details', 'product_layers', 'stock_layers', 'offers', 'translations', 'detail_fields', 'supplier', 'supplier_price', 'category_exchange', 'profile', 'upgrade'] as $model) {
	$files[] = "admin/model/module/$model.php";
}
foreach (['ru-ru', 'en-gb'] as $language) {
	foreach (['import', 'import_check', 'operation', 'change', 'product_exchange', 'category_exchange', 'catalog_exchange', 'supplier'] as $name) {
		$files[] = "admin/language/$language/module/$name.php";
	}
}
foreach ($kit['files'] as $name => $hash) {
	if (hash('sha256', str_replace("\r\n", "\n", file_get_contents($root . $name))) !== $hash) {
		throw new RuntimeException("Kit mismatch: $name");
	}
	$files[] = $name;
}
foreach (['bootstrap', 'csv', 'xlsx', 'stream_writer', 'import_reader', 'xml_reader_table', 'xml_export'] as $file) {
	$files[] = "system/library/exchange/$file.php";
}
foreach ([$dist, $root . $deps] as $directory) {
	if (!is_dir($directory) && !mkdir($directory, 0755, true)) {
		throw new RuntimeException("Cannot create $directory");
	}
}

// Only these three single-namespace sources are shipped. No global Composer loader.
$vendors = ['simplexlsx' => ['SimpleXLSX', 'SimpleXLSXEx'], 'simplexlsxgen' => ['SimpleXLSXGen']];
$installed = array_column(metadata(__DIR__ . '/vendor/composer/installed.json')['packages'], null, 'name');
$locked = array_column(metadata(__DIR__ . '/composer.lock')['packages'], null, 'name');
foreach ($vendors as $vendor => $classes) {
	$id = 'shuchkin/' . $vendor;
	if (!isset($installed[$id], $locked[$id]) || $installed[$id]['source'] !== $locked[$id]['source']) {
		throw new RuntimeException("Run composer install for $id");
	}
	$source = __DIR__ . '/vendor/' . $id;
	$license = $deps . $vendor . '-license.md';
	if (!copy($source . '/license.md', $root . $license)) {
		throw new RuntimeException("Missing license: $id");
	}
	$files[] = $license;
	foreach ($classes as $class) {
		$name = $deps . $class . '.php';
		$content = str_replace('namespace Shuchkin;', 'namespace Ocn\Exchange\Deps;',
			file_get_contents("$source/src/$class.php"), $count);
		if ($count !== 1 || file_put_contents($root . $name, $content) !== strlen($content)) {
			throw new RuntimeException("Check namespace in $name");
		}
		$files[] = $name;
	}
}
foreach ($files as $name) {
	if (str_ends_with($name, '.php')) {
		// Reject broken translations and PHP sources before overwriting the previous ZIP.
		token_get_all(file_get_contents($root . $name), TOKEN_PARSE);
	}
}
$path = $dist . '/' . $package['ocn']['release']['asset'];
$zip = new ZipArchive();
if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
	throw new RuntimeException('Cannot create archive');
}
foreach ($files as $name) {
	if (!$zip->addFile($root . $name, $name) || !$zip->setMtimeName($name, 946684800)) {
		throw new RuntimeException("Cannot package $name");
	}
}
foreach (['LICENSE', 'LICENSE.ru.txt'] as $license) {
	$name = 'system/library/licenses/' . $license;
	if (!$zip->addFile(__DIR__ . '/' . $license, $name) || !$zip->setMtimeName($name, 946684800)) {
		throw new RuntimeException("Cannot package $license");
	}
}
if (!$zip->close()) {
	throw new RuntimeException('Cannot finalize archive');
}
echo $package['version'], ' / Kit ', $kit['version'], ' / ', filesize($path), ' bytes / SHA256 ', hash_file('sha256', $path), PHP_EOL;
