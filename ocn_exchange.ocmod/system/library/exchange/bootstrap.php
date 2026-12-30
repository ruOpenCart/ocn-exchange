<?php
declare(strict_types=1);

namespace Ocn\Exchange;

if (PHP_VERSION_ID < 80100) {
	throw new \RuntimeException('PHP 8.1+ required');
}

interface Table {
	/** @param list<string> $types @param iterable<list<string>> $rows */
	public function write(string $path, array $types, iterable $rows): void;

	/** @return \Generator<int,list<string>> One-based record numbers. */
	public function read(string $path): \Generator;
}

function checkedRows(array $types, iterable $rows): \Generator {
	foreach ($rows as $row) {
		if (!array_is_list($row) || count($row) !== count($types)) {
			throw new \InvalidArgumentException('Unexpected column count');
		}
		foreach ($row as $i => $value) {
			$valid = match ($types[$i]) {
				'text' => mb_check_encoding($value, 'UTF-8'),
				'decimal' => preg_match('/^(0|[1-9]\d{0,10})(\.\d{1,4})?$/D', $value),
				'integer' => preg_match('/^(0|[1-9]\d{0,9})$/D', $value) && $value <= 2147483647,
				'stock' => preg_match('/^-?(0|[1-9]\d{0,9})$/D', $value) && $value >= -2147483648 && $value <= 2147483647,
				default => throw new \InvalidArgumentException('Unknown type')
			};
			if (!$valid && $value !== '') {
				throw new \InvalidArgumentException("Invalid value in column $i");
			}
		}
		yield $row;
	}
}

require_once __DIR__ . '/csv.php';
require_once __DIR__ . '/xlsx.php';
require_once __DIR__ . '/stream_writer.php';
