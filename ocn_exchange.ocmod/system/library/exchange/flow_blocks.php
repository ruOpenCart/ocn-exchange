<?php
declare(strict_types=1);

namespace Ocn\Exchange;

use DomainException;

final class FlowBlocks {
	private static array $blocks = [];

	public static function register(string $id, string $ru, string $en, callable $handler): void {
		if (!preg_match('/^[a-z][a-z0-9_]{1,62}$/D', $id) || isset(self::$blocks[$id])) throw new DomainException('flow_duplicate');
		self::$blocks[$id] = [$ru, $en, $handler];
	}

	public static function labels(string $language): array {
		return array_map(static fn($item) => $item[$language === 'ru-ru' ? 0 : 1], self::$blocks);
	}

	public static function handler(string $id): callable {
		return self::$blocks[$id][2] ?? throw new DomainException('flow_plugin');
	}
}

FlowBlocks::register('ocn_spaces', 'Убрать лишние пробелы', 'Normalize whitespace', static function(array $row, string $field): array {
	$row[$field] = trim(preg_replace('/\s+/u', ' ', (string)($row[$field] ?? throw new DomainException('flow_field'))));
	return $row;
});
