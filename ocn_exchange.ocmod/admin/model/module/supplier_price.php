<?php
declare(strict_types=1);

namespace Opencart\Admin\Model\Extension\OcnExchange\Module;

/** Supplier price in the store's base currency, rounded once to the requested increment. */
final class SupplierPrice {
	private const SCALE = 10000;
	private const MAX_PRICE = 999999999999999;

	public static function validate(string $markup, string $step, string $rounding): void {
		self::rule($markup, $step, $rounding);
	}

	public static function calculate(string $price, string $markup, string $step, string $rounding): string {
		[$factor, $increment] = self::rule($markup, $step, $rounding);
		$units = self::scaled($price, 4, 11);

		// Multiplying all 15 digits by the factor could overflow even a 64-bit integer.
		// Keep the fraction of a 0.0001 unit until the final rounding decision.
		$tail = ($units % self::SCALE) * $factor;
		$amount = intdiv($units, self::SCALE) * $factor + intdiv($tail, self::SCALE);
		$remainder = ($amount % $increment) * self::SCALE + $tail % self::SCALE;
		$result = $amount - $amount % $increment;
		if (($rounding === 'up' && $remainder > 0)
			|| ($rounding === 'nearest' && 2 * $remainder >= $increment * self::SCALE)) {
			$result += $increment;
		}
		if ($result > self::MAX_PRICE) {
			throw new \DomainException('supplier_price_invalid');
		}
		return intdiv($result, self::SCALE) . '.' . str_pad((string)($result % self::SCALE), 4, '0', STR_PAD_LEFT);
	}

	private static function rule(string $markup, string $step, string $rounding): array {
		if (PHP_INT_SIZE < 8 || !in_array($rounding, ['nearest', 'up', 'down'], true)) {
			throw new \DomainException('supplier_price_invalid');
		}
		$rate = self::scaled($markup, 2, 4);
		$increment = self::scaled($step, 4, 6);
		if ($rate > 100000 || $increment < 1 || $increment > 100000 * self::SCALE) {
			throw new \DomainException('supplier_price_invalid');
		}
		return [self::SCALE + $rate, $increment];
	}

	private static function scaled(string $value, int $digits, int $maxWhole): int {
		if (!preg_match('/^([0-9]+)(?:\.([0-9]+))?$/D', $value, $parts)
			|| strlen($parts[1]) > $maxWhole || strlen($parts[2] ?? '') > $digits) {
			throw new \DomainException('supplier_price_invalid');
		}
		return (int)($parts[1] . str_pad($parts[2] ?? '', $digits, '0'));
	}
}
