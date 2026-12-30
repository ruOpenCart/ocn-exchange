<?php
namespace Opencart\Admin\Controller\Extension\OcnExchange;

use Opencart\Admin\Model\Extension\OcnExchange\Module\DetailFields;
require_once __DIR__ . '/../model/module/detail_fields.php';

class Export extends \Opencart\System\Engine\Controller {
	private const MODULE = 'extension/ocn_exchange/module/exchange';
	private const ROUTE = 'extension/ocn_exchange/export';
	private const COLUMNS = ['product_id', 'sku', 'model', 'name', 'price', 'quantity', 'status', 'category', 'subtract', 'stock_status_id', 'date_modified', ...DetailFields::ALL];

	public function count(): void {
		$this->handle('count');
	}

	public function start(): void {
		$this->handle('start');
	}

	public function step(): void {
		$this->handle('step');
	}

	public function cancel(): void {
		$this->handle('cancel');
	}

	public function download(): void {
		$this->handle('download');
	}

	private function handle(string $action): void {
		$this->load->language(self::MODULE);
		$this->load->language('extension/ocn_exchange/module/catalog_exchange');
		try {
			$download = $action === 'download';
			if ($this->request->server['REQUEST_METHOD'] !== ($download ? 'GET' : 'POST')
				|| !$this->user->hasPermission('access', self::MODULE)
				|| !$this->user->hasPermission('access', self::ROUTE)
				|| !$this->user->hasPermission('access', 'catalog/product')) {
				throw new \DomainException('error_permission');
			}
			$this->load->model(self::MODULE);
			$settings = $this->model_extension_ocn_exchange_module_exchange->settings();
			if (!$settings['status']) {
				throw new \DomainException('text_export_disabled');
			}

			$this->load->model('extension/ocn_exchange/module/export_catalog');
			$this->load->model('extension/ocn_exchange/module/export_job');
			$catalog = $this->model_extension_ocn_exchange_module_export_catalog;
			$jobs = $this->model_extension_ocn_exchange_module_export_job;
			$post = $this->request->post;
			if ($action === 'start' || $action === 'count') {
				$filters = $this->filters($post, $catalog->options());
				$template = $action === 'start' && ($post['template'] ?? '') === '1';
				$counts = $template ? ['total' => 0, 'max_id' => 0] : $catalog->countProducts($filters);
				$result = ['total' => $counts['total']];
				if ($action === 'start') {
					if (!$template && !$counts['total']) {
						throw new \DomainException('error_empty_export');
					}
					$options = $this->format($post);
					$this->load->model('extension/ocn_exchange/module/profile');
					$profile = $this->model_extension_ocn_exchange_module_profile->label((int)($post['profile_id'] ?? 0), 'export');
					$result = $jobs->start($settings, compact('filters', 'options', 'template', 'profile') + $counts);
				}
			} else {
				$id = ($download ? $this->request->get : $post)['job'] ?? '';
				if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) {
					throw new \DomainException('error_export_job');
				}
				if ($download) {
					$jobs->download($id);
					return;
				}
				$result = $action === 'cancel' ? $jobs->cancel($id) : $jobs->step($id);
			}
			if (!empty($result['done'])) {
				$result['download'] = $this->url->link(self::ROUTE . '.download', 'user_token=' . $this->session->data['user_token'] . '&job=' . $result['job'], true);
			}
		} catch (\DomainException $error) {
			$result = ['error' => $this->language->get($error->getMessage())];
		} catch (\Throwable $error) {
			$this->log->write('OCN Exchange ' . $action . ': ' . get_class($error) . ' ' . basename($error->getFile()) . ':' . $error->getLine());
			$result = ['error' => $this->language->get('error_export_failed')];
		}
		$this->response->addHeader('Cache-Control: no-store');
		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($result));
	}

	private function filters(array $post, array $options): array {
		$out = ['entity' => $post['entity'] ?? 'products'];
		$columns = $post['columns'] ?? [];
		$out['layers'] = is_array($columns) && (in_array('options', $columns, true) || in_array('variants', $columns, true));
		if (!in_array($out['entity'], ['products','categories'], true)
			|| ($out['entity'] === 'categories' && !$this->user->hasPermission('access', 'catalog/category'))) {
			throw new \DomainException('error_permission');
		}
		foreach (['store', 'language', 'category', 'manufacturer'] as $key) {
			$value = $post[$key . '_id'] ?? '0';
			$allowed = array_column($options[$key === 'category' ? 'categories' : $key . 's'], 'id');
			if ($key === 'category' || $key === 'manufacturer') {
				$allowed[] = 0;
			}
			if (!is_string($value) || !ctype_digit($value) || !in_array((int)$value, $allowed, true)) {
				throw new \DomainException('error_export_options');
			}
			$out[$key . '_id'] = (int)$value;
		}
		foreach (['subcategories' => ['0', '1'], 'stock' => ['', 'in', 'out'], 'status' => ['', '0', '1']] as $key => $allowed) {
			$out[$key] = $post[$key] ?? $allowed[0];
			if (!in_array($out[$key], $allowed, true)) {
				throw new \DomainException('error_export_options');
			}
		}
		foreach (['name', 'model', 'sku', 'ids'] as $key) {
			$value = $post[$key] ?? '';
			if (!is_string($value) || strlen($value) > ($key === 'ids' ? 12000 : 2048)) {
				throw new \DomainException('error_export_options');
			}
			$out[$key] = trim($value);
		}
		$ids = $out['ids'] === '' ? [] : explode(',', $out['ids']);
		$out['ids'] = [];
		foreach ($ids as $id) {
			if (!preg_match('/^[1-9]\d{0,9}$/D', trim($id)) || (int)$id > 2147483647) {
				throw new \DomainException('error_export_ids');
			}
			$out['ids'][] = (int)$id;
		}
		return $out;
	}

	private function format(array $post): array {
		$columns = $post['columns'] ?? [];
		$categories = ($post['entity'] ?? '') === 'categories';
		$allowed = $categories ? ['category_id','category_path','name','parent_id','parent_path','status'] : self::COLUMNS;
		if (!is_array($columns) || !array_is_list($columns) || !in_array($categories ? 'category_id' : 'product_id', $columns, true)) {
			throw new \DomainException('error_export_options');
		}
		$header = [];
		foreach ($columns as $column) {
			if ($column === 'category' && !$this->user->hasPermission('access', 'catalog/category')) {
				throw new \DomainException('error_permission');
			}
			if (!in_array($column, $allowed, true) || isset($header[$column])) {
				throw new \DomainException('error_export_options');
			}
			$header[$column] = $this->language->get('column_' . $column);
		}
		if (!$categories) {
			$header['export_id'] = $this->language->get('column_export_id');
		}
		$format = $post['format'] ?? '';
		$delimiter = $post['delimiter'] ?? ';';
		$decimal = $post['decimal'] ?? '.';
		if (!in_array($format, ['xlsx', 'csv', 'xml', 'yml'], true) || ($categories && $format === 'yml') || !in_array($delimiter, [';', ',', 'tab'], true) || !in_array($decimal, ['.', ','], true)) {
			throw new \DomainException('error_export_options');
		}
		$writer = $post['writer'] ?? 'auto';
		if (!in_array($writer, ['auto', 'simple', 'stream'], true)) {
			throw new \DomainException('error_export_options');
		}
		return compact('header', 'format', 'delimiter', 'decimal', 'writer');
	}
}
