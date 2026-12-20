<?php
declare(strict_types=1);

use Ocn\Exchange\Csv;
use Ocn\Exchange\Table;
use Ocn\Exchange\Xlsx;

if (PHP_SAPI !== 'cli') {
	exit;
}

$package = __DIR__ . '/../ocn_exchange.ocmod';
if (in_array('--zip', $argv, true)) {
	$package = 'phar://' . realpath(__DIR__ . '/../dist/ocn_exchange.ocmod.zip');
	$package = str_replace('\\', '/', $package);
	// Simulate an unrelated extension that already loaded both libraries.
	class_alias(OtherExtensionLibrary::class, 'Shuchkin\SimpleXLSX');
	class_alias(OtherExtensionLibrary::class, 'Shuchkin\SimpleXLSXGen');
}
final class OtherExtensionLibrary {}
require $package . '/system/library/exchange/bootstrap.php';

function check(bool $ok, string $message): void {
	if (!$ok) {
		throw new RuntimeException($message);
	}
}

// Accept 1290 and 1290.0000 as equal without rounding or converting to float.
function decimalValue(string $value): string {
	check((bool)preg_match('/^[0-9]+(?:\.[0-9]+)?$/D', $value), "Invalid decimal: $value");
	return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
}

function inspectSheet(string $path, array $types, array $rows): void {
	$zip = new ZipArchive();
	check($zip->open($path) === true, 'Cannot open XLSX');
	try {
		$doc = new DOMDocument();
		check($doc->loadXML($zip->getFromName('xl/worksheets/sheet1.xml'), LIBXML_NONET), 'Invalid sheet XML');
	} finally {
		$zip->close();
	}

	check(!$doc->getElementsByTagName('f')->length, 'Text became a formula');
	check(!$doc->getElementsByTagName('hyperlink')->length, 'Text became a hyperlink');
	$cells = [];
	foreach ($doc->getElementsByTagName('c') as $cell) {
		$cells[$cell->getAttribute('r')] = $cell->getAttribute('t');
	}

	foreach ($rows as $i => $row) {
		foreach ($row as $j => $value) {
			if ($value === '') {
				continue;
			}
			$ref = chr(65 + $j) . ($i + 1);
			$allowed = $types[$j] === 'text' ? ['s', 'inlineStr'] : ['', 'n'];
			check(in_array($cells[$ref] ?? null, $allowed, true), "Unexpected XLSX cell type at $ref");
		}
	}
}

function compareRows(Table $reader, string $path, array $types, array $expected): void {
	$count = 0;
	foreach ($reader->read($path) as $number => $actual) {
		check($number === $count + 1 && isset($expected[$count]), "Unexpected row $number");
		check(array_is_list($actual) && count($actual) === count($types), "Column mismatch at $number");
		foreach ($expected[$count] as $j => $value) {
			$got = $actual[$j];
			check(is_string($got), "Expected string at $number/$j");
			if ($types[$j] === 'decimal' && $value !== '') {
				$got = decimalValue($got);
				$value = decimalValue($value);
			}
			check($got === $value, "Mismatch at $number/$j: expected [$value], got [$got]");
		}
		$count++;
	}
	check($count === count($expected), "Read only $count rows");
}

$types = ['integer', 'text', 'text', 'decimal', 'integer', 'text'];
$rows = [
	['1', '000000123456789012345678', "Товар; \"A\", B\nвторая строка", '1290.0000', '0', ''],
	['2', '000', '0', '0.0000', '12', '2026-01-02'],
	['3', '1E10', '', '0.0001', '', 'https://example.invalid/'],
	['4', '01-02', '<b>Текст</b> & <f>1+1</f>', '99999999999.9999', '1', ' A & B '],
	['5', '001', '<a href="https://example.invalid/">URL</a>', '', '2', "A\tB"],
	['6', '=1+1', '+123', '12.3456', '3', '-123'],
	['7', '@SUM(A1)', 'Артикул', '5.0000', '4', 'строка\\'],
	['8', '  =1+1', "\tТекст", '101.0010', '5', 'Обычный текст']
];
$csvRows = $rows;
foreach ([[5, 1], [5, 2], [5, 5], [6, 1], [7, 1], [7, 2]] as [$i, $j]) {
	$csvRows[$i][$j] = "'" . $rows[$i][$j];
}

$path = tempnam(__DIR__ . '/../dist', 'ocn');
check($path !== false, 'Cannot create temporary file');
try {
	foreach ([new Csv(), new Xlsx()] as $writer) {
		foreach ([['decimal', '0.00001'], ['decimal', '100000000000'], ['integer', '-1'], ['integer', '2147483648'], ['integer', '1.5']] as [$type, $bad]) {
			try {
				$writer->write($path, [$type], [[$bad]]);
				throw new RuntimeException("Accepted invalid $type: $bad");
			} catch (InvalidArgumentException) {
				// Expected rejection.
			}
		}
	}

	foreach ([';', ',', "\t"] as $delimiter) {
		(new Csv($delimiter))->write($path, $types, $rows);
		check(file_get_contents($path, false, null, 0, 3) === "\xEF\xBB\xBF", 'Missing UTF-8 BOM');
		compareRows(new Csv($delimiter), $path, $types, $csvRows);
		echo 'PASS CSV UTF-8 ', json_encode($delimiter), PHP_EOL;
	}

	(new Csv(',', 'UTF-8', ','))->write($path, ['decimal', 'text'], [['12.3400', '12.3400']]);
	compareRows(new Csv(','), $path, ['text', 'text'], [['12,3400', '12.3400']]);
	echo "PASS CSV decimal comma\n";

	// Independent fixture from a supplier, no BOM.
	file_put_contents($path, iconv('UTF-8', 'Windows-1251', "1;0001;Товар;12.3456;0;Код\r\n"));
	compareRows(new Csv(';', 'Windows-1251'), $path, $types, [['1', '0001', 'Товар', '12.3456', '0', 'Код']]);
	echo "PASS CSV Windows-1251\n";

	(new Xlsx())->write($path, $types, $rows);
	inspectSheet($path, $types, $rows);
	compareRows(new Xlsx(), $path, $types, $rows);
	echo "PASS XLSX\n";
	$fixture = $path . '.xlsx';
	check(copy($path, $fixture), 'Cannot copy fixture');
	$zip = new ZipArchive();
	check($zip->open($fixture) === true, 'Cannot edit fixture');
	$sheet = 'xl/worksheets/sheet1.xml';
	$xml = str_replace('<v>1290.0000</v>', '<f>1+1</f><v>2</v>', $zip->getFromName($sheet), $n);
	check($n === 1 && $zip->addFromString($sheet, $xml) && $zip->close(), 'Invalid formula fixture');
	try {
		iterator_to_array((new Xlsx())->read($fixture));
		throw new RuntimeException('Formula accepted');
	} catch (RuntimeException $error) {
		check($error->getMessage() === 'Formula or error cell', $error->getMessage());
	}
	echo "PASS formula rejection\n";
} finally {
	if (isset($fixture) && is_file($fixture)) {
		unlink($fixture);
	}
	if (is_file($path)) {
		unlink($path);
	}
}
