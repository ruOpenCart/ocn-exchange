<?php
namespace Opencart\Admin\Model\Extension\OcnExchange\Module;

require_once __DIR__ . '/supplier_price.php';

/** Compile a private profile once per job. Never use supplier identifiers as catalog SKUs. */
final class Supplier {
	public const SETTINGS = ['supplier', 'markup', 'step', 'rounding', 'sku_map', 'category_map'];
	private const FIELDS = ['supplier_sku', 'price', 'quantity', 'category'];

	public static function active(array $settings): bool {
		if (!in_array($settings['supplier'] ?? '', ['', '0', '1'], true)) {
			throw new \DomainException('catalog_mapping');
		}
		return ($settings['supplier'] ?? '') === '1';
	}

	public static function compile(array $settings): array {
		$fields = array_values(array_diff($settings['mapping'] ?? [], ['']));
		if (($settings['mode'] ?? '') !== 'products' || ($settings['key'] ?? '') !== 'supplier_sku'
			|| !in_array('supplier_sku', $fields, true) || count($fields) < 2 || array_diff($fields, self::FIELDS)
			|| count(array_unique($fields)) !== count($fields)) {
			throw new \DomainException('catalog_mapping');
		}
		foreach (self::SETTINGS as $key) {
			if (!is_string($settings[$key] ?? '')) {
				throw new \DomainException('supplier_map_invalid');
			}
		}
		$markup = $settings['markup'] ?? '';
		$step = $settings['step'] ?? '';
		$rounding = $settings['rounding'] ?? '';
		SupplierPrice::validate($markup, $step, $rounding);
		$codes = self::parse($settings['sku_map'] ?? '', false);
		$paths = self::parse($settings['category_map'] ?? '', true);
		if (!$codes || (!$paths && in_array('category', $fields, true))) {
			throw new \DomainException('supplier_map_invalid');
		}
		return compact('markup', 'step', 'rounding', 'codes', 'paths');
	}

	private static function path(string $value): string {
		$parts = array_map('trim', explode('>', $value));
		return in_array('', $parts, true) ? '' : implode(' > ', $parts);
	}

	private static function parse(string $raw, bool $category): array {
		if (strlen($raw) > 2097152 || substr_count($raw, "\n") > 100000) {
			throw new \DomainException('supplier_map_invalid');
		}
		$map = [];
		foreach (explode("\n", $raw) as $line) {
			if (trim($line) === '') {
				continue;
			}
			[$key, $id] = array_map('trim', explode('=', $line, 2) + [1 => '']);
			if ($category) {
				$key = self::path($key);
			}
			if ($key === '' || mb_strlen($key) > ($category ? 1024 : 255) || preg_match('/[\x00-\x1f\x7f]/', $key)
				|| isset($map[$key]) || !preg_match('/^[1-9][0-9]{0,9}$/D', $id) || $id > 2147483647) {
				throw new \DomainException('supplier_map_invalid');
			}
			$map[$key] = $id;
		}
		return $map;
	}

	/** Keep original line numbers and the external key for cross-page duplicate detection. */
	public static function prepare(array $rows, array $rules, string $decimal, object $check): array {
		$ready = $errors = [];
		foreach ($rows as $line => $row) {
			$id = $rules['codes'][trim($row['supplier_sku'])] ?? '';
			$category = trim($row['category'] ?? '');
			$target = $rules['paths'][self::path($category)] ?? '';
			$price = trim($row['price'] ?? '');
			try {
				if ($id === '') {
					throw new \DomainException('supplier_unknown_sku');
				}
				if ($category !== '' && $target === '') {
					throw new \DomainException('supplier_unknown_category');
				}
				if ($price !== '') {
					$price = $check->normalize('price', $price, $decimal);
					if ($price === null) {
						throw new \DomainException('supplier_price_invalid');
					}
					$price = SupplierPrice::calculate($price, $rules['markup'], $rules['step'], $rules['rounding']);
				}
				$ready[$line] = ['product_id'=>$id, 'category'=>$target, 'price'=>$price, 'quantity'=>$row['quantity'] ?? ''];
			} catch (\DomainException $e) {
				$errors[$line] = ['status'=>'error', 'reason'=>$e->getMessage(), 'product_id'=>(int)$id];
			}
		}
		return [$ready, $errors];
	}
}
