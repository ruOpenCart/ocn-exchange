<?php
use Opencart\Admin\Model\Extension\OcnExchange\Module\SchedulePolicy;

require_once __DIR__ . '/../ocn_exchange.ocmod/admin/model/module/supplier.php';
require_once __DIR__ . '/../ocn_exchange.ocmod/admin/model/module/schedule_policy.php';

$limits = SchedulePolicy::limits(['auto_rows'=>'100', 'auto_price'=>'10', 'auto_stock'=>'3']);
$settings = ['mode'=>'products','supplier'=>'1','key'=>'supplier_sku','mapping'=>['supplier_sku','price','quantity','']];
$before = ['price'=>'1.0010', 'quantity'=>'3', 'name'=>'Product'];
$row = ['before'=>$before, 'after'=>['price'=>'1.1011','quantity'=>'0'] + $before,
	'new'=>false,'product_id'=>1,'meta'=>['add'=>0],'warning'=>'check_external'];
SchedulePolicy::check($row, $limits);
SchedulePolicy::check(array_replace_recursive($row, ['after'=>['price'=>'0.9009','quantity'=>'6']]), $limits);
if (SchedulePolicy::fingerprint($settings) === SchedulePolicy::fingerprint($settings + ['markup'=>'1'])) {
	throw new RuntimeException('Profile edit went unnoticed');
}
function expectScheduleFailure(string $code, callable $test): void {
	try {
		$test();
	} catch (DomainException $error) {
		if ($error->getMessage() === $code) return;
		throw $error;
	}
	throw new RuntimeException("Missing $code");
}
expectScheduleFailure('auto_limit', fn()=>SchedulePolicy::check($row, $limits, true));
expectScheduleFailure('auto_profile', fn()=>SchedulePolicy::fingerprint(array_replace_recursive($settings, ['mapping'=>[3=>'category']])));
foreach (['auto_rows'=>101,'auto_price'=>51,'auto_stock'=>0] as $field=>$bad) {
	expectScheduleFailure('auto_limit', fn()=>SchedulePolicy::limits([$field=>$bad] + $limits));
}
foreach ([['new'=>true], ['meta'=>['add'=>42]], ['meta'=>['layers'=>['stock'=>1]]],
	['meta'=>['details'=>['from'=>1]]], ['after'=>['name'=>'Edited']], ['warning'=>'check_expired']] as $edit) {
	expectScheduleFailure('auto_profile', fn()=>SchedulePolicy::check(array_replace_recursive($row, $edit), $limits));
}
foreach ([['before'=>['price'=>'0']], ['after'=>['price'=>'0']], ['after'=>['price'=>'1.1012']],
	['after'=>['price'=>'0.9008']], ['after'=>['quantity'=>'7']], ['after'=>['quantity'=>'-1']]] as $edit) {
	expectScheduleFailure('auto_limit', fn()=>SchedulePolicy::check(array_replace_recursive($row, $edit), $limits));
}
echo "Schedule policy: field allowlist, profile fingerprint and exact limits OK\n";
