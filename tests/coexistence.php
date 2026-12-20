<?php
declare(strict_types=1);

/**
 * Run twice in fresh PHP processes to exercise both class-loading orders.
 *   php tests/coexistence.php composer-first
 *   php tests/coexistence.php exchange-first
 * Optional second argument: a trusted local sibling OCN package ZIP with embedded Kit.
 * Optional third argument: vendor directory of a separate Composer installation.
 */
use Ocn\Exchange\Xlsx;
use Shuchkin\SimpleXLSX;
use Shuchkin\SimpleXLSXGen;

if (PHP_SAPI !== 'cli') {
	exit;
}

function verify(bool $ok, string $message): void {
	if (!$ok) {
		throw new RuntimeException($message);
	}
}

function packagePath(string $file): string {
	$path = realpath($file);
	verify($path !== false && is_file($path), 'Missing archive: ' . $file);
	return 'phar://' . str_replace('\\', '/', $path);
}

/** Load the packaged Kit itself, including its independent static Package::current() instance. */
function kit(string $root): array {
	$manifest = json_decode(file_get_contents($root . '/install.json'), true, flags: JSON_THROW_ON_ERROR);
	$dir = $root . '/system/library/kit';
	$lock = json_decode(file_get_contents($dir . '/kit.json'), true, flags: JSON_THROW_ON_ERROR);
	$code = $manifest['code'];
	verify($code === $lock['package'], 'Wrong embedded Kit');
	require_once $dir . '/package.php';
	$class = 'Opencart\\System\\Library\\Extension\\' . str_replace('_', '', ucwords($code, '_')) . '\\Kit\\Package';
	$package = $class::current();
	verify($package->code() === $code && $package->version() === $manifest['version'], 'Wrong package manifest');
	return [$class, $package, $code, $lock['version']];
}

function externalRead(string $path): array {
	$book = SimpleXLSX::parseData(file_get_contents($path));
	verify($book !== false, 'External XLSX parser failed');
	$values = $book->rowsEx()[0];
	return array_map(static fn($cell) => (string)$cell['value'], $values);
}

function exchangeRead(string $path): array {
	$rows = iterator_to_array((new Xlsx())->read($path));
	$book = \Ocn\Exchange\Deps\SimpleXLSX::parseData(file_get_contents($path));
	verify($book && $book->rowsEx()[0][0]['value'] === $rows[1][0], 'ZIP extended reader mismatch');
	return $rows[1];
}

$order = $argv[1] ?? '';
verify(in_array($order, ['composer-first', 'exchange-first'], true), 'Choose composer-first or exchange-first');
$root = dirname(__DIR__);
$exchange = packagePath($root . '/dist/ocn_exchange.ocmod.zip');
$sibling = $argv[2] ?? dirname($root) . '/slider/dist/ocn_slider.ocmod.zip';
$vendor = realpath($argv[3] ?? $root . '/vendor');
verify($vendor !== false && is_file($vendor . '/autoload.php'), 'Missing Composer vendor directory');
$vendorRow = ['000174', 'Внешняя таблица', '0'];
$exchangeRow = ['007045', 'Обмен & Excel', '42'];
$paths = $kits = [];
try {
	foreach ($order === 'composer-first' ? ['vendor', 'exchange'] : ['exchange', 'vendor'] as $source) {
		$path = tempnam($root . '/dist', 'ocnx');
		verify($path !== false, 'Cannot allocate fixture');
		$paths[$source] = $path;
		if ($source === 'vendor') {
			require $vendor . '/autoload.php';
			if (isset($argv[2]) || is_file($sibling)) {
				$kits[] = kit(packagePath($sibling));
			}
			$row = [SimpleXLSXGen::raw($vendorRow[0]), SimpleXLSXGen::raw($vendorRow[1]), 0];
			verify(SimpleXLSXGen::fromArray([$row])->saveAs($path), 'External XLSX writer failed');
			verify(externalRead($path) === $vendorRow, 'External round trip failed');
		} else {
			require $exchange . '/system/library/exchange/bootstrap.php';
			$kits[] = kit($exchange);
			(new Xlsx())->write($path, ['text', 'text', 'integer'], [$exchangeRow]);
			verify(exchangeRead($path) === $exchangeRow, 'ZIP round trip failed');
		}
		if (count($paths) === 1) {
			$other = $source === 'vendor' ? 'Ocn\\Exchange\\Deps\\' : 'Shuchkin\\';
			verify(!class_exists($other . 'SimpleXLSX', false) && !class_exists($other . 'SimpleXLSXGen', false),
				'Second library loaded too early');
		}
	}

	foreach (['SimpleXLSX', 'SimpleXLSXGen', 'SimpleXLSXEx'] as $name) {
		$external = (new ReflectionClass('Shuchkin\\' . $name))->getFileName();
		$bundled = (new ReflectionClass('Ocn\\Exchange\\Deps\\' . $name))->getFileName();
		verify(str_starts_with(str_replace('\\', '/', $external), str_replace('\\', '/', $vendor) . '/shuchkin/'),
			'Unexpected external source for ' . $name);
		verify(str_starts_with(str_replace('\\', '/', $bundled), $exchange . '/system/library/exchange/deps/'),
			'Unexpected ZIP source for ' . $name);
	}
	verify(externalRead($paths['exchange']) === $exchangeRow, 'External reader cannot read Exchange workbook');
	verify(exchangeRead($paths['vendor']) === $vendorRow, 'Exchange cannot read external workbook');
	echo 'PASS ', $order, ' XLSX cross-read, SimpleXLSX ', Composer\InstalledVersions::getPrettyVersion('shuchkin/simplexlsx'),
		', SimpleXLSXGen ', Composer\InstalledVersions::getPrettyVersion('shuchkin/simplexlsxgen'), PHP_EOL;

	foreach ($kits as [$class, $package, $code, $version]) {
		verify($class::current() === $package && $package->code() === $code, 'Shared Kit state');
	}
	if (count($kits) === 2) {
		verify($kits[0][1] !== $kits[1][1], 'Kit collision');
		echo 'PASS independent Kit instances ', $kits[0][2], ' ', $kits[0][3], ', ', $kits[1][2], ' ', $kits[1][3], PHP_EOL;
	} else {
		echo "SKIP second Kit (sibling ZIP unavailable)\n";
	}
} finally {
	foreach ($paths as $path) {
		unlink($path);
	}
}
