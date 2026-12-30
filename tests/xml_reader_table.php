<?php
declare(strict_types=1);

use Ocn\Exchange\XmlReaderTable;

if (PHP_SAPI !== 'cli') {
	exit;
}

$source = __DIR__ . '/../ocn_exchange.ocmod';
if (in_array('--zip', $argv, true)) {
	$source = 'phar://' . str_replace('\\', '/', realpath(__DIR__ . '/../dist/ocn_exchange.ocmod.zip'));
}
require $source . '/system/library/exchange/xml_reader_table.php';
require $source . '/system/library/exchange/xml_export.php';

function checkTable(string $path, string $xml, array|string $expected, string $format = 'xml', bool $categories = false): void {
	if (file_put_contents($path, $xml) !== strlen($xml)) {
		throw new RuntimeException('Test fixture write failed');
	}
	$reader = new XmlReaderTable($path, $format, $categories);
	$result = [];
	$previous = libxml_use_internal_errors();
	try {
		foreach ($reader->rows() as $i => $row) {
			if ($previous !== libxml_use_internal_errors()) {
				throw new RuntimeException('Changed caller error handling during iteration');
			}
			$result[$i] = $row;
		}
	} catch (DomainException $e) {
		if ($result || $expected !== $e->getMessage()) {
			throw new RuntimeException(substr($xml, 0, 90), 0, $e);
		}
		return;
	} finally {
		if ($previous !== libxml_use_internal_errors()) {
			throw new RuntimeException('Leaked libxml state');
		}
	}
	if ($expected !== $result) {
		throw new RuntimeException('Unexpected table for ' . substr($xml, 0, 90));
	}
}

$path = tempnam(sys_get_temp_dir(), 'ocnx');
$invalid = 'error_reader_format';
$unsafe = 'error_reader_unsafe';
$limit = 'error_reader_limit';
$xml = static fn(string $cells) => '<products><product>' . $cells . '</product></products>';
$yml = static fn(string $offers) => '<yml_catalog><shop><name>Shop</name><categories><category id="1">A</category></categories>'
	. '<offers>' . $offers . '</offers></shop></yml_catalog>';
try {
	$products = "\xEF\xBB\xBF" . '<?xml version="1.0" encoding="UTF-8"?>'
		. '<products><product><sku>001</sku><name> A &amp; <![CDATA[Б <В>]]> </name></product>'
		. '<product><price>20.0010</price><sku>002</sku><name/></product></products>';
	checkTable($path, $products, [1 => ['sku', 'name', 'price'], ['001', ' A & Б <В> ', ''], ['002', '', '20.0010']]);
	checkTable($path, $xml('<id>005</id><cost>12</cost>'), [1 => ['supplier_sku', 'cost'], ['005', '12']]);
	checkTable($path, $xml('<product_id/><price/>'), [1 => ['product_id', 'price'], ['', '']]);
	$categories = '<categories><category><category_id>7</category_id><category_path>A &gt; B</category_path></category></categories>';
	checkTable($path, $categories, [1 => ['category_id', 'category_path'], ['7', 'A > B']], 'xml', true);
	checkTable($path, $categories, $invalid);
	checkTable($path, $products, $invalid, 'xml', true);
	checkTable($path, $products, $invalid, 'yml');

	$feed = $yml('<offer id="001" available="true"><price>12.30</price><vendorCode>0002</vendorCode>'
		. '<param name="X">A</param><param name="Y">B</param><picture>p</picture><picture>q</picture></offer>'
		. '<offer id="002"><categoryId>7</categoryId><count>0</count><vendor>C</vendor><price>8</price></offer>');
	foreach (['xml','yml'] as $format) {
		checkTable($path, $feed, [1 => ['supplier_sku', 'price', 'sku', 'supplier_category', 'quantity', 'manufacturer'],
			['001', '12.30', '0002', '', '', ''], ['002', '8', '', '7', '0', 'C']], $format);
		checkTable($path, $feed, $invalid, $format, true);
	}
	checkTable($path, $yml('<offer id=""><product_id/><price/></offer>'),
		[1 => ['supplier_sku','product_id','price'], ['', '', '']], 'yml');
	checkTable($path, $yml('<offer id="7"><downloads>[1,2]</downloads></offer>'),
		[1 => ['supplier_sku','downloads'], ['7', '[1,2]']], 'yml');
	checkTable($path, $yml('<offer id="2"><product_id>2</product_id><quantity>5</quantity><export_id>abc</export_id></offer>'),
		[1 => ['supplier_sku','product_id','quantity','export_id'], ['2', '2', '5', 'abc']], 'yml');
	foreach (['', '<products/>', '<products><item/></products>', '<products><product/></products>', $xml('<sku>x</sku>') . '<',
		$xml('<price/><price>1</price>'), $xml('<price>1<old>2</old></price>'), $xml('<price>&broken;</price>'),
		$xml('<sku>x</sku>extra'), $xml('<price xmlns="urn:example">8</price>'), $xml('<price>' . "\xC0\xAF" . '</price>'),
		$yml('<offer><price>1</price></offer>'), $yml('<offer id="x"><count>2</count><quantity>1</quantity></offer>'),
		$yml('<offer id="x"><sku>1</sku><vendorCode>2</vendorCode></offer>'),
		$yml('<offer id="x"><offer id="y"><price>8</price></offer></offer>'),
		$yml('unexpected<offer id="x"><price>8</price></offer>'),
		$yml('<offer id="x"><price>1</price></offer><item/>'), $yml('<offer id="x"><price><n>10</n></price></offer>'),
		'<yml_catalog><shop><offers/><offers><offer id="1"><price>5</price></offer></offers></shop></yml_catalog>'] as $bad) {
		checkTable($path, $bad, $invalid);
	}
	checkTable($path, '<?xml version="1.0" encoding="windows-1251"?>' . $xml('<price/>'), 'error_reader_encoding');
	checkTable($path, $xml('<sku>' . "\0" . '</sku>'), $unsafe);
	checkTable($path, '<?xml-stylesheet type="text/xsl" href="file:///missing"?>' . $xml('<price/>'), $unsafe);
	checkTable($path, '<!DOCTYPE products [<!ENTITY x SYSTEM "file:///missing">]>' . $xml('<sku>&x;</sku>'), $unsafe);
	checkTable($path, str_repeat(' ', 65531) . '<!DOCTYPE products SYSTEM "https://example.invalid/dtd">' . $xml('<sku/>'), $unsafe);
	checkTable($path, $xml('<sku>' . str_repeat('x', 32768) . '</sku>'), $limit);
	$value = str_repeat('x', 22000);
	checkTable($path, $xml("<a>$value</a><b>$value</b><c>$value</c>"), $limit);
	checkTable($path, $xml(implode('', array_map(fn($n) => "<c$n/>", range(1, 129)))), $limit);
	checkTable($path, $yml('<offer id="x">' . str_repeat('<a>', 15) . str_repeat('</a>', 15) . '</offer>'), $limit);
	checkTable($path, '<products>' . str_repeat('<product><a/></product>', 100001) . '</products>', $limit);
	checkTable($path, '<products>' . str_repeat(' ', 8388608) . '</products>', $limit);
	$label = "Мышь & <USB> \"01\"\r\n";
	foreach (['xml','yml'] as $format) {
		$columns = ['product_id','name','sku','manufacturer'];
		$values = ['42',$label,'001','A&B'];
		$page = \Ocn\Exchange\XmlExport::part($format, $columns, [$values], true, false)
			. \Ocn\Exchange\XmlExport::part($format, $columns, [$values], false, true);
		if ($format === 'yml') {
			array_unshift($columns, 'supplier_sku');
			array_unshift($values, '42');
		}
		checkTable($path, $page, [1 => $columns, $values, $values], $format);
	}
	$cols = ['category_id','name'];
	$page = \Ocn\Exchange\XmlExport::part('xml', $cols, [['7',$label]], true, true);
	checkTable($path, $page, [1 => $cols, ['7',$label]], 'xml', true);
	echo "XML/YML headers, categories, supplier aliases, templates, malformed files, XXE and limits OK\n";
} finally {
	unlink($path);
}
