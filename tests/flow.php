<?php
declare(strict_types=1);

use Ocn\Exchange\Flow;

require_once __DIR__ . '/../ocn_exchange.ocmod/system/library/exchange/flow.php';

function same(mixed $expected, mixed $actual): void {
	if ($expected !== $actual) {
		throw new RuntimeException(var_export([$expected, $actual], true));
	}
}

function fails(string $error, callable $operation): void {
	try {
		$operation();
	} catch (DomainException $e) {
		same($error, $e->getMessage());
		return;
	}
	throw new RuntimeException("Missing $error");
}

function node(string $id, string $type, array $config = []): array {
	return compact('id', 'type', 'config') + ['x' => 0, 'y' => 0];
}

function edge(string $from, string $to, string $port = 'yes'): array {
	return compact('from', 'to', 'port');
}

function chain(array ...$steps): array {
	$nodes = [node('src', 'source'), ...$steps, node('out', 'output')];
	$edges = [];
	for ($i = 1; $i < count($nodes); $i++) {
		$edges[] = edge($nodes[$i - 1]['id'], $nodes[$i]['id']);
	}
	return compact('nodes', 'edges');
}

function formula(string $op, string $value): array {
	return node('calc', 'formula', compact('op', 'value') + ['field' => 'price']);
}

function calculate(string $price, string $op, string $value): string {
	$flow = new Flow(chain(formula($op, $value)));
	return iterator_to_array($flow->run(['src' => [compact('price')]]))[0]['price'];
}

same('0.3', calculate('0,1', 'add', '0.2'));
same('0.0001', calculate('0.0001', 'mul', '0.5'));
same('-0.0001', calculate('-0.0001', 'mul', '0.5'));
same('99999999999.9999', calculate('99999999999.9999', 'mul', '1'));
same('10000000', calculate('0.0001', 'mul', '99999999999.9999'));
same('1.01', calculate('1.005', 'round', '2'));
same('-2', calculate('-1.5', 'round', '0'));
same('89.55', calculate('99.50', 'percent', '-10'));
same('199', calculate('99.0001', 'ending', '99'));
same('199', calculate('199', 'ending', '99'));
same('205', calculate('106', 'ending', '05'));
same('0', calculate('', 'set', '0'));
foreach ([
	['1e4', 'add', '2'], ['99999999999.9999', 'mul', '99999999999.9999'],
	['99999999999.9999', 'add', '0.0001'], ['99999999999.9999', 'ending', '99'],
	['1', 'mul', '1.00001'], ['2', 'round', '5'], ['3', 'eval', '4']
] as $args) {
	fails('flow_value', fn() => calculate(...$args));
}

$map = node('map', 'map', ['fields' => ['Цена' => 'price']]);
$filter = node('filter', 'filter', ['field' => 'quantity', 'op' => 'gt', 'value' => '0']);
$branch = node('split', 'condition', ['field' => 'sku', 'op' => 'contains', 'value' => 'X']);
$replace = node('text', 'replace', ['field' => 'sku', 'find' => 'B', 'value' => 'Z']);
$concat = node('join', 'concat', ['field' => 'label', 'left' => 'sku', 'right' => 'price', 'separator' => ':']);
$graph = chain($map, $filter, $branch, formula('percent', '10'), $concat);
$graph['nodes'][] = $replace;
$graph['edges'][] = edge('split', 'text', 'no');
$graph['edges'][] = edge('text', 'out');
$flow = new Flow($graph);
$input = [
	['sku' => 'X', 'Цена' => '11', 'quantity' => 1],
	['sku' => 'B', 'Цена' => '1', 'quantity' => 2],
	['sku' => 'T', 'Цена' => '2', 'quantity' => 0]
];
same([
	['sku' => 'X', 'price' => '12.1', 'quantity' => 1, 'label' => 'X:12.1'],
	['sku' => 'Z', 'price' => '1', 'quantity' => 2]
], iterator_to_array($flow->run(['src' => $input], 1)));
same(['count' => 3, 'rows' => [$input[0]], 'origins'=>['src:1']], $flow->trace()['src']);
same(2, $flow->trace()['filter']['count']);
same(1, $flow->trace()['text']['count']);
same('', $flow->errorNode());
same([], iterator_to_array($flow->run(['src' => []])));
same(['count' => 0, 'rows' => []], $flow->trace()['out']);
fails('flow_field', fn() => iterator_to_array($flow->run(['src' => [['sku' => 'x']]])));
same('map', $flow->errorNode());
fails('flow_duplicate', fn() => iterator_to_array($flow->run(['src' => [$input[0] + ['price' => '2']]])));
fails('flow_graph', fn() => iterator_to_array($flow->run([])));
fails('read', fn() => iterator_to_array($flow->run(['src' => (function () use ($input) {
	yield $input[0];
	throw new DomainException('read');
})()])));
same('src', $flow->errorNode());

foreach ([['eq', '01', '01'], ['ne', '01', '1'], ['lt', '10', '1']] as [$op, $value, $expected]) {
	$rule = node('f', 'filter', ['field' => 'sku', 'op' => $op, 'value' => $value]);
	$values = $op === 'lt' ? ['1', '11'] : ['01', '1'];
	$filtered = new Flow(chain($rule));
	$rows = array_map(fn($sku) => ['sku' => $sku], $values);
	same([['sku' => $expected]], iterator_to_array($filtered->run(['src' => $rows], 0)));
	same(['count' => 1, 'rows' => []], $filtered->trace()['f']);
}

function rows(int $count): Generator {
	for ($i = 0; $i < $count; $i++) {
		yield ['sku' => ($i % 2 ? 'B' : 'X') . $i, 'Цена' => '11', 'quantity' => 1];
	}
}

$merge = node('m', 'merge', ['key' => 'sku', 'field' => 'price', 'mode' => 'min']);
$combined = chain($merge, node('last', 'merge', ['key' => 'sku', 'field' => 'price', 'mode' => 'first']));
$combined['nodes'][] = node('other', 'source');
$combined['edges'][] = edge('other', 'm');
$first = ['sku' => '01', 'price' => '10'];
$second = ['sku' => '01', 'price' => '9.9999'];
$third = ['sku' => '1', 'price' => '5'];
$sources = ['other' => [$second, $third], 'src' => [$first]];
same([$second, $third], iterator_to_array((new Flow($combined))->run($sources)));
$combined['nodes'][1]['config']['mode'] = 'first';
same([$first, $third], iterator_to_array((new Flow($combined))->run($sources)));
same(10001, iterator_count((new Flow(chain($map, $merge)))->run(['src' => rows(10001)])));
same('0.3333', calculate('1', 'div', '3'));
fails('flow_value', fn()=>calculate('1','div','0'));
$complex = new Flow(chain(formula('sub','@fee'),node('currency','currency',['field'=>'price','from'=>'EUR','to'=>'RUB']),
	node('dict','dictionary',['field'=>'name','entries'=>'A=Example','missing'=>'error']),
	node('plugin','plugin',['field'=>'name','block'=>'ocn_spaces'])), ['EUR'=>'0.9','RUB'=>'90']);
same([['price'=>'150','fee'=>'1','name'=>'Example']],iterator_to_array($complex->run(['src'=>[['price'=>'2.5','fee'=>'1','name'=>'A']]])));
fails('flow_plugin',fn()=>new Flow(chain(node('plugin','plugin',['field'=>'name','block'=>'unknown']))));
fails('flow_duplicate', fn() => new Flow(chain($map, $map)));
fails('flow_duplicate', fn() => new Flow(chain(node('map', 'map', ['fields' => ['a' => 'x', 'b' => 'x']]))));
fails('flow_graph', fn() => new Flow(chain($branch)));
fails('flow_graph', fn() => new Flow(chain(node('bad', 'unknown'))));
$cycle = chain($merge);
$cycle['nodes'][] = $branch;
$cycle['edges'][] = edge('m', 'split');
$cycle['edges'][] = edge('split', 'm');
$cycle['edges'][] = edge('split', 'out', 'no');
unset($cycle['edges'][1]);
$cycle['edges'] = array_values($cycle['edges']);
fails('flow_graph', fn() => new Flow($cycle));
$broken = chain();
$broken['nodes'][] = $map;
fails('flow_graph', fn() => new Flow($broken));
$duplicate = chain();
$duplicate['edges'][] = edge('src', 'out');
fails('flow_duplicate', fn() => new Flow($duplicate));
fails('flow_limit', fn() => new Flow(chain(...array_fill(0, 31, $map))));
$expand = node('expand', 'replace', ['field' => 'sku', 'find' => 'x', 'value' => str_repeat('x', 32767)]);
fails('flow_limit', fn() => iterator_to_array((new Flow(chain($expand)))->run(['src' => [['sku' => 'xx']]])));

echo "Flow checks passed\n";
foreach ([10000, 50000, 100000] as $count) {
	$start = hrtime(true);
	$seen = 0;
	foreach ($flow->run(['src' => rows($count)]) as $row) {
		same(($seen % 2 ? 'Z' : 'X') . $seen, $row['sku']);
		same($seen % 2 ? '11' : '12.1', $row['price']);
		$seen++;
	}
	same($count, $seen);
	same($count, $flow->trace()['out']['count']);
	same(10, count($flow->trace()['out']['rows']));
	printf("%d rows %.3f s peak %.1f MiB\n", $count, (hrtime(true) - $start) / 1e9, memory_get_peak_usage(true) / 1048576);
}
