<?php
namespace Opencart\Admin\Model\Extension\OcnExchange\Kit;

use Opencart\System\Library\Extension\OcnExchange\Kit\Package;
use Opencart\System\Library\Extension\OcnExchange\Kit\Risk;

require_once DIR_EXTENSION . 'ocn_exchange/system/library/kit/package.php';
require_once DIR_EXTENSION . 'ocn_exchange/system/library/kit/risk.php';

/**
 * Change history and signed backups of one package's settings.
 *
 * The tables are shared by every OCN package and by AI Simple. They are created with CREATE TABLE IF NOT EXISTS
 * and changed only by adding columns. Each package reads and writes rows with its own code in `package`.
 *
 * $source describes where the settings live:
 *   ['type' => 'module', 'code' => 'ocn_slider.slider']   instances of a module, id is module_id;
 *   ['type' => 'setting', 'group' => 'module_example', 'stores' => true]   a setting group, id is store_id
 *   (with 'stores' => false only store 0 is accepted).
 * Optional: 'ignore' => [keys excluded from history and restore], 'validate' => fn(array $data, int $id): array errors,
 * 'write' => fn(array $data, int $id): void instead of the standard save.
 */
class SettingsHistory extends \Opencart\System\Engine\Model {
	public const TABLE = 'ocn_settings_history';
	public const KEY_TABLE = 'ocn_backup_key';

	public function setup(): void {
		$table = DB_PREFIX . self::TABLE;
		$this->db->query("CREATE TABLE IF NOT EXISTS `" . $table . "` (
			`record_id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
			`package` VARCHAR(64) NOT NULL DEFAULT '',
			`scope` VARCHAR(64) NOT NULL, `category` VARCHAR(12) NOT NULL,
			`author` VARCHAR(128) NOT NULL, `created` DATETIME NOT NULL, `payload` MEDIUMTEXT NOT NULL,
			INDEX `lookup_scope` (`scope`, `category`, `record_id`),
			INDEX `lookup_package` (`package`, `scope`, `category`, `record_id`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

		// Tables created by AI Simple 4.1.6.0 and older packages have no package column.
		if (!$this->db->query("SHOW COLUMNS FROM `" . $table . "` LIKE 'package'")->num_rows) {
			$this->db->query("ALTER TABLE `" . $table . "` ADD COLUMN `package` VARCHAR(64) NOT NULL DEFAULT '' AFTER `record_id`, ADD INDEX `lookup_package` (`package`, `scope`, `category`, `record_id`)");
		}
	}

	/** Rows written for this package's kinds before the package column existed become the package's rows. */
	public function adopt(array $kinds): void {
		$this->setup();
		$code = $this->db->escape($this->code());

		foreach ($kinds as $kind) {
			if (is_string($kind) && preg_match('/^[a-z0-9_]{1,40}$/D', $kind)) {
				$this->db->query("UPDATE `" . DB_PREFIX . self::TABLE . "` SET `package` = '" . $code . "' WHERE `package` = '' AND `scope` LIKE '" . $this->db->escape($kind) . ":%'");
			}
		}
	}

	/** Removes this package's history and backups only. Tables and the backup key stay for other packages. */
	public function remove(): void {
		if ($this->db->query("SHOW TABLES LIKE '" . $this->db->escape(DB_PREFIX . self::TABLE) . "'")->num_rows) {
			$this->setup();
			$this->db->query("DELETE FROM `" . DB_PREFIX . self::TABLE . "` WHERE `package` = '" . $this->db->escape($this->code()) . "'");
		}
	}

	public function read(string $kind, int $id, array $source): array {
		if ($source['type'] === 'setting') {
			$this->load->model('setting/setting');
			$data = $this->model_setting_setting->getSetting($source['group'], $id);
		} else {
			$this->load->model('setting/module');
			$data = $id ? $this->model_setting_module->getModule($id) : [];
		}

		foreach ($source['ignore'] ?? [] as $key) {
			unset($data[$key]);
		}

		return is_array($data) ? $data : [];
	}

	public function record(string $kind, int $id, array $before, array $source): void {
		$changes = $this->changes($before, $this->read($kind, $id, $source));

		if ($changes) {
			$this->setup();
			$this->insert($kind . ':' . $id, 'history', $changes);
		}
	}

	/** JSON endpoint for settings-history.js. The caller's route must grant modify permission. */
	public function handle(string $kind, array $source): void {
		$this->response->addHeader('Content-Type: application/json; charset=utf-8');
		$this->response->addHeader('Cache-Control: no-store');
		$this->load->language('extension/ocn_exchange/kit/settings_history', 'ocn_exchange_history');

		try {
			$post = $this->request->post;
			$action = $post['action'] ?? '';
			$id = filter_var($post['id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2147483647]]);
			$route = explode('.', (string)($this->request->get['route'] ?? ''))[0];

			if ($this->request->server['REQUEST_METHOD'] !== 'POST' || !$this->user->hasPermission('modify', $route) || $id === false || ($post['kind'] ?? '') !== $kind || !$this->valid($id, $source)) {
				throw new \InvalidArgumentException();
			}

			if (in_array($action, ['clear', 'delete', 'deleteAll', 'restore', 'import'], true) && !Risk::acknowledged($this->request)) {
				$this->response->setOutput(json_encode(['error' => $this->language->get('ocn_exchange_history_error_risk')]));

				return;
			}

			$this->load->language($route);
			$current = $this->read($kind, $id, $source);
			$this->setup();
			$scope = $this->db->escape($kind . ':' . $id);
			$own = "`package` = '" . $this->db->escape($this->code()) . "' AND `scope` = '" . $scope . "'";
			$record = max(0, (int)($post['record'] ?? 0));
			$where = $own . " AND `category` = 'backup' AND `record_id` = " . $record;

			if (in_array($action, ['restore', 'delete', 'download'], true)) {
				$payload = $this->db->query("SELECT `payload` FROM `" . DB_PREFIX . self::TABLE . "` WHERE " . $where)->row['payload'] ?? '';
				$data = json_decode($payload, true, 64, JSON_THROW_ON_ERROR);
			}

			switch ($action) {
				case 'list':
					break;
				case 'clear':
					$this->db->query("DELETE FROM `" . DB_PREFIX . self::TABLE . "` WHERE " . $own . " AND `category` = 'history'");
					break;
				case 'backup':
					$this->insert($kind . ':' . $id, 'backup', $current);
					break;
				case 'deleteAll':
					$this->db->query("DELETE FROM `" . DB_PREFIX . self::TABLE . "` WHERE " . $own . " AND `category` = 'backup'");
					break;
				case 'delete':
					$this->db->query("DELETE FROM `" . DB_PREFIX . self::TABLE . "` WHERE " . $where);
					break;
				case 'download':
					$export = ['scope' => $kind . ':' . $id, 'package' => $this->code(), 'settings' => $data, 'signature' => $this->sign($kind . ':' . $id, $data)];
					$this->response->addHeader('Content-Disposition: attachment; filename="ocn-' . $kind . '-' . $id . '-' . $record . '.json"');
					$this->response->setOutput(json_encode($export, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

					return;
				case 'import':
				case 'restore':
					if ($action === 'import') {
						$data = $this->import($kind . ':' . $id);
					}

					foreach ($source['ignore'] ?? [] as $key) {
						unset($data[$key]);
					}

					if (!is_array($data)) {
						throw new \InvalidArgumentException();
					}

					if ($data !== $current) {
						$errors = isset($source['validate']) ? ($source['validate'])($data, $id) : [];

						if ($errors) {
							$this->response->setOutput(json_encode(['error' => implode(' ', $errors)]));

							return;
						}

						$this->insert($kind . ':' . $id, 'backup', $current);
						$this->write($data, $id, $source);
						$this->record($kind, $id, $current, $source);
					}
					break;
				default:
					throw new \InvalidArgumentException();
			}

			$result = $this->listing($kind . ':' . $id, $source['type'] === 'setting' ? $source['group'] : '');

			if ($action !== 'list') {
				$result['success'] = $this->language->get('ocn_exchange_history_text_done');
			}
		} catch (\Throwable $e) {
			$result = ['error' => $this->language->get('ocn_exchange_history_error_action')];
		}

		$this->response->setOutput(json_encode($result));
	}

	private function code(): string {
		return Package::current()->code();
	}

	private function write(array $data, int $id, array $source): void {
		if (isset($source['write'])) {
			($source['write'])($data, $id);
		} elseif ($source['type'] === 'setting') {
			$this->load->model('setting/setting');
			$this->model_setting_setting->editSetting($source['group'], $data, $id);
		} else {
			$this->load->model('setting/module');
			$this->model_setting_module->editModule($id, $data);
		}
	}

	private function valid(int $id, array $source): bool {
		if ($source['type'] === 'setting') {
			return !$id || (!empty($source['stores']) && $this->db->query("SELECT `store_id` FROM `" . DB_PREFIX . "store` WHERE `store_id` = " . $id)->num_rows);
		}

		return $id && $this->db->query("SELECT `module_id` FROM `" . DB_PREFIX . "module` WHERE `module_id` = " . $id . " AND `code` = '" . $this->db->escape($source['code']) . "'")->num_rows;
	}

	private function changes(array $before, array $after, string $prefix = ''): array {
		$diff = [];

		foreach (array_keys($before + $after) as $key) {
			$a = $before[$key] ?? null;
			$b = $after[$key] ?? null;

			if ($a === $b || $key === 'module_id') {
				continue;
			}

			$field = $prefix . $key;

			if (is_array($a) || is_array($b)) {
				array_push($diff, ...$this->changes((array)$a, (array)$b, $field . '.'));
			} else {
				$diff[] = ['field' => $field, 'before' => $a, 'after' => $b];
			}
		}

		return $diff;
	}

	private function insert(string $scope, string $category, array $payload): void {
		$this->db->query("INSERT INTO `" . DB_PREFIX . self::TABLE . "` SET `package` = '" . $this->db->escape($this->code()) . "', `scope` = '" . $this->db->escape($scope) . "', `category` = '" . $this->db->escape($category) . "', `author` = '" . $this->db->escape((string)$this->user->getUserName()) . "', `created` = NOW(), `payload` = '" . $this->db->escape(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) . "'");
	}

	/** One secret per installation, shared with AI Simple so exports made before the package was separated still import. */
	private function sign(string $scope, array $data): string {
		$table = DB_PREFIX . self::KEY_TABLE;
		$this->db->query("CREATE TABLE IF NOT EXISTS `" . $table . "` (`id` TINYINT PRIMARY KEY, `secret` CHAR(64) NOT NULL) ENGINE=InnoDB");
		$this->db->query("INSERT IGNORE INTO `" . $table . "` VALUES (1, '" . bin2hex(random_bytes(32)) . "')");
		$secret = $this->db->query("SELECT `secret` FROM `" . $table . "` WHERE `id` = 1")->row['secret'] ?? '';

		if (!$secret) {
			throw new \RuntimeException('Missing backup key');
		}

		return hash_hmac('sha256', $scope . "\n" . json_encode($data, JSON_THROW_ON_ERROR), $secret);
	}

	private function import(string $scope): array {
		$file = $this->request->files['file'] ?? [];

		if ((int)($file['error'] ?? 1) !== UPLOAD_ERR_OK || $file['size'] > 1048576 || !is_uploaded_file($file['tmp_name'])) {
			throw new \InvalidArgumentException();
		}

		$export = json_decode(file_get_contents($file['tmp_name']), true, 64, JSON_THROW_ON_ERROR);
		$data = $export['settings'] ?? null;

		if (($export['scope'] ?? '') !== $scope || (isset($export['package']) && $export['package'] !== $this->code()) || !is_array($data) || !hash_equals($this->sign($scope, $data), (string)($export['signature'] ?? ''))) {
			throw new \InvalidArgumentException();
		}

		return $data;
	}

	private function label(string $path, string $prefix): string {
		if ($prefix !== '' && str_starts_with($path, $prefix . '_')) {
			$path = substr($path, strlen($prefix) + 1);
		}

		$parts = explode('.', $path);

		foreach ($parts as &$part) {
			if (is_numeric($part)) {
				continue;
			}

			$value = $this->language->get('entry_' . $part);

			if ($value !== 'entry_' . $part) {
				$part = strip_tags($value);
			}
		}

		return implode(' › ', $parts);
	}

	private function listing(string $scope, string $prefix): array {
		$result = ['history' => [], 'backups' => []];
		$own = "`package` = '" . $this->db->escape($this->code()) . "' AND `scope` = '" . $this->db->escape($scope) . "'";

		foreach (['history' => 'history', 'backup' => 'backups'] as $type => $key) {
			$fields = $type === 'history' ? ', `payload`' : '';
			$limit = $type === 'history' ? ' LIMIT 100' : '';
			$query = $this->db->query("SELECT `record_id`, `author`, `created`" . $fields . " FROM `" . DB_PREFIX . self::TABLE . "` WHERE " . $own . " AND `category` = '" . $type . "' ORDER BY `record_id` DESC" . $limit);

			foreach ($query->rows as $row) {
				$item = ['id' => (int)$row['record_id'], 'user' => $row['author'], 'date' => $row['created']];

				if (isset($row['payload'])) {
					$item['changes'] = json_decode($row['payload'], true) ?: [];

					foreach ($item['changes'] as &$change) {
						$change['field'] = $this->label((string)($change['field'] ?? ''), $prefix);
					}

					unset($change);
				}

				$result[$key][] = $item;
			}
		}

		return $result;
	}
}
