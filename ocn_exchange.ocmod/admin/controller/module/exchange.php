<?php
namespace Opencart\Admin\Controller\Extension\OcnExchange\Module;

use Opencart\System\Library\Extension\OcnExchange\Kit\Package;

require_once DIR_EXTENSION . 'ocn_exchange/system/library/kit/package.php';

class Exchange extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/ocn_exchange/module/exchange';
	private const MAX_DAYS = ['file_days' => 30, 'report_days' => 365, 'snapshot_days' => 365];

	private const API = ['status','products_read','products_write','orders_read','customers_read'];

	private function apiAdmin(): bool {
		return $this->user->hasPermission('modify', 'user/user_permission') && $this->user->hasPermission('modify', self::ROUTE);
	}

	public function install(): void {
		if (($this->request->get['route'] ?? '') === 'extension/module.install' && $this->user->hasPermission('modify', 'extension/module')) {
			$this->load->model(self::ROUTE);
			$this->model_extension_ocn_exchange_module_exchange->install();
		}
	}

	public function uninstall(): void {
		if (($this->request->get['route'] ?? '') === 'extension/module.uninstall' && $this->user->hasPermission('modify', 'extension/module')) {
			$this->load->model(self::ROUTE);
			$this->model_extension_ocn_exchange_module_exchange->uninstall();
		}
	}

	public function index(): void {
		if (!$this->user->hasPermission('access', self::ROUTE)) {
			$this->load->controller('error/permission');
			return;
		}

		$this->load->language(self::ROUTE);
		$this->load->language('extension/ocn_exchange/module/catalog_exchange');
		$this->document->setTitle($this->language->get('heading_title'));
		$token = 'user_token=' . $this->session->data['user_token'];
		$data['back'] = $this->url->link('marketplace/extension', $token . '&type=module');
		$data['save'] = $this->url->link(self::ROUTE . '.save', $token);
		$data['breadcrumbs'] = [
			['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $token)],
			['text' => $this->language->get('text_extension'), 'href' => $data['back']],
			['text' => $this->language->get('heading_title'), 'href' => $this->url->link(self::ROUTE, $token)]
		];

		$data['can_modify'] = $this->user->hasPermission('modify', self::ROUTE);
		if ($data['can_modify']) {
			// Kit updates extension_install.version only after the package schema is ready.
			try {
				$this->load->model('extension/ocn_exchange/module/upgrade');
				$this->model_extension_ocn_exchange_module_upgrade->run();
			} catch (\Throwable $error) {
				$this->log->write('OCN Exchange upgrade failed: ' . get_class($error) . ' ' . basename($error->getFile()) . ':' . $error->getLine());
				$data['upgrade_error'] = $this->language->get('error_upgrade');
				$data['ocn_notice'] = (require DIR_EXTENSION . 'ocn_exchange/system/library/kit/notice.php')((string)$this->config->get('config_language_admin'));
				$data['header'] = $this->load->controller('common/header');
				$data['column_left'] = $this->load->controller('common/column_left');
				$data['footer'] = $this->load->controller('common/footer');
				$this->response->setOutput($this->load->view(self::ROUTE, $data));
				return;
			}
			$this->load->model('extension/ocn_exchange/kit/setup');
			$this->model_extension_ocn_exchange_kit_setup->ensure();
		}
		$this->load->model(self::ROUTE);
		$model = $this->model_extension_ocn_exchange_module_exchange;
		$data['settings'] = $model->settings();
		if ($this->apiAdmin()) {
			foreach (self::API as $key) $data['api_flags'][$key] = (int)$this->config->get('module_ocn_exchange_api_' . $key);
		}
		$import = 'extension/ocn_exchange/import';
		$data['can_import'] = $this->user->hasPermission('access', $import) && $this->user->hasPermission('access', 'catalog/product');
		$operation = 'extension/ocn_exchange/operation';
		$data['can_history'] = $data['can_import'] && $this->user->hasPermission('access', $operation);
		$write = $data['can_history'] && $data['settings']['status'] && $this->user->hasPermission('modify', 'catalog/product');
		$data['can_apply'] = $write && $this->user->hasPermission('modify', $import);
		$data['can_products'] = $this->user->hasPermission('access', 'catalog/product');
		$data['can_categories'] = $this->user->hasPermission('access', 'catalog/category');
		$data['can_downloads'] = $this->user->hasPermission('access', 'catalog/download');
		$data['can_apply_categories'] = $data['can_apply'] && $data['can_categories'] && $this->user->hasPermission('modify', 'catalog/category');
		$data['can_profiles'] = $this->user->hasPermission('access', 'extension/ocn_exchange/profile');
		foreach (['list', 'save', 'delete'] as $action) {
			$data['profile_urls'][$action] = $this->url->link('extension/ocn_exchange/profile.' . $action, $token);
		}
		$this->load->language('extension/ocn_exchange/module/schedule');
		$data['can_schedule'] = $data['can_import'] && $data['can_profiles'] && $data['settings']['status']
			&& $this->user->hasPermission('access', 'extension/ocn_exchange/schedule')
			&& $this->user->hasPermission('modify', 'extension/ocn_exchange/schedule')
			&& $this->user->hasPermission('modify', $import);
		if ($data['can_schedule']) {
			$data['schedule_cli'] = 'php "' . DIR_EXTENSION . 'ocn_exchange/system/schedule.php"';
			foreach (['list','save','toggle','run','delete'] as $action) {
				$data['schedule_urls'][$action] = $this->url->link('extension/ocn_exchange/schedule.' . $action, $token);
			}
		}
		$data['can_rollback'] = $write && $this->user->hasPermission('modify', $operation);
		foreach (['preview', 'confirm', 'step', 'pause', 'resume', 'cancel', 'history'] as $action) {
			$data['operation_urls'][$action] = $this->url->link($operation . '.' . $action, $token);
		}
		if ($data['can_import'] && $data['settings']['status']) {
			foreach (['upload', 'preview', 'start', 'step', 'results', 'report', 'template'] as $action) {
				$data['import_urls'][$action] = $this->url->link($import . '.' . $action, $token);
			}
		}
		$export = 'extension/ocn_exchange/export';
		$data['can_export'] = $this->user->hasPermission('access', $export) && $this->user->hasPermission('access', 'catalog/product');
		if (($data['can_import'] || $data['can_export']) && $data['settings']['status']) {
			$this->load->model('extension/ocn_exchange/module/export_catalog');
			$data['export_options'] = $this->model_extension_ocn_exchange_module_export_catalog->options();
			foreach (['count', 'start', 'step', 'cancel'] as $action) {
				$data['export_urls'][$action] = $this->url->link($export . '.' . $action, $token);
			}
		}
		$data['max_days'] = self::MAX_DAYS;
		$data['environment'] = $model->environment();
		$this->load->model('extension/ocn_exchange/kit/version');
		$data['version_panel'] = $this->model_extension_ocn_exchange_kit_version->panel(self::ROUTE);
		$data['exchange_revision'] = Package::current()->version();
		if ($data['can_import'] && $data['can_profiles'] && $data['settings']['status'] && $this->user->hasPermission('modify', $import)) {
			$this->load->language('extension/ocn_exchange/module/flow');
			$data['flow_url'] = $this->url->link($import . '.flow', $token);
			require_once DIR_EXTENSION . 'ocn_exchange/system/library/exchange/flow_blocks.php';
			$data['flow_plugins'] = \Ocn\Exchange\FlowBlocks::labels((string)$this->config->get('config_language_admin'));
			$data['flow_i18n'] = $this->language->get('flow_labels');
			$data['flow_panel'] = $this->load->view('extension/ocn_exchange/module/flow', $data);
		}

		$data['ocn_notice'] = (require DIR_EXTENSION . 'ocn_exchange/system/library/kit/notice.php')((string)$this->config->get('config_language_admin'));
		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');
		$this->response->setOutput($this->load->view(self::ROUTE, $data));
	}

	public function save(): void {
		$this->load->language(self::ROUTE);
		$json = [];

		if ($this->request->server['REQUEST_METHOD'] !== 'POST' || !$this->user->hasPermission('access', self::ROUTE) || !$this->user->hasPermission('modify', self::ROUTE)) {
			$json['error']['warning'] = $this->language->get('error_permission');
		} else {
			$post = $this->request->post;
			$settings = [];

			if (!in_array($post['status'] ?? null, ['0', '1'], true)) {
				$json['error']['status'] = $this->language->get('error_status');
			} else {
				$settings['status'] = (int)$post['status'];
			}

			foreach (self::MAX_DAYS as $key => $max) {
				$value = $post[$key] ?? '';
				if (!is_string($value) || !preg_match('/^[1-9][0-9]{0,2}$/D', $value) || (int)$value > $max) {
					$json['error'][$key] = sprintf($this->language->get('error_days'), $max);
				} else {
					$settings[$key] = (int)$value;
				}
			}

			if (isset($post['api_form'])) {
				$api = [];
				foreach (self::API as $key) $api['module_ocn_exchange_api_' . $key] = (int)(($post['api_' . $key] ?? '') === '1');
				if (!$this->apiAdmin() || ($api['module_ocn_exchange_api_status'] && ($post['api_ack'] ?? '') !== '1')
					|| ($api['module_ocn_exchange_api_products_write'] && !$api['module_ocn_exchange_api_products_read'])) {
					$json['error']['warning'] = $this->language->get('api_warning');
					$this->response->addHeader('Content-Type: application/json');
					$this->response->setOutput(json_encode($json));
					return;
				}
			}
			if (isset($json['error'])) {
				$json['error']['warning'] = $this->language->get('error_settings');
			} else {
				$this->load->model(self::ROUTE);
				$this->model_extension_ocn_exchange_module_exchange->save($settings);
				if (isset($api)) {
					$this->load->model('setting/setting');
					$this->model_setting_setting->editSetting('module_ocn_exchange_api', $api);
				}
				$json['success'] = $this->language->get('text_success');
			}
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	public function release(): void {
		$this->load->model('extension/ocn_exchange/kit/version');
		$this->model_extension_ocn_exchange_kit_version->endpoint(self::ROUTE);
	}
}
