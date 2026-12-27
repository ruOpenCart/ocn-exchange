<?php
namespace Opencart\Admin\Controller\Extension\OcnExchange;

use Opencart\Admin\Model\Extension\OcnExchange\Module\Schedule as Tasks;

class Schedule extends \Opencart\System\Engine\Controller {
	public function list(): void { $this->handle('list'); }
	public function save(): void { $this->handle('save'); }
	public function toggle(): void { $this->handle('toggle'); }
	public function run(): void { $this->handle('run'); }
	public function delete(): void { $this->handle('delete'); }

	private function handle(string $action): void {
		foreach (['exchange','catalog_exchange','supplier','schedule_status'] as $name) {
			$this->load->language('extension/ocn_exchange/module/' . $name);
		}
		require_once DIR_EXTENSION . 'ocn_exchange/admin/model/module/schedule.php';
		try {
			if ($this->request->server['REQUEST_METHOD'] !== 'POST') throw new \DomainException('error_permission');
			$result = (new Tasks($this->registry))->manage($action, $this->request->post);
		} catch (\Throwable $e) {
			$result = ['error'=>$this->language->get(Tasks::reason($e))];
		}
		$this->response->addHeader('Cache-Control: private, no-store');
		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($result));
	}
}
