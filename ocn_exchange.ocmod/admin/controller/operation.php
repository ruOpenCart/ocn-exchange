<?php
namespace Opencart\Admin\Controller\Extension\OcnExchange;

class Operation extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/ocn_exchange/operation';
	private const MODULE = 'extension/ocn_exchange/module/exchange';
	private const IMPORT = 'extension/ocn_exchange/import';

	public function preview(): void {
		$this->handle('preview');
	}

	public function confirm(): void {
		$this->handle('confirm');
	}

	public function step(): void {
		$this->handle('step');
	}

	public function pause(): void {
		$this->handle('pause');
	}

	public function resume(): void {
		$this->handle('resume');
	}

	public function cancel(): void {
		$this->handle('cancel');
	}

	public function history(): void {
		$this->handle('history');
	}

	public function report(): void {
		$this->handle('report');
	}

	private function handle(string $action): void {
		$this->load->language(self::MODULE);
		foreach (['operation', 'change', 'import_check', 'import', 'product_exchange', 'category_exchange', 'catalog_exchange'] as $name) {
			$this->load->language('extension/ocn_exchange/module/' . $name);
		}
		try {
			$report = $action === 'report';
			if ($this->request->server['REQUEST_METHOD'] !== ($report ? 'GET' : 'POST')) {
				throw new \DomainException('error_permission');
			}
			foreach ([self::ROUTE, self::MODULE, self::IMPORT, 'catalog/product'] as $route) {
				if (!$this->user->hasPermission('access', $route)) {
					throw new \DomainException('error_permission');
				}
			}
			if (in_array($action, ['confirm', 'cancel'], true) && ($this->request->post['ocn_risk_ack'] ?? '') !== '1') {
				throw new \DomainException('error_risk_ack');
			}
			$this->load->model(self::MODULE);
			$settings = $this->model_extension_ocn_exchange_module_exchange->settings();
			$this->load->model('extension/ocn_exchange/module/operation');
			$model = $this->model_extension_ocn_exchange_module_operation;
			$data = $report ? $this->request->get : $this->request->post;
			if ($report) {
				$model->report($data['operation'] ?? '');
				return;
			}
			$write = $settings['status'] && $this->user->hasPermission('modify', 'catalog/product');
			$rights = [
				'apply' => $write && $this->user->hasPermission('modify', self::IMPORT),
				'rollback' => $write && $this->user->hasPermission('modify', self::ROUTE)
			];
			if ($action === 'history') {
				$result = $model->history((int)($data['page'] ?? 1));
				foreach ($result['rows'] as &$row) {
					$this->decorate($row, $rights);
				}
				unset($row);
			} else {
				$result = $model->execute($action, $data, $rights, $settings['report_days']);
				if ($action !== 'preview') {
					$this->decorate($result, $rights);
				}
			}
		} catch (\DomainException $e) {
			$result = ['error' => $this->language->get($e->getMessage())];
		} catch (\Throwable $e) {
			$this->log->write('OCN Exchange operation ' . $action . ': ' . get_class($e) . ' ' . basename($e->getFile()) . ':' . $e->getLine());
			$result = ['error' => $this->language->get('op_failed')];
		}
		$this->response->addHeader('Cache-Control: private, no-store');
		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE));
	}

	private function decorate(array &$row, array $rights): void {
		$row['report'] = $this->url->link(self::ROUTE . '.report', 'user_token=' . $this->session->data['user_token'] . '&operation=' . $row['operation'], true);
		$row['can_rollback'] = $row['can_rollback'] && $rights['rollback'];
	}
}
