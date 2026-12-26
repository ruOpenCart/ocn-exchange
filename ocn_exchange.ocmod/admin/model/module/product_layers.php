<?php
namespace Opencart\Admin\Model\Extension\OcnExchange\Module;

require_once __DIR__ . '/detail_fields.php';
require_once __DIR__ . '/stock_layers.php';
require_once __DIR__ . '/offers.php';
require_once __DIR__ . '/translations.php';

/** A product and all its nested edits are a single journal entry. */
final class ProductLayers extends \Opencart\System\Engine\Model {
	private const GROUPS = [
		StockLayers::class => DetailFields::STOCK,
		Offers::class => ['discounts', 'specials'],
		Translations::class => ['translations']
	];
	private array $handlers = [];

	private function read(array $ids, array $fields, int $store, bool $lock): array {
		$states = [];
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
		if (!$ids) {
			return [];
		}
		foreach (self::GROUPS as $class => $names) {
			if (!array_intersect($fields, $names)) {
				continue;
			}
			$model = new $class($this->registry);
			foreach ($names as $field) {
				$this->handlers[$field] = $model;
			}
			foreach ($model->read($ids, $store, $lock) as $id => $values) {
				$states[$id] = ($states[$id] ?? []) + $values;
			}
		}
		return $states;
	}

	private function hash(array $value): string {
		return hash('sha256', json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
	}

	public function export(array $details, array $ids, array $columns, int $store): array {
		$fields = array_intersect(DetailFields::LAYERS, $columns);
		foreach ($this->read($ids, $fields, $store, false) as $id => $state) {
			$hashes = json_decode($details[$id]['_state'] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
			foreach ($fields as $field) {
				$details[$id][$field] = $this->handlers[$field]->display($field, $state[$field]);
				$hashes[$field] = $this->hash($state[$field]);
			}
			$details[$id]['_state'] = json_encode($hashes, JSON_THROW_ON_ERROR);
		}
		return $details;
	}

	public function check(array $rows, array $results, array $products, int $store): array {
		$fields = [];
		foreach ($rows as $row) {
			$fields += array_intersect_key(array_filter($row, 'strlen'), array_flip(DetailFields::LAYERS));
		}
		foreach ($results as $item) {
			if (isset($item['before']['price'], $item['after']['price']) && $item['before']['price'] !== $item['after']['price']) {
				$fields['discounts'] = $fields['specials'] = true;
				break;
			}
		}
		$states = $this->read(array_column($results, 'product_id'), array_keys($fields), $store, false);
		foreach ($results as $line => &$result) {
			if (!in_array($result['status'], ['changed','unchanged','new'], true)) {
				continue;
			}
			$id = (int)$result['product_id'];
			$input = array_intersect_key(array_filter($rows[$line], 'strlen'), $fields);
			$stock = (bool)array_intersect(array_keys($input), DetailFields::STOCK);
			$source = $result['source']['details'] ?? [];
			$hashes = json_decode($source['_state'] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
			$state = $states[$id] ?? [];
			$from = $to = [];
			try {
				if ($input && $result['status'] === 'new') {
					throw new \DomainException('px_source');
				}
				if ($stock || !empty($products[$id]['dependent'])) {
					if (!isset($input['options'], $input['variants'], $hashes['options'], $hashes['variants'])) {
						throw new \DomainException('px_source');
					}
					if ((string)$result['source']['quantity'] !== $result['before']['quantity']) {
						throw new \DomainException('px_stock');
					}
					if ($state['variants'] && $result['before']['price'] !== $result['after']['price']) {
						throw new \DomainException('px_variants');
					}
				}
				foreach ($input as $field => $text) {
					$old = $state[$field];
					$handler = $this->handlers[$field];
					$current = $handler->display($field, $old);
					if (isset($result['source'])) {
						if (!isset($hashes[$field], $source[$field])) {
							throw new \DomainException('check_snapshot');
						}
						if ($this->hash($old) !== $hashes[$field]) {
							if (in_array($field, DetailFields::STOCK, true)) {
								throw new \DomainException('px_stock');
							}
							if ($text === $source[$field]) {
								continue;
							}
							throw new \DomainException('px_changed');
						}
					}
					$next = $old;
					if ($text !== $current) {
						$next = $handler instanceof Offers
							? $handler->target($field, $text, $old, $result['after']['price'])
							: $handler->target($field, $text, $old);
					}
					$result['before'][$field] = $current;
					$result['after'][$field] = $handler->display($field, $next);
					if ($old !== $next || in_array($field, DetailFields::STOCK, true)) {
						$from[$field] = $old;
						$to[$field] = $next;
					}
				}
				if ($result['status'] !== 'new' && $result['before']['price'] !== $result['after']['price']) {
					$this->handlers['discounts']->checkPrice(array_replace($state, $to), $result['after']['price']);
				}
				if (isset($to['translations'])) {
					foreach (['name','meta_title','meta_description','meta_keyword'] as $name) {
						if (($result['before'][$name] ?? '') !== ($result['after'][$name] ?? '')) {
							throw new \DomainException('px_overlap');
						}
					}
				}
				if ($from !== $to) {
					$result['status'] = 'changed';
				}
				if ($from && $result['status'] === 'changed') {
					$result['meta']['layers'] = compact('from','to','stock');
				}
			} catch (\DomainException $e) {
				$result['reason'] = $e->getMessage();
				$result['status'] = in_array($result['reason'], ['px_stock','px_changed','check_snapshot'], true) ? 'conflict' : 'error';
			}
		}
		unset($result);
		return $results;
	}

	public function guard(array $rows, array $products, int $store, bool $rollback, bool $preview): array {
		$ids = $fields = $checks = [];
		foreach ($rows as $row) {
			if (!$row['new'] && $row['before']['price'] !== $row['after']['price']) {
				$ids[] = $row['product_id'];
				$fields['discounts'] = $fields['specials'] = true;
			}
			if (isset($row['meta']['layers'])) {
				$ids[] = $row['product_id'];
				$fields += $row['meta']['layers']['from'];
			}
		}
		$states = $this->read($ids, array_keys($fields), $store, !$preview);
		foreach ($rows as $line => $row) {
			$plan = $row['meta']['layers'] ?? null;
			$id = (int)$row['product_id'];
			if (!$row['new'] && $row['before']['price'] !== $row['after']['price']) {
				$target = $row[$rollback ? 'before' : 'after']['price'];
				try {
					$this->handlers['discounts']->checkPrice(array_replace($states[$id] ?? [], $plan[$rollback ? 'from' : 'to'] ?? []), $target);
				} catch (\DomainException $e) {
					$checks[$line]['reason'] = $e->getMessage();
					continue;
				}
			}
			if (!$plan) {
				continue;
			}
			foreach ($states[$id] ?? [] as $field => $state) {
				if (isset($row['after'][$field])) {
					$checks[$line]['current'][$field] = $this->handlers[$field]->display($field, $state);
				}
			}
			$current = $products[$id]['fields'] ?? [];
			$before = $row[$rollback ? 'after' : 'before'];
			$from = $plan[$rollback ? 'to' : 'from'];
			$to = $plan[$rollback ? 'from' : 'to'];
			if ($plan['stock'] && ($current['quantity'] ?? null) !== $before['quantity']) {
				$checks[$line]['reason'] = 'px_stock';
				continue;
			}
			if ((isset($to['specials']) || isset($to['discounts'])) && ($current['price'] ?? null) !== $before['price']) {
				$checks[$line]['reason'] = 'px_changed';
				continue;
			}
			foreach ($from as $field => $expected) {
				if (($states[$id][$field] ?? null) !== $expected) {
					$checks[$line]['reason'] = in_array($field, DetailFields::STOCK, true) ? 'px_stock' : 'px_changed';
					continue 2;
				}
				if ($expected === $to[$field]) {
					unset($from[$field], $to[$field]);
				}
			}
			if ($to) {
				$checks[$line]['layers'] = compact('id','from','to');
			}
		}
		return $checks;
	}

	public function write(array $patches, int $store): array {
		$generated = [];
		foreach (self::GROUPS as $class => $names) {
			$batch = [];
			foreach ($patches as $line => $patch) {
				$to = array_intersect_key($patch['to'], array_flip($names));
				if ($to) {
					$batch[$line] = ['id'=>$patch['id'], 'from'=>array_intersect_key($patch['from'], $to), 'to'=>$to];
				}
			}
			if ($batch) {
				foreach ((new $class($this->registry))->write($batch, $store) as $line => $values) {
					$generated[$line] = ($generated[$line] ?? []) + $values;
				}
			}
		}
		return $generated;
	}
}
