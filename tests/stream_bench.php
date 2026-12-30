<?php
declare(strict_types=1);

use Ocn\Exchange\ImportReader;
use Ocn\Exchange\StreamWriter;

require_once __DIR__ . '/../ocn_exchange.ocmod/system/library/exchange/bootstrap.php';
require_once __DIR__ . '/../ocn_exchange.ocmod/system/library/exchange/import_reader.php';

function product(int $i): array {
	return [(string)$i, '0000' . $i, 'M-' . $i, 'Товар ' . $i, '123.4501', (string)($i % 29), '1', str_repeat('a', 32)];
}

foreach ([10000, 50000, 100000] as $count) {
	$path = tempnam(__DIR__, 'ocnx');
	try {
		$rows = static function () use ($count): Generator {
			for ($i = 1; $i <= $count; $i++) {
				yield product($i);
			}
		};
		$start = microtime(true);
		(new StreamWriter(__DIR__))->write($path,
			['integer', 'text', 'text', 'text', 'decimal', 'stock', 'integer', 'text'], $rows(),
			['ID', 'SKU', 'Model', 'Name', 'Price', 'Quantity', 'Status', 'Export']);
		$read = microtime(true);
		$book = new ImportReader($path, 'xlsx');
		$seen = 0;
		foreach ($book->rows(0) as $line => $row) {
			if ($line > 1 && $row !== product(++$seen)) {
				throw new RuntimeException("Mismatch at $line");
			}
		}
		if ($seen !== $count) {
			throw new RuntimeException('Missing rows');
		}
		printf("%d rows %d bytes write %.3fs read+verify %.3fs peak %.1f MiB\n", $seen, filesize($path),
			$read - $start, microtime(true) - $read, memory_get_peak_usage(true) / 1048576);
		unset($book);
	} finally {
		unlink($path);
	}
}
