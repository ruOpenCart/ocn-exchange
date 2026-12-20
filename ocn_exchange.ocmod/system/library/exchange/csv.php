<?php
declare(strict_types=1);

namespace Ocn\Exchange;

final class Csv implements Table {
	public function __construct(private string $delimiter = ';', private string $encoding = 'UTF-8', private string $decimal = '.') {
		if (!in_array($delimiter, [';', ',', "\t"], true) || !in_array($encoding, ['UTF-8', 'Windows-1251'], true)
			|| !in_array($decimal, ['.', ','], true)) {
			throw new \InvalidArgumentException('Invalid CSV options');
		}
	}

	public function write(string $path, array $types, iterable $rows, array $header = []): void {
		$file = fopen($path, 'wb');
		if (!$file) {
			throw new \RuntimeException('Cannot create CSV');
		}
		try {
			if (fwrite($file, "\xEF\xBB\xBF") !== 3) {
				throw new \RuntimeException('Cannot write BOM');
			}
			if ($header && fputcsv($file, $header, $this->delimiter, '"', '', "\r\n") === false) {
				throw new \RuntimeException('Cannot write CSV header');
			}
			foreach (checkedRows($types, $rows) as $row) {
				foreach ($row as $i => $value) {
					if ($types[$i] === 'text' && preg_match('/^(?:[\t\r\n]|\s*[=+@-])/u', $value)) {
						$row[$i] = "'" . $value;
					} elseif ($types[$i] === 'decimal') {
						$row[$i] = str_replace('.', $this->decimal, $value);
					}
				}
				if (fputcsv($file, $row, $this->delimiter, '"', '', "\r\n") === false) {
					throw new \RuntimeException('Cannot write CSV');
				}
			}
		} finally {
			fclose($file);
		}
	}

	public function read(string $path): \Generator {
		$file = fopen($path, 'rb');
		if (!$file) {
			throw new \RuntimeException('Cannot open CSV');
		}
		try {
			if (fread($file, 3) !== "\xEF\xBB\xBF") {
				rewind($file);
			}
			$n = 0;
			while (($row = fgetcsv($file, 0, $this->delimiter, '"', '')) !== false) {
				foreach ($row as $i => $value) {
					$value ??= '';
					if ($this->encoding !== 'UTF-8') {
						$value = iconv($this->encoding, 'UTF-8', $value);
					}
					if ($value === false || !mb_check_encoding($value, 'UTF-8')) {
						throw new \RuntimeException('Invalid CSV encoding');
					}
					$row[$i] = $value;
				}
				yield ++$n => $row;
			}
			if (!feof($file)) {
				throw new \RuntimeException('CSV read failed');
			}
		} finally {
			fclose($file);
		}
	}
}
