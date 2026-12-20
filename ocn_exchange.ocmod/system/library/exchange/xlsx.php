<?php
declare(strict_types=1);

namespace Ocn\Exchange;

use Ocn\Exchange\Deps\SimpleXLSX;
use Ocn\Exchange\Deps\SimpleXLSXGen;

// Reading is restricted to trusted test fixtures. No upload endpoint.
final class Xlsx implements Table {
	public function write(string $path, array $types, iterable $rows, array $header = []): void {
		require_once __DIR__ . '/deps/SimpleXLSXGen.php';
		$data = $header ? [array_map([SimpleXLSXGen::class, 'raw'], $header)] : [];
		foreach (checkedRows($types, $rows) as $row) {
			foreach ($row as $i => $value) {
				if ($value !== '') {
					$row[$i] = match ($types[$i]) {
						'text' => SimpleXLSXGen::raw($value),
						'decimal' => '<style nf="0.0000">' . $value . '</style>',
						'integer', 'stock' => $value
					};
				}
			}
			$data[] = $row;
		}
		if (!SimpleXLSXGen::fromArray($data)->saveAs($path)) {
			throw new \RuntimeException('Cannot write XLSX');
		}
	}

	public function read(string $path): \Generator {
		require_once __DIR__ . '/deps/SimpleXLSX.php';
		$data = file_get_contents($path);
		if ($data === false || $data === '') {
			throw new \RuntimeException('Cannot read XLSX');
		}
		$book = new class($data, true) extends SimpleXLSX {
			public function value($cell) {
				if (isset($cell->f) || (string)$cell['t'] === 'e') {
					throw new \RuntimeException('Formula or error cell');
				}
				// Keep the original decimal representation instead of casting to float.
				if (in_array((string)$cell['t'], ['', 'n'], true)) {
					return (string)$cell->v;
				}
				return parent::value($cell);
			}
		};
		unset($data);
		if (!$book->success() || $book->sheetsCount() !== 1) {
			throw new \RuntimeException('Expected a single worksheet');
		}
		$n = 0;
		foreach ($book->readRows() as $row) {
			yield ++$n => array_map('strval', $row);
		}
	}
}
