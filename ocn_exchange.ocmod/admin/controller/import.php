<?php
namespace Opencart\Admin\Controller\Extension\OcnExchange;

require_once __DIR__ . '/flow_actions.php';

class Import extends \Opencart\System\Engine\Controller {
	use FlowActions;
	private const ROUTE = 'extension/ocn_exchange/import';
	private const MODULE = 'extension/ocn_exchange/module/exchange';

	public function upload(): void {
		$this->handle('upload');
	}

	public function template(): void {
		$this->handle('template');
	}

	public function preview(): void {
		$this->handle('preview');
	}

	public function start(): void {
		$this->handle('start');
	}

	public function step(): void {
		$this->handle('step');
	}

	public function results(): void {
		$this->handle('results');
	}

	public function report(): void {
		$this->handle('report');
	}

	private function handle(string $action): void {
		$this->load->language(self::MODULE);
		$this->load->language('extension/ocn_exchange/module/import');
		$this->load->language('extension/ocn_exchange/module/import_check');
		foreach (['product_exchange', 'category_exchange', 'catalog_exchange', 'supplier', 'change'] as $name) {
			$this->load->language('extension/ocn_exchange/module/' . $name);
		}
		try {
			$report = in_array($action, ['report', 'template'], true);
			if ($this->request->server['REQUEST_METHOD'] !== ($report ? 'GET' : 'POST')
				|| !$this->user->hasPermission('access', self::ROUTE)
				|| !$this->user->hasPermission('access', self::MODULE)
				|| !$this->user->hasPermission('access', 'catalog/product')) {
				throw new \DomainException('error_permission');
			}
			$this->load->model(self::MODULE);
			$settings = $this->model_extension_ocn_exchange_module_exchange->settings();
			if (!$settings['status']) {
				throw new \DomainException('error_import_disabled');
			}

			$this->load->model('extension/ocn_exchange/module/import_job');
			$jobs = $this->model_extension_ocn_exchange_module_import_job;
			$data = $report ? $this->request->get : $this->request->post;
			if ($action === 'template') {
				$jobs->template($data);
				return;
			}
			if ($action === 'upload') {
				$result = $jobs->upload($this->request->files['file'] ?? [], $data, $settings);
			} else {
				$id = $data['job'] ?? '';
				$revision = $data['revision'] ?? '';
				if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id) || !is_string($revision)) {
					throw new \DomainException('error_import_job');
				}
				if ($report) {
					$jobs->report($id, $revision);
					return;
				}
				$result = $jobs->process($action, $id, $revision, $data);
				if ($action === 'results') {
					$result['report'] = $this->url->link(self::ROUTE . '.report', 'user_token=' . $this->session->data['user_token'] .
						'&job=' . $id . '&revision=' . $revision, true);
				}
			}
		} catch (\DomainException $e) {
			$result = ['error' => $this->language->get($e->getMessage())];
		} catch (\Throwable $e) {
			$this->log->write('OCN Exchange import ' . $action . ': ' . get_class($e) . ' ' . basename($e->getFile()) . ':' . $e->getLine());
			$result = ['error' => $this->language->get('error_import_internal')];
		}
		$this->response->addHeader('Cache-Control: private, no-store');
		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE));
	}
}
