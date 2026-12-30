<?php
namespace Opencart\Admin\Model\Extension\OcnExchange\Module;

/** Automatic runs are limited to one Operation batch. Check the entire journal, not the preview sample. */
final class SchedulePolicy {
	public const PERMISSIONS = [
		'access'=>['extension/ocn_exchange/module/exchange','extension/ocn_exchange/import','extension/ocn_exchange/profile',
			'extension/ocn_exchange/schedule','catalog/product'],
		'modify'=>['extension/ocn_exchange/import','extension/ocn_exchange/schedule']
	];

	public static function fingerprint(array $settings): string {
		if (!Supplier::active($settings) || ($settings['mode'] ?? '') !== 'products'
			|| ($settings['key'] ?? '') !== 'supplier_sku'
			|| array_diff($settings['mapping'], ['', 'supplier_sku', 'price', 'quantity'])
			|| !array_intersect($settings['mapping'], ['price', 'quantity'])) {
			throw new \DomainException('auto_profile');
		}
		return hash('sha256', json_encode($settings, JSON_THROW_ON_ERROR));
	}

	public static function limits(array $data): array {
		$limits = [];
		foreach (['auto_rows'=>100, 'auto_price'=>50, 'auto_stock'=>10000] as $field=>$max) {
			$value = filter_var($data[$field] ?? '', FILTER_VALIDATE_INT);
			if ($value === false || $value < 1 || $value > $max) throw new \DomainException('auto_limit');
			$limits[$field] = $value;
		}
		return $limits;
	}

	public static function check(array $row, array $limits, bool $protectStock = false): void {
		$before = $row['before'];
		$after = $row['after'];
		$allowed = ['price'=>true, 'quantity'=>true];
		if ($row['new'] || !$row['product_id'] || $row['meta']['add'] || !empty($row['meta']['layers'])
			|| !empty($row['meta']['details']) || !in_array($row['warning'], ['', 'check_external'], true)
			|| array_diff_key($before, $allowed) !== array_diff_key($after, $allowed)
			|| !isset($before['price'], $after['price'], $before['quantity'], $after['quantity'])) {
			throw new \DomainException('auto_profile');
		}
		if ($before['price'] !== $after['price']) {
			$old = self::amount($before['price']);
			$new = self::amount($after['price']);
			if (!$old || !$new || abs($new - $old) * 100 > $old * $limits['auto_price']) {
				throw new \DomainException('auto_limit');
			}
		}
		if ($before['quantity'] !== $after['quantity'] && ($after['quantity'] < 0
			|| ($protectStock && (int)$before['quantity'] > 0 && (int)$after['quantity'] === 0)
			|| abs((int)$after['quantity'] - (int)$before['quantity']) > $limits['auto_stock'])) {
			throw new \DomainException('auto_limit');
		}
	}

	private static function amount(string $price): int {
		if (!preg_match('/^([0-9]{1,11})(?:\.([0-9]{1,4}))?$/D', $price, $part) || PHP_INT_SIZE < 8) {
			throw new \DomainException('auto_limit');
		}
		return (int)($part[1] . str_pad($part[2] ?? '', 4, '0'));
	}
}
