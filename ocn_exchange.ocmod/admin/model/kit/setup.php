<?php
namespace Opencart\Admin\Model\Extension\OcnExchange\Kit;

use Opencart\System\Library\Extension\OcnExchange\Kit\Package;

require_once DIR_EXTENSION . 'ocn_exchange/system/library/kit/package.php';

/**
 * Installation steps every OCN package shares. All of them are idempotent:
 * install() runs from the package's install(), ensure() on each open of its editor,
 * so files replaced in place (an update, a migration from an older ZIP) finish their setup without reinstalling.
 *
 * $options:
 *   'legacy_kinds' => ['slider']   history kinds written before the package column existed, adopted by this package.
 */
class Setup extends \Opencart\System\Engine\Model {
	public const MENU_TRIGGER = 'admin/view/common/column_left/before';

	public function install(array $options = []): void {
		$this->load->model('extension/ocn_exchange/kit/settings_history');
		$this->model_extension_ocn_exchange_kit_settings_history->setup();
		$this->model_extension_ocn_exchange_kit_settings_history->adopt($options['legacy_kinds'] ?? []);
		$this->registerMenu();
		$this->syncInstall();
	}

	/** Removes this package's event and its own history rows. Shared tables and the backup key remain. */
	public function uninstall(): void {
		$this->load->model('setting/event');
		$this->model_setting_event->deleteEventByCode($this->menuEvent());
		$this->load->model('extension/ocn_exchange/kit/settings_history');
		$this->model_extension_ocn_exchange_kit_settings_history->remove();
	}

	/** Cheap check for the editor: finishes setup after files were replaced without reinstalling. */
	public function ensure(array $options = []): void {
		$package = Package::current();
		$this->load->model('setting/extension');
		$install = $this->model_setting_extension->getInstallByCode($package->code());
		$this->load->model('setting/event');
		$menu = !$package->menu() || $this->model_setting_event->getEventByCode($this->menuEvent());

		if ($menu && $install && $install['version'] === $package->rawVersion()) {
			return;
		}

		$this->install($options);
	}

	public function menuEvent(): string {
		return Package::current()->code() . '_ocn_menu';
	}

	private function registerMenu(): void {
		$package = Package::current();
		$this->load->model('setting/event');
		$this->model_setting_event->deleteEventByCode($this->menuEvent());

		if (!$package->menu()) {
			return;
		}

		// After AI Simple 4.1.6.0 (sort order 0), which appends its own OCN section without looking for one.
		$this->model_setting_event->addEvent([
			'code'        => $this->menuEvent(),
			'description' => $package->name() . ': OCN admin menu',
			'trigger'     => self::MENU_TRIGGER,
			'action'      => 'extension/' . $package->code() . '/kit/menu',
			'status'      => 1,
			'sort_order'  => 10
		]);
	}

	/**
	 * Keeps the installer record in step with the files: version and description after an in-place update or migration.
	 * Never creates a record; a package copied without the installer stays unregistered.
	 */
	private function syncInstall(): void {
		$package = Package::current();
		$this->load->model('setting/extension');
		$install = $this->model_setting_extension->getInstallByCode($package->code());

		if (!$install || $install['version'] === $package->rawVersion() || $package->rawVersion() === '') {
			return;
		}

		$this->db->query("UPDATE `" . DB_PREFIX . "extension_install` SET `name` = '" . $this->db->escape($package->name()) . "', `version` = '" . $this->db->escape($package->rawVersion()) . "' WHERE `extension_install_id` = " . (int)$install['extension_install_id']);
	}
}
