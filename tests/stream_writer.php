<?php
declare(strict_types=1);

use Ocn\Exchange\ImportReader;
use Ocn\Exchange\StreamWriter;

if (PHP_SAPI !== 'cli') {
	exit;
}

$package = __DIR__ . '/../ocn_exchange.ocmod';
if (in_array('--zip', $argv, true)) {
	$package = 'phar://' . str_replace('\\', '/', realpath(__DIR__ . '/../dist/ocn_exchange.ocmod.zip'));
}
$library = $package . '/system/library/exchange';
require_once $library . '/bootstrap.php';
require_once $library . '/stream_writer.php';
require_once $library . '/import_reader.php';

function verify(bool $result, string $message): void {
	if (!$result) {
		throw new RuntimeException($message);
	}
}

final class PartialOutput {
	public $context;
	public static int $bytes = 0;

	public function stream_open($path, $mode, $options, &$opened_path): bool {
		return true;
	}

	public function stream_write(string $buffer): int {
		$size = min(100 - self::$bytes, strlen($buffer));
		self::$bytes += $size;
		return $size;
	}

	public function stream_flush(): bool {
		return true;
	}
}

$dir = __DIR__ . '/ocn-stream-' . bin2hex(random_bytes(8));
verify(mkdir($dir, 0700), 'Temporary directory');
$path = $dir . '/book.xlsx';
$writer = new StreamWriter($dir);
$header = ['ID', 'SKU', 'Цена', 'Остаток', 'Название'];
$types = ['integer', 'text', 'decimal', 'stock', 'text'];
$rows = [['1', '001', '99999999999.9999', '-8', " <A> & B\n "], ['2', '=1+1', '0.0000', '', '']];
$sheet = ['name' => 'Товары & цены', 'types' => $types, 'rows' => $rows, 'header' => $header];
verify(stream_wrapper_register('partialxlsx', PartialOutput::class), 'Register test stream');
try {
	$writer->writeSheets($path, [$sheet, ['name' => 'Шаблон', 'types' => [], 'header' => range('A', 'Z') + [26 => 'AA'], 'rows' => []]]);
	$reader = new ImportReader($path, 'xlsx');
	verify($reader->sheets() === ['Товары & цены', 'Шаблон'], 'Sheet names');
	verify(iterator_to_array($reader->rows(0), false) === [$header, ...$rows], 'Typed round trip');
	$zip = new ZipArchive();
	verify($zip->open($path) === true, 'Open completed ZIP');
	try {
		$xml = $zip->getFromName('xl/worksheets/sheet1.xml');
		foreach (['state="frozen"', 'autoFilter ref="A1:E3"', 'customWidth="1"', 'r="A1" s="1"', 'r="C2" s="3"'] as $expected) {
			verify(str_contains($xml, $expected), $expected);
		}
		verify(str_contains($zip->getFromName('xl/worksheets/sheet2.xml'), 'ref="A1:AA1"'), 'Wide header');
		verify(str_contains($zip->getFromName('xl/styles.xml'), 'formatCode="0.0000"'), 'Decimal style');
	} finally {
		$zip->close();
	}
	unlink($path);
	verify(count(scandir($dir)) === 2, 'Clean success');
	foreach ([[$sheet, $sheet], [array_replace($sheet, ['rows' => [['1']]])], [array_replace($sheet, ['name' => 'bad/name'])]] as $bad) {
		try {
			$writer->writeSheets($path, $bad);
			throw new RuntimeException('Invalid sheet accepted');
		} catch (InvalidArgumentException $e) {
			verify(count(scandir($dir)) === 2, 'Clean validation failure');
		}
	}
	try {
		@$writer->write('partialxlsx://output', $types, $rows, $header);
		throw new LogicException('Accepted short write');
	} catch (RuntimeException $e) {
		verify(PartialOutput::$bytes === 100 && $e->getMessage() === 'Incomplete XLSX write', 'Detect partial output');
		verify(count(scandir($dir)) === 2, 'Clean short write');
	}
	$many = static function (): Generator {
		for ($i = 1; $i <= 30000; $i++) {
			yield [(string)$i, str_repeat('X', 512)];
		}
	};
	$writer->write($path, ['integer', 'text'], $many());
	verify($zip->open($path) === true, 'Open streamed ZIP');
	try {
		verify($zip->statName('xl/worksheets/sheet1.xml')['size'] > 15000000, 'Large streamed sheet');
	} finally {
		$zip->close();
	}
	echo 'PASS XLSX round trip, styles, validation, short write, cleanup, 30000 rows, peak ' . memory_get_peak_usage(true) . " bytes\n";
} finally {
	stream_wrapper_unregister('partialxlsx');
	if (is_file($path)) {
		unlink($path);
	}
	verify(rmdir($dir), 'No temporary files retained');
}
