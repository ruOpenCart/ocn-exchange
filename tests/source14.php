<?php
declare(strict_types=1);

namespace OcnExchange;

use RuntimeException;

if (PHP_SAPI !== 'cli') {
	exit;
}

$source = __DIR__ . '/../ocn_exchange.ocmod';
if (in_array('--zip', $argv, true)) {
	$source = 'phar://' . str_replace('\\', '/', realpath(__DIR__ . '/../dist/ocn_exchange.ocmod.zip'));
}
require $source . '/system/library/source.php';

function expectError(callable $action, string $code): void {
	try {
		$action();
	} catch (RuntimeException $error) {
		if ($error->getMessage() === $code) {
			return;
		}
		throw $error;
	}
	throw new RuntimeException('Expected ' . $code);
}

// Deterministic DNS answers. No connections are made by these tests.
function dns_get_record(string $host, int $type): array {
	if ($host !== 'supplier.example.' || $type !== (DNS_A | DNS_AAAA)) {
		throw new RuntimeException('Unexpected DNS request');
	}
	return $GLOBALS['answers'];
}

$url = 'https://supplier.example/prices.csv';
$sftp = 'sftp://supplier.example:22/catalog/products.xlsx';
$pin = base64_encode(random_bytes(32));
Source::validate($url, '', '');
Source::validate('https://[2606:4700:4700::1111]:443/path/%D0%90%20prices.CSV', 'A_1', '');
Source::validate('https://93.184.216.34/a.xlsx', '', '');
Source::validate($sftp, 'SUPPLIER', $pin);
Source::validate($sftp, 'SUPPLIER', 'SHA256:' . rtrim($pin, '='));

foreach ([
	'127.0.0.1', '10.99.0.1', '169.254.169.254', '172.16.1.1', '172.31.255.254', '192.168.4.2',
	'100.64.0.1', '100.127.255.254', '168.63.129.16', '192.0.0.1', '192.0.2.1', '192.88.99.1',
	'198.18.0.1', '198.19.255.255', '198.51.100.1', '203.0.113.1', '224.0.0.1', '255.255.255.255',
	'0.0.0.0', '0177.0.0.1', '127.1', '0x7f000001', '2130706433', 'localhost', 'a.localhost',
	'metadata.google.internal', 'a.local', 'a.lan', '[::]', '[::1]', '[fe80::1]', '[fd12::2]',
	'[::ffff:127.0.0.1]', '[64:ff9b::7f00:1]', '[2001::1]', '[2001:db8::1]', '[2002:7f00:1::]',
	'[3fff::1]', '[ff01::2]'
] as $host) {
	expectError(fn() => Source::validate("https://$host/prices.csv", '', ''), 'source_blocked');
}

foreach ([
	'file:///etc/passwd', 'http://supplier.example/a.csv', 'ftp://supplier.example/a.csv',
	'https://supplier.example:22/p.csv', 'https://u:pw@supplier.example/p.csv', $url . '?key=private',
	$url . '#fragment', $url . "\n", 'https://supplier.example/path', 'https://supplier.example/data.php',
	'https://supplier.example/../p.csv', 'https://supplier.example/%2e%2E/p.csv', 'https://supplier.example/%00.csv',
	'https://supplier.example/p%0d%0a.csv', 'https://supplier.example/%5c.csv', 'https://supplier.example//p.csv',
	'https://supplier.example/%252e.csv', 'https://supplier.example/p%2Ffile.csv', 'https://supplier.example/a%FF.csv'
] as $bad) {
	expectError(fn() => Source::validate($bad, '', ''), 'source_invalid');
}
foreach (['', 'SHA256:', 'SHA256:' . $pin . '=', 'MD5:invalid', str_repeat('A', 42), str_repeat('B', 43)] as $bad) {
	expectError(fn() => Source::validate($sftp, 'SUPPLIER', $bad), 'source_invalid');
}
foreach (['A-1', '1ABC', 'xyz', str_repeat('A', 33), "AB\n"] as $bad) {
	expectError(fn() => Source::validate($url, $bad, ''), 'source_invalid');
}
expectError(fn() => Source::validate($sftp, '', $pin), 'source_invalid');
expectError(fn() => Source::validate($url, '', $pin), 'source_invalid');

$destination = sys_get_temp_dir() . '/ocnx-source-' . bin2hex(random_bytes(16));
if (function_exists('curl_version')) {
	$answers = [];
	expectError(fn() => Source::fetch($url, '', '', $destination), 'source_failed');
	foreach ([['ip' => '192.168.1.2'], ['ipv6' => '::ffff:192.168.1.2']] as $bad) {
		$answers = [['ip' => '93.184.216.34'], $bad];
		expectError(fn() => Source::fetch($url, '', '', $destination), 'source_blocked');
	}
	$answers = [['ip' => '93.184.216.34']];
	$resolve = new \ReflectionMethod(Source::class, 'resolve');
	if ($resolve->invoke(null, 'supplier.example', 443) !== [CURLOPT_RESOLVE => ['supplier.example:443:93.184.216.34']]) {
		throw new RuntimeException('DNS pin missing');
	}
	$answers = [['ipv6' => '2606:4700:4700::1111']];
	if ($resolve->invoke(null, 'supplier.example', 443) !== [CURLOPT_RESOLVE => ['supplier.example:443:[2606:4700:4700::1111]']]) {
		throw new RuntimeException('IPv6 pin missing');
	}
	$secret = 'TEST_' . strtoupper(bin2hex(random_bytes(6)));
	$key = 'OCN_EXCHANGE_' . $secret;
	putenv($key . '_USER=demo');
	putenv($key . '_PASSWORD=' . bin2hex(random_bytes(16)));
	putenv($key . '_ORIGIN=https://another.example');
	expectError(fn() => Source::fetch($url, $secret, '', $destination), 'source_auth');
	if (!defined('CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256')) {
		expectError(fn() => Source::fetch($sftp, $secret, $pin, $destination), 'source_support');
	}
	if (file_exists($destination)) {
		throw new RuntimeException('Unexpected output file');
	}
	file_put_contents($destination, 'keep');
	try {
		expectError(fn() => Source::fetch($url, '', '', $destination), 'source_failed');
		if (file_get_contents($destination) !== 'keep') {
			throw new RuntimeException('Existing file overwritten');
		}
	} finally {
		unlink($destination);
	}
} else {
	expectError(fn() => Source::fetch($url, '', '', $destination), 'source_support');
}
echo PHP_VERSION . " source validation, address policy and transport guards OK\n";
