<?php
declare(strict_types=1);

namespace Ocn\Exchange;

/** One bounded export page. Column names come from the controller's allowlist. */
final class XmlExport {
	public static function part(string $format, array $columns, array $rows, bool $first, bool $last): string {
		$yml = $format === 'yml';
		$category = in_array('category_id', $columns, true);
		$item = $yml ? 'offer' : ($category ? 'category' : 'product');
		$root = $category ? 'categories' : 'products';
		$open = $yml ? '<yml_catalog><shop><offers>' : "<$root>";
		$close = $yml ? '</offers></shop></yml_catalog>' : "</$root>";
		$content = $first ? "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n$open\n" : '';
		if ($first && !$rows) {
			$rows[] = array_fill(0, count($columns), '');
		}
		foreach ($rows as $values) {
			$row = array_combine($columns, $values);
			$content .= '<' . $item;
			if ($yml) {
				$content .= ' id="' . self::escape((string)($row['supplier_sku'] ?? $row['product_id'] ?? '')) . '"';
				unset($row['supplier_sku']);
			}
			$content .= '>';
			foreach ($row as $key => $value) {
				$key = $key === 'supplier_price' ? 'price' : $key;
				$tag = $yml ? (['sku'=>'vendorCode', 'supplier_category'=>'categoryId', 'manufacturer'=>'vendor'][$key] ?? $key) : $key;
				$content .= "<$tag>" . self::escape((string)$value) . "</$tag>";
			}
			$content .= "</$item>\n";
		}
		return $content . ($last ? "$close\n" : '');
	}

	private static function escape(string $value): string {
		if (!preg_match('/\A[\x09\x0A\x0D\x20-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]*\z/uD', $value)) {
			throw new \DomainException('error_xml_value');
		}
		return str_replace("\r", '&#13;', htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8'));
	}
}
