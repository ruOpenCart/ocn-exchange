<?php
declare(strict_types=1);

namespace Ocn\Exchange;

use DomainException;

/** A flat array of objects. Preserve decimal lexemes and reject duplicate (also escaped) keys. */
final class FlowJson {
	private const STRING = '"(?:[^"\\\\]++|\\\\.)*+"';
	private int $offset = 0;
	private string $data;

	private function token(string $pattern): string {
		if (!preg_match('~\G[ \r\n\t]*(' . $pattern . ')~', $this->data, $match, 0, $this->offset)) {
			throw new DomainException('error_import_structure');
		}
		$this->offset += strlen($match[0]);
		return $match[1];
	}

	private function string(string $token): string {
		$value = json_decode($token);
		if (!is_string($value)) {
			throw new DomainException('error_import_structure');
		}
		return $value;
	}

	public function rows(string $path): \Generator {
		$data = @file_get_contents($path, false, null, 0, 8388609);
		if ($data === false || strlen($data) > 8388608) {
			throw new DomainException('flow_limit');
		}
		$this->data = $data;
		$this->offset = str_starts_with($data, "\xef\xbb\xbf") ? 3 : 0;
		$this->token('\[');
		$columns = [];
		do {
			$this->token('\{');
			$row = [];
			do {
				$key = $this->string($this->token(self::STRING));
				if (isset($row[$key]) || count($row) >= 128 || trim($key) !== $key) {
					throw new DomainException('error_import_header');
				}
				$this->token(':');
				$v = $this->token(self::STRING . '|-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?|true|false|null');
				$row[$key] = match ($v) {
					'true'=>'1', 'false'=>'0', 'null'=>'',
					default=>$v[0] === '"' ? $this->string($v) : $v
				};
			} while ($this->token('[,}]') === ',');
			if (!$columns) {
				$columns = array_keys($row);
			} elseif (count($columns) !== count($row) || array_diff($columns, array_keys($row))) {
				throw new DomainException('error_import_structure');
			}
			$more = $this->token('[,\]]') === ',';
			if (!$more) {
				$this->token('\z');
			}
			yield $row;
		} while ($more);
	}
}
