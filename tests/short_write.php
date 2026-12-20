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
	$package = 'phar://' . str_replace('\\', '/', realpath(__DIR__ . '/../dist/ocn_exchange.ocmod.zip'));
}
require $package . '/system/library/exchange/bootstrap.php';

/** In-memory destination that accepts a prefix, then reports zero bytes written. */
final class QuotaStream {
	public $context;
	public static int $limit;
	public static string $bytes;

	public function stream_open($path, $mode, $options, &$opened_path): bool {
		self::$bytes = '';
		return true;
	}

	public function stream_write(string $buffer): int {
		$length = min(strlen($buffer), self::$limit - strlen(self::$bytes));
		self::$bytes .= substr($buffer, 0, $length);
		return $length;
	}

	public function stream_tell(): int {
		return strlen(self::$bytes);
	}

	public function stream_flush(): bool {
		return true;
	}
}

function testQuota(Table $writer, string $format, string $signature, array $limits): void {
	$write = static function (int $limit) use ($writer, $format): void {
		QuotaStream::$limit = $limit;
		$writer->write('quota://test.' . $format, ['text', 'decimal'], [[str_repeat('A', 1000), '19.9000']], ['SKU', 'Price']);
	};

	$write(PHP_INT_MAX);
	if (!str_starts_with(QuotaStream::$bytes, $signature) || strlen(QuotaStream::$bytes) <= max($limits)) {
		throw new RuntimeException("Invalid control output for $format");
	}
	foreach ($limits as $limit) {
		try {
			// file_put_contents emits a warning for a short write in addition to its return value.
			// Verify the writer raises its own exception even when PHP warnings are suppressed.
			@$write($limit);
		} catch (RuntimeException $error) {
			if (strlen(QuotaStream::$bytes) !== $limit) {
				throw new RuntimeException("$format failed before reaching quota $limit", 0, $error);
			}
			echo "PASS $format rejected partial output at $limit bytes\n";
			continue;
		}
		throw new RuntimeException("$format accepted truncated output at $limit bytes");
	}
}

if (!stream_wrapper_register('quota', QuotaStream::class)) {
	throw new RuntimeException('Cannot register quota test stream');
}
try {
	testQuota(new Xlsx(), 'xlsx', "PK\x03\x04", [256]);
	// Fail in the BOM, the header and a data record, respectively.
	testQuota(new Csv(), 'csv', "\xEF\xBB\xBF", [2, 5, 256]);
} finally {
	stream_wrapper_unregister('quota');
}
