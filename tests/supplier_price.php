<?php
declare(strict_types=1);

use Opencart\Admin\Model\Extension\OcnExchange\Module\SupplierPrice;

if (PHP_SAPI !== 'cli') {
	exit;
}

$source = __DIR__ . '/../ocn_exchange.ocmod';
if (in_array('--zip', $argv, true)) {
	$source = 'phar://' . str_replace('\\', '/', realpath(__DIR__ . '/../dist/ocn_exchange.ocmod.zip'));
}
require $source . '/admin/model/module/supplier_price.php';

$cases = [
	['0', '1000.00', '100000', 'up', '0.0000'],
	['100', '17.25', '0.01', 'nearest', '117.2500'],
	['0.0001', '0.01', '0.0001', 'up', '0.0002'],
	['0.0001', '49.99', '0.0001', 'nearest', '0.0001'],
	['0.0001', '50', '0.0001', 'nearest', '0.0002'],
	['0.0001', '50', '0.0001', 'down', '0.0001'],
	['0.0149', '0.67', '0.01', 'nearest', '0.0100'],
	['0.0149', '0.68', '0.01', 'nearest', '0.0200'],
	['19.99', '25', '0.05', 'down', '24.9500'],
	['19.99', '25', '0.05', 'up', '25.0000'],
	['19.99', '25', '0.05', 'nearest', '25.0000'],
	['10', '25', '5', 'nearest', '15.0000'],
	['10.0000', '50', '5', 'up', '15.0000'],
	['12345.6789', '1000', '100000.0000', 'up', '200000.0000'],
	['99999999999.9999', '0', '0.0001', 'nearest', '99999999999.9999'],
	['9090909090.9090', '1000', '0.0001', 'nearest', '99999999999.9990'],
	['99999999999.9999', '0', '100000', 'down', '99999900000.0000'],
];
foreach ($cases as [$price, $markup, $step, $rounding, $expected]) {
	SupplierPrice::validate($markup, $step, $rounding);
	$result = SupplierPrice::calculate($price, $markup, $step, $rounding);
	if ($result !== $expected) {
		throw new RuntimeException("$price $markup $step $rounding expected $expected, got $result");
	}
}

function expectInvalid(callable $calculate): void {
	try {
		$calculate();
	} catch (DomainException $error) {
		if ($error->getMessage() === 'supplier_price_invalid') {
			return;
		}
		throw $error;
	}
	throw new RuntimeException('Invalid price or rule was accepted');
}

foreach (['', '-0', '+1', '0,55', '1e4', '1.', '.1', '00.00001', '100000000000', "1\n", ' 5', '5 '] as $price) {
	expectInvalid(fn() => SupplierPrice::calculate($price, '0', '1', 'nearest'));
}
foreach ([
	['-1', '1', 'up'], ['1.001', '1', 'up'], ['1000.01', '1', 'up'], ['', '1', 'down'],
	['0', '0', 'up'], ['0', '100000.0001', 'down'], ['0', '-1', 'nearest'], ['0', '1.00001', 'nearest'],
	['0', '1', ''], ['0', '1', 'UP'], ['1,5', '1', 'down'], ['0', '0,1', 'up'],
] as $rule) {
	expectInvalid(fn() => SupplierPrice::validate(...$rule));
	expectInvalid(fn() => SupplierPrice::calculate('1', ...$rule));
}
expectInvalid(fn() => SupplierPrice::calculate('99999999999.9999', '0', '0.01', 'up'));
expectInvalid(fn() => SupplierPrice::calculate('99999999999.9999', '1000', '0.0001', 'down'));
expectInvalid(fn() => SupplierPrice::calculate('9090909090.9091', '1000', '0.0001', 'nearest'));
echo "Supplier price exact arithmetic, rounding and rejection checks OK\n";
