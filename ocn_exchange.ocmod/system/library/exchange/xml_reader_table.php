<?php
declare(strict_types=1);

namespace Ocn\Exchange;

use DomainException;
use XMLReader;

/** Private supplier files only. No schemas, entity expansion, XInclude or external resources. */
final class XmlReaderTable {
	private const FORMAT = 'error_reader_format';
	private const LIMIT = 'error_reader_limit';
	private const UNSAFE = 'error_reader_unsafe';
	private const ENCODING = 'error_reader_encoding';

	// Only scalar offer fields are importable. Marketing data (pictures, params, delivery) is ignored.
	private const OFFER = [
		'vendorCode' => 'sku', 'categoryId' => 'supplier_category', 'count' => 'quantity', 'vendor' => 'manufacturer'
	];
	private const FIELDS = [
		'product_id', 'sku', 'model', 'name', 'price', 'quantity', 'export_id', 'status', 'category',
		'manufacturer', 'options', 'variants', 'discounts', 'specials', 'translations', 'image', 'images',
		'attributes', 'downloads', 'meta_title', 'meta_description', 'meta_keyword', 'seo_keyword'
	];

	public function __construct(private string $path, private string $format, private bool $categories = false) {
	}

	/** @return \Generator<int,list<string>> Union of columns in first-seen order, then aligned records. */
	public function rows(): \Generator {
		$this->preflight();
		// Discover optional fields and validate the entire file before yielding even the header.
		$empty = [];
		$count = 0;
		foreach ($this->records() as $record) {
			foreach ($record as $key => $_) {
				$empty[$key] = '';
			}
			if (count($empty) > 128 || ++$count > 100000) {
				throw new DomainException(self::LIMIT);
			}
		}
		if (!$empty) {
			throw new DomainException(self::FORMAT);
		}
		// Bound sparse rows too, as each missing column becomes an empty string during staging.
		if (count($empty) * $count > 4194304) {
			throw new DomainException(self::LIMIT);
		}
		yield 1 => array_keys($empty);
		$number = 1;
		foreach ($this->records() as $record) {
			if ($number > $count || array_diff_key($record, $empty)) {
				throw new DomainException(self::FORMAT);
			}
			yield ++$number => array_values(array_replace($empty, $record));
		}
		if ($number !== $count + 1) {
			throw new DomainException(self::FORMAT);
		}
	}

	/** Scan before opening with libxml, including declarations split across read boundaries. */
	private function preflight(): void {
		$local = realpath($this->path);
		if (!$local || !is_file($local) || !class_exists(XMLReader::class) || !in_array($this->format, ['xml', 'yml'], true)) {
			throw new DomainException(self::FORMAT);
		}
		$this->path = $local;
		$file = @fopen($local, 'rb');
		if (!$file) {
			throw new DomainException(self::FORMAT);
		}
		try {
			$tail = '';
			$size = 0;
			while (!feof($file)) {
				$chunk = fread($file, 65536);
				if ($chunk === false || ($chunk === '' && !feof($file))) {
					throw new DomainException(self::FORMAT);
				}
				if (!$size) {
					$start = str_starts_with($chunk, "\xEF\xBB\xBF") ? substr($chunk, 3) : $chunk;
					if (!preg_match('/^[ \t\r\n]*(?:<|$)/D', $start)) {
						throw new DomainException(self::FORMAT);
					}
					if (str_starts_with($start, '<?xml')) {
						$end = strpos($start, '?>');
						if ($end === false || $end > 1024) {
							throw new DomainException(self::FORMAT);
						}
						$decl = substr($start, 0, $end);
						if (preg_match('/encoding\s*=\s*["\']([^"\']+)["\']/i', $decl, $match) && strcasecmp($match[1], 'UTF-8')) {
							throw new DomainException(self::ENCODING);
						}
					}
				}
				$size += strlen($chunk);
				if ($size > 8388608) {
					throw new DomainException(self::LIMIT);
				}
				$scan = $tail . $chunk;
				if (str_contains($scan, "\0") || stripos($scan, '<!DOCTYPE') !== false || stripos($scan, '<!ENTITY') !== false) {
					throw new DomainException(self::UNSAFE);
				}
				$tail = substr($scan, -8);
			}
		} finally {
			fclose($file);
		}
	}

	/** @return \Generator<int,array<string,string>> Keep at most one record in memory. */
	private function records(): \Generator {
		$reader = new XMLReader();
		$previous = libxml_use_internal_errors(true);
		try {
			libxml_clear_errors();
			if (!$reader->open($this->path, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT)) {
				throw new DomainException(self::FORMAT);
			}
			$paths = [];
			$yml = $shop = $offers = false;
			$record = $field = null;
			$depth = 1;
			$item = $this->categories ? 'category' : 'product';
			while ($reader->read()) {
				$level = $reader->depth;
				$type = $reader->nodeType;
				if (libxml_get_last_error()) {
					throw new DomainException(self::FORMAT);
				}
				if ($level > 16 || $reader->attributeCount > 64) {
					throw new DomainException(self::LIMIT);
				}
				if ($type === XMLReader::DOC_TYPE || $type === XMLReader::ENTITY_REF || $type === XMLReader::PI) {
					throw new DomainException(self::UNSAFE);
				}
				if ($type === XMLReader::ELEMENT) {
					$name = $reader->name;
					if ($reader->namespaceURI !== '' || strlen($name) > 128) {
						throw new DomainException(self::FORMAT);
					}
					$paths[$level] = $level ? $paths[$level - 1] . '/' . $name : $name;
					$path = $paths[$level];
					if (!$level) {
						$yml = $name === 'yml_catalog' && !$this->categories;
						if (!$yml && ($this->format !== 'xml' || $name !== ($this->categories ? 'categories' : 'products'))) {
							throw new DomainException(self::FORMAT);
						}
						$depth = $yml ? 3 : 1;
					} elseif ($yml && $level === 1) {
						if ($shop || $name !== 'shop') {
							throw new DomainException(self::FORMAT);
						}
						$shop = true;
					} elseif ($yml && $name === 'offers') {
						if ($offers || $path !== 'yml_catalog/shop/offers') {
							throw new DomainException(self::FORMAT);
						}
						$offers = true;
					} elseif ($level === $depth && (!$yml || $paths[2] === 'yml_catalog/shop/offers')) {
						if ($name !== ($yml ? 'offer' : $item) || $reader->isEmptyElement) {
							throw new DomainException(self::FORMAT);
						}
						$record = [];
						if ($yml) {
							$id = $reader->getAttribute('id');
							if ($id === null) {
								throw new DomainException(self::FORMAT);
							}
							$record['supplier_sku'] = $id;
						}
					} elseif ($field !== null || ($yml && $name === 'offer')) {
						throw new DomainException(self::FORMAT);
					} elseif ($record !== null && $level === $depth + 1) {
						$key = $yml ? (self::OFFER[$name] ?? (in_array($name, self::FIELDS, true) ? $name : null))
							: (strcasecmp($name, 'id') ? $name : 'supplier_sku');
						if ($key !== null) {
							if (isset($record[$key])) {
								throw new DomainException(self::FORMAT);
							}
							if (count($record) >= 128) {
								throw new DomainException(self::LIMIT);
							}
							$record[$key] = '';
							$field = $reader->isEmptyElement ? null : $key;
						}
					}
				} elseif ($type === XMLReader::END_ELEMENT && $record !== null) {
					if ($level === $depth + 1) {
						$field = null;
					} elseif ($level === $depth) {
						if (!$record) {
							throw new DomainException(self::FORMAT);
						}
						$sizes = array_map('strlen', $record);
						if (max($sizes) > 32767 || array_sum($sizes) > 65536) {
							throw new DomainException(self::LIMIT);
						}
						// Do not change the caller's libxml error handling while the generator is paused.
						libxml_use_internal_errors($previous);
						yield $record;
						libxml_use_internal_errors(true);
						$record = null;
					}
				} elseif (in_array($type, [XMLReader::TEXT, XMLReader::CDATA, XMLReader::WHITESPACE, XMLReader::SIGNIFICANT_WHITESPACE], true)) {
					if ($field !== null) {
						$record[$field] .= $reader->value;
						if (strlen($record[$field]) > 32767) {
							throw new DomainException(self::LIMIT);
						}
					} elseif ((!$yml || $level <= 2 || ($level === 3 && $paths[2] === 'yml_catalog/shop/offers')
						|| ($record !== null && $level === $depth + 1)) && trim($reader->value) !== '') {
						throw new DomainException(self::FORMAT);
					}
				}
			}
			if (libxml_get_last_error()) {
				throw new DomainException(self::FORMAT);
			}
		} finally {
			$reader->close();
			libxml_clear_errors();
			libxml_use_internal_errors($previous);
		}
	}
}
