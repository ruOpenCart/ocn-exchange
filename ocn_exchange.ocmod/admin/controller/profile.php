<?php
namespace Opencart\Admin\Controller\Extension\OcnExchange;

class Profile extends \Opencart\System\Engine\Controller {
	public function list(): void {
		$this->handle('list');
	}

	public function save(): void {
		$this->handle('save');
	}

	public function delete(): void {
		$this->handle('delete');
	}

	private function handle(string $action): void {
		$this->load->language('extension/ocn_exchange/module/exchange');
		$this->load->language('extension/ocn_exchange/module/catalog_exchange');
		$this->load->language('extension/ocn_exchange/module/supplier');
		try {
			if ($this->request->server['REQUEST_METHOD'] !== 'POST'
				|| !$this->user->hasPermission('access', 'extension/ocn_exchange/module/exchange')
				|| !$this->user->hasPermission('access', 'extension/ocn_exchange/profile')) {
				throw new \DomainException('error_permission');
			}
			$this->load->model('extension/ocn_exchange/module/profile');
			$model = $this->model_extension_ocn_exchange_module_profile;
			$data = $this->request->post;
			$id = (int)($data['id'] ?? 0);
			if (($action === 'delete' || ($action === 'save' && $id)) && ($data['ocn_risk_ack'] ?? '') !== '1') {
				throw new \DomainException('error_risk_ack');
			}
			if ($action === 'save') {
				$name = html_entity_decode((string)($data['name'] ?? ''), ENT_COMPAT, 'UTF-8');
				$json = html_entity_decode((string)($data['settings'] ?? ''), ENT_COMPAT, 'UTF-8');
				$id = $model->save($id, $name, $data['kind'] ?? '', json_decode($json, true, 8) ?? []);
			} elseif ($action === 'delete') {
				$model->delete($id);
			}
			$result = ['profiles' => $model->all(), 'id' => $id];
		} catch (\DomainException $e) {
			$result = ['error' => $this->language->get($e->getMessage())];
		} catch (\Throwable $e) {
			$result = ['error' => $this->language->get('catalog_profile_invalid')];
		}
		$this->response->addHeader('Cache-Control: private, no-store');
		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($result));
	}
}
