<?php
declare(strict_types=1);

use Ocn\Exchange\Csv;
use Ocn\Exchange\Xlsx;

if (PHP_SAPI !== 'cli') {
	exit;
}

if ($argc !== 4 || !in_array($argv[1], ['csv', 'xlsx'], true)
	|| !filter_var($argv[2], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1048576]])
	|| !filter_var($argv[3], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 16384]])) {
	fwrite(STDERR, "Usage: php tests/bench.php csv|xlsx rows columns\n");
	exit(2);
}

require __DIR__ . '/../ocn_exchange.ocmod/system/library/exchange/bootstrap.php';

function sampleRows(int $rows, int $columns): Generator {
	for ($i = 1; $i <= $rows; $i++) {
		$row = [];

		for ($j = 0; $j < $columns; $j += 6) {
			$group = intdiv($j, 6);
			array_push($row, (string)$i, sprintf('%010d', $i), "M-$group-$i", "Товар $i, серия $group",
				sprintf('%d.%04d', $i, $i % 10000), (string)($i % 100));
		}

		yield array_slice($row, 0, $columns);
	}
}

function elapsedMs(int $start): float {
	return round((hrtime(true) - $start) / 1e6, 3);
}

$format = $argv[1];
$rows = (int)$argv[2];
$columns = (int)$argv[3];
$types = [];

for ($j = 0; $j < $columns; $j++) {
	$types[] = ['integer', 'text', 'text', 'text', 'decimal', 'integer'][$j % 6];
}

$path = tempnam(sys_get_temp_dir(), 'ocn');
if ($path === false) {
	throw new RuntimeException('Cannot create temporary file');
}

// Keep the write result even if the reader hits memory_limit.
$phase = 'write';
$result = [
	'php' => PHP_VERSION,
	'memory_limit' => ini_get('memory_limit'),
	'format' => $format,
	'rows' => $rows,
	'columns' => $columns,
	'separate_peaks' => function_exists('memory_reset_peak_usage')
];
$reserve = str_repeat(' ', 65536);
register_shutdown_function(static function () use ($path, &$phase, &$result, &$reserve): void {
	$reserve = null;
	$result['status'] = $phase === 'done' ? 'ok' : $phase . '_failed';
	echo json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;
	if (is_file($path)) {
		unlink($path);
	}
});

if ($result['separate_peaks']) {
	memory_reset_peak_usage();
}

$start = hrtime(true);
$writer = $format === 'csv' ? new Csv() : new Xlsx();
$writer->write($path, $types, sampleRows($rows, $columns));
$result['write_ms'] = elapsedMs($start);
$result['write_peak_bytes'] = memory_get_peak_usage(true);
clearstatcache(true, $path);
$result['file_bytes'] = filesize($path);
unset($writer);
gc_collect_cycles();

$phase = 'read';
if ($result['separate_peaks']) {
	memory_reset_peak_usage();
}

$start = hrtime(true);
$reader = $format === 'csv' ? new Csv() : new Xlsx();
$count = 0;
foreach ($reader->read($path) as $number => $row) {
	$count++;
	if ($count === min(20, $rows)) {
		$result['preview_ms'] = elapsedMs($start);
	}
	if ($number !== $count || count($row) !== $columns || $row[0] !== (string)$count) {
		throw new RuntimeException("Unexpected data at row $count");
	}
}

$result['read_ms'] = elapsedMs($start);
// PHP 8.1 can only report the peak for the entire process.
$result[$result['separate_peaks'] ? 'read_peak_bytes' : 'process_peak_bytes'] = memory_get_peak_usage(true);
if ($count !== $rows) {
	throw new RuntimeException("Expected $rows rows, got $count");
}
$phase = 'done';
