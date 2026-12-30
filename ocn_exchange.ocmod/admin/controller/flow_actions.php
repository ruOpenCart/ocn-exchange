<?php
namespace Opencart\Admin\Controller\Extension\OcnExchange;

use Opencart\Admin\Model\Extension\OcnExchange\Module\FlowRunner;
use Opencart\Admin\Model\Extension\OcnExchange\Module\FlowStore;

trait FlowActions {
	public function flow(): void {
		foreach (['exchange','import','import_check','product_exchange','category_exchange','catalog_exchange','supplier','schedule','flow'] as $name) {
			$this->load->language('extension/ocn_exchange/module/' . $name);
		}
		try {
			if ($this->request->server['REQUEST_METHOD'] !== 'POST'
				|| !$this->user->hasPermission('access', self::MODULE)
				|| !$this->user->hasPermission('access', self::ROUTE)
				|| !$this->user->hasPermission('modify', self::ROUTE)
				|| !$this->user->hasPermission('access', 'extension/ocn_exchange/profile')
				|| !$this->user->hasPermission('access', 'catalog/product')) {
				throw new \DomainException('error_permission');
			}
			$this->load->model(self::MODULE);
			$settings = $this->model_extension_ocn_exchange_module_exchange->settings();
			if (!$settings['status']) throw new \DomainException('error_import_disabled');

			$data = json_decode(html_entity_decode($this->request->post['payload'] ?? '', ENT_QUOTES, 'UTF-8'), true, 16, JSON_THROW_ON_ERROR);
			$action = $data['action'] ?? '';
			require_once DIR_EXTENSION . 'ocn_exchange/admin/model/module/flow_store.php';
			$store = new FlowStore($this->registry);
			if (!in_array($action, ['run','preview'], true)) {
				$result = $store->manage($action, $data);
				if ($action === 'list') {
					$this->load->model('extension/ocn_exchange/module/profile');
					$result['profiles'] = $this->model_extension_ocn_exchange_module_profile->all();
				}
			} else {
				$full = $action === 'run';
				$graph = $data['graph'] ?? [];
				if ($full && !empty($data['id'])) {
					$current = $store->manage('load', ['id'=>$data['id']])['flow'];
					if (($data['revision'] ?? null) !== $current['revision']) throw new \DomainException('flow_stale');
					$graph = $current['graph'];
				}
				$files = [];
				foreach ($this->request->files as $key => $file) {
					if (!str_starts_with($key, 'file_') || (int)$file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
						throw new \DomainException('flow_input');
					}
					$files[substr($key, 5)] = $file;
				}
				require_once DIR_EXTENSION . 'ocn_exchange/admin/model/module/flow_runner.php';
				$runner = new FlowRunner($this->registry);
				$result = $runner->run($graph, $files, $settings, $data['sample'] ?? 10, $full, ($data['confirm_images'] ?? '') === '1');
				try {
					if (isset($current)) $store->record($data['id'], $current['revision'], $result);
					if (isset($result['download'])) {
						header('Content-Type: application/octet-stream');
						header('Cache-Control: no-store');
						header('Content-Disposition: attachment; filename="exchange.' . $result['format'] . '"');
						readfile($result['download']);
						return;
					}
				} finally {
					if (isset($result['download'])) unlink($result['download']);
				}
			}
			$json = json_encode($result, JSON_THROW_ON_ERROR);
		} catch (\Throwable $error) {
			if (!$error instanceof \DomainException) {
				$this->log->write('OCN Exchange flow failure ' . get_class($error) . ' ' . basename($error->getFile()) . ':' . $error->getLine());
			}
			$key = $error instanceof \DomainException ? $error->getMessage() : 'flow_input';
			$message = $this->language->get($key);
			$json = json_encode(['error'=>$message !== $key ? $message : $this->language->get('flow_input'), 'node'=>isset($runner) ? $runner->errorNode() : '']);
		}
		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput($json);
	}
}
