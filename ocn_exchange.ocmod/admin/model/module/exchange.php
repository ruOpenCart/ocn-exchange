<?php
namespace Opencart\Admin\Model\Extension\OcnExchange\Module;

use Opencart\System\Library\Extension\OcnExchange\Kit\Package;

require_once DIR_EXTENSION . 'ocn_exchange/system/library/kit/package.php';

class Exchange extends \Opencart\System\Engine\Model {
	private const CODE = 'module_exchange';
	private const DEFAULTS = ['status' => 0, 'file_days' => 1, 'report_days' => 30, 'snapshot_days' => 14];

	public function install(): void {
		$this->load->model('extension/ocn_exchange/module/api');
		$this->model_extension_ocn_exchange_module_api->install();
		$this->load->model('extension/ocn_exchange/kit/setup');
		$this->model_extension_ocn_exchange_kit_setup->install();
		$this->load->model('extension/ocn_exchange/module/export_job');
		$this->model_extension_ocn_exchange_module_export_job->install();
		$this->load->model('extension/ocn_exchange/module/import_job');
		$this->model_extension_ocn_exchange_module_import_job->install();
		$this->load->model('extension/ocn_exchange/module/operation');
		$this->model_extension_ocn_exchange_module_operation->install();
		$this->load->model('extension/ocn_exchange/module/profile');
		$this->model_extension_ocn_exchange_module_profile->install();
		$this->load->model('user/user_group');
		foreach (['extension/ocn_exchange/export', 'extension/ocn_exchange/import', 'extension/ocn_exchange/operation', 'extension/ocn_exchange/profile', 'extension/ocn_exchange/schedule'] as $permission) {
			if (!$this->user->hasPermission('access', $permission)) {
				$this->model_user_user_group->addPermission($this->user->getGroupId(), 'access', $permission);
			}
		}
		foreach (['extension/ocn_exchange/import', 'extension/ocn_exchange/operation', 'extension/ocn_exchange/schedule'] as $permission) {
			if (!$this->user->hasPermission('modify', $permission)) {
				$this->model_user_user_group->addPermission($this->user->getGroupId(), 'modify', $permission);
			}
		}
		$this->load->model('setting/setting');
		if (!$this->model_setting_setting->getSetting(self::CODE)) {
			$this->save(self::DEFAULTS);
		}
	}

	public function uninstall(): void {
		require_once __DIR__ . '/schedule.php';
		require_once __DIR__ . '/flow_store.php';
		Schedule::purge();
		FlowStore::purge();
		$this->load->model('extension/ocn_exchange/kit/setup');
		$this->model_extension_ocn_exchange_kit_setup->uninstall();
		$this->load->model('extension/ocn_exchange/module/export_job');
		$this->model_extension_ocn_exchange_module_export_job->uninstall();
		$this->load->model('extension/ocn_exchange/module/import_job');
		$this->model_extension_ocn_exchange_module_import_job->uninstall();
		$this->load->model('extension/ocn_exchange/module/operation');
		$this->model_extension_ocn_exchange_module_operation->uninstall();
		$this->load->model('extension/ocn_exchange/module/profile');
		$this->model_extension_ocn_exchange_module_profile->uninstall();
		$this->load->model('setting/setting');
		$this->model_setting_setting->deleteSetting(self::CODE);
		$this->model_setting_setting->deleteSetting('module_ocn_exchange_api');
		$this->load->model('extension/ocn_exchange/module/api');
		$this->model_extension_ocn_exchange_module_api->uninstall();
		$this->load->model('user/user_group');
		$route = 'extension/ocn_exchange/module/exchange';
		foreach ($this->model_user_user_group->getUserGroups() as $group) {
			$permissions = json_decode($group['permission'], true);
			foreach (['access', 'modify'] as $type) {
				foreach ([$route, 'extension/ocn_exchange/export', 'extension/ocn_exchange/import', 'extension/ocn_exchange/operation', 'extension/ocn_exchange/profile', 'extension/ocn_exchange/schedule'] as $permission) {
					if (in_array($permission, $permissions[$type] ?? [], true)) {
						$this->model_user_user_group->removePermission((int)$group['user_group_id'], $type, $permission);
					}
				}
			}
		}
	}

	public function settings(): array {
		$this->load->model('setting/setting');
		$data = $this->model_setting_setting->getSetting(self::CODE);
		$settings = self::DEFAULTS;
		foreach ($settings as $key => $default) {
			$settings[$key] = (int)($data[self::CODE . '_' . $key] ?? $default);
		}
		return $settings;
	}

	public function save(array $settings): void {
		$data = [];
		foreach (self::DEFAULTS as $key => $default) {
			$data[self::CODE . '_' . $key] = (int)$settings[$key];
		}
		$this->load->model('setting/setting');
		$this->model_setting_setting->editSetting(self::CODE, $data);
	}

	public function environment(): array {
		$rows = [];
		$add = static function(string $key, string $value, string $status) use (&$rows): void {
			$rows[] = compact('key', 'value', 'status');
		};
		$package = Package::current();
		$check = $package->check();
		foreach (['php', 'opencart'] as $key) {
			$item = $check[$key];
			$add($key, $item['current'] . ' (≥ ' . $item['min'] . ')', match ($item['status']) {
				'ok', 'tested' => 'ok',
				'untested' => 'warning',
				default => 'error'
			});
		}

		$lib = DIR_EXTENSION . 'ocn_exchange/system/library/';
		$kit = json_decode((string)@file_get_contents($lib . 'kit/kit.json'), true);
		$add('kit', $kit['version'] ?? '—', ($kit['package'] ?? '') === 'ocn_exchange' ? 'ok' : 'error');
		$extensions = ['mbstring', 'iconv', 'zip', 'libxml', 'SimpleXML', 'xmlreader', 'xmlwriter', 'zlib'];
		$missing = array_filter($extensions, static fn($ext) => !extension_loaded($ext));
		$add('extensions', implode(', ', $missing ?: $extensions), $missing ? 'error' : 'ok');

		$deps = ['SimpleXLSX', 'SimpleXLSXEx', 'SimpleXLSXGen'];
		$missing = array_filter($deps, static fn($name) => !is_file($lib . 'exchange/deps/' . $name . '.php'));
		$add('dependencies', implode(', ', $missing ?: $deps), $missing ? 'error' : 'ok');

		$limit = trim((string)ini_get('memory_limit'));
		$bytes = (int)$limit * match (strtolower(substr($limit, -1))) {
			'g' => 1073741824, 'm' => 1048576, 'k' => 1024, default => 1
		};
		$add('memory', $limit, $limit === '-1' || $bytes >= 134217728 ? 'ok' : 'warning');

		$storage = realpath(DIR_STORAGE);
		$public = realpath(DIR_OPENCART);
		$inside = $storage && $public && str_starts_with(strtolower($storage . DIRECTORY_SEPARATOR), strtolower($public . DIRECTORY_SEPARATOR));
		$add('storage', 'DIR_STORAGE', !$storage || !is_writable($storage) ? 'error' : ($inside ? 'warning' : 'ok'));

		$table = $this->db->escape(DB_PREFIX . 'product');
		$result = $this->db->query("SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . $table . "'");
		$engine = $result->row['engine'] ?? '—';
		$add('database', $engine, strcasecmp($engine, 'InnoDB') === 0 ? 'ok' : 'error');
		return $rows;
	}
}
