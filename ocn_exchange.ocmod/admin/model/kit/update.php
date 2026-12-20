<?php
namespace Opencart\Admin\Model\Extension\OcnExchange\Kit;

use Opencart\System\Library\Extension\OcnExchange\Kit\Package;
use Opencart\System\Library\Extension\OcnExchange\Kit\Version;

require_once DIR_EXTENSION . 'ocn_exchange/system/library/kit/package.php';

/**
 * Replaces the files of an installed package with a verified release archive, keeping its settings,
 * instances, layout assignments, events and permissions. The installer record and paths change in one transaction;
 * the directory switch is a pair of renames that is undone on failure.
 *
 * Packages with OCMOD modifications, images or files in system/storage are not handled here.
 */
class Update extends \Opencart\System\Engine\Model {
	private const MAX_FILES = 3000;

	public function canUpdate(string $route): bool {
		try {
			$this->installation($route);

			return true;
		} catch (\Throwable $e) {
			return false;
		}
	}

	/** $zipPath must be a local archive whose SHA-256 the caller verified. */
	public function apply(string $route, string $zipPath, string $version, string $expected): void {
		$code = Package::current()->code();
		$this->check(stream_is_local($zipPath) && is_file($zipPath) && !is_link($zipPath), 'Invalid release file');
		$lock = fopen(DIR_STORAGE . 'marketplace/.' . $code . '.lock', 'c');
		$this->check($lock !== false, 'Cannot open update lock');

		try {
			$this->check(flock($lock, LOCK_EX | LOCK_NB), 'Update already in progress');
			$installed = $this->installation($route);
			$this->check($installed['version'] === $expected, 'Installed version changed');
			$this->check(Version::valid($version), 'Invalid release version');
			$this->check(Version::compare($version, $expected) !== 0, 'Release already installed');

			$id = bin2hex(random_bytes(8));
			$work = DIR_EXTENSION . '.' . $code . '-' . $id;
			$pending = DIR_STORAGE . 'marketplace/' . $code . '.ocmod.zip.' . $id;
			$this->check(mkdir($work, 0700), 'Cannot create staging directory');

			try {
				$this->check(copy($zipPath, $pending), 'Cannot stage archive');
				$package = $this->stage($pending, $work . '/new', $code, $version, $route);
				$this->replace($installed, $package, $work, $pending);
			} finally {
				// Never discard the previous files if undoing a rename failed.
				if (!is_dir($work . '/old')) {
					$this->cleanup($work);
				}

				$this->cleanup($pending);
			}
		} finally {
			fclose($lock);
		}
	}

	private function installation(string $route): array {
		$package = Package::current();
		$code = $package->code();
		$this->check($code !== '' && str_starts_with($route, 'extension/' . $code . '/'), 'Unknown package');

		foreach (['marketplace/installer', $route] as $permission) {
			$this->check($this->user->hasPermission('modify', $permission), 'Insufficient update permissions');
		}

		$this->check(class_exists(\ZipArchive::class), 'ZIP required');
		$this->check(is_writable(DIR_EXTENSION) && is_writable(DIR_STORAGE . 'marketplace/'), 'Directories not writable');

		$tables = [];

		foreach (['extension_install', 'extension_path'] as $table) {
			$tables[] = "'" . $this->db->escape(DB_PREFIX . $table) . "'";
		}

		$query = $this->db->query("SELECT COUNT(*) AS `total` FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND ENGINE = 'InnoDB' AND TABLE_NAME IN (" . implode(', ', $tables) . ")");
		$this->check((int)$query->row['total'] === count($tables), 'Transactional tables required');

		$this->load->model('setting/extension');
		$install = $this->model_setting_extension->getInstallByCode($code);
		$this->check(!empty($install['status']) && $install['version'] === $package->version() && $package->version() !== '', 'Installed version mismatch');
		$modifications = $this->db->query("SELECT COUNT(*) AS `total` FROM `" . DB_PREFIX . "modification` WHERE `extension_install_id` = " . (int)$install['extension_install_id']);
		$this->check(!(int)$modifications->row['total'], 'OCMOD packages are not updated in place');
		$this->checkTree(DIR_EXTENSION . $code);

		return $install;
	}

	private function checkTree(string $dir): void {
		$this->check(!is_link($dir) && is_dir($dir) && is_writable($dir), 'Not a writable installation');
		$files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);

		foreach ($files as $file) {
			$this->check(!$file->isLink() && ($file->isDir() || $file->isFile()), 'Linked files are not supported');
		}
	}

	private function stage(string $archive, string $target, string $code, string $version, string $route): array {
		$zip = new \ZipArchive();
		$this->check($zip->open($archive, \ZipArchive::RDONLY | \ZipArchive::CHECKCONS) === true, 'Invalid archive');

		try {
			$this->check($zip->numFiles <= self::MAX_FILES, 'Too many files');
			$size = 0;
			$seen = [];
			$paths = [$code => true];

			for ($i = 0; $i < $zip->numFiles; $i++) {
				$entry = $zip->statIndex($i);
				$name = $entry['name'];

				if (str_ends_with($name, '/')) {
					continue;
				}

				$size += $entry['size'];
				$this->check($size <= 64 * 1024 * 1024 && $entry['size'] <= 16 * 1024 * 1024, 'Release too large');
				$this->check($zip->getExternalAttributesIndex($i, $os, $attrs) && in_array(($attrs >> 16) & 0170000, [0, 0100000], true), 'Invalid ZIP entry type');
				$this->check(!isset($seen[strtolower($name)]) && strlen($name) <= 230 && !preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $name), 'Duplicate or invalid path');
				$seen[strtolower($name)] = true;
				$this->check(in_array($name, ['install.json', 'README.md', 'CHANGELOG.md', 'LICENSE', 'LICENSE.md', 'LICENSE.txt'], true)
					|| preg_match('~^(?:admin|catalog|system/(?:library|config))/(?:[a-zA-Z0-9_-][a-zA-Z0-9_.-]*/)*[a-zA-Z0-9_-][a-zA-Z0-9_.-]*$~D', $name), 'Unsupported package path');

				$content = $zip->getFromIndex($i);
				$this->check($content !== false && strlen($content) === $entry['size'] && crc32($content) === $entry['crc'], 'Damaged ZIP entry');

				if ($name === 'install.json') {
					$meta = json_decode($content, true, 16, JSON_THROW_ON_ERROR);
					$this->check(is_array($meta) && ($meta['code'] ?? '') === $code && ($meta['version'] ?? '') === $version, 'Wrong release');
					$this->check(Package::fromManifest($meta)->check()['status'] !== 'below', 'Release requires a newer OpenCart or PHP');
				}

				$path = $code;
				$parts = explode('/', $name);
				array_pop($parts);

				foreach ($parts as $part) {
					$path .= '/' . $part;
					$paths[$path] = true;
				}

				$paths[$code . '/' . $name] = true;
				$file = $target . '/' . $name;
				$this->check(is_dir(dirname($file)) || mkdir(dirname($file), 0755, true), 'Cannot stage directory');
				$this->check(!file_exists($file) && file_put_contents($file, $content) === $entry['size'], 'Cannot stage file');
			}

			// The editor that called the update and the kit that performs the next one must be present.
			$editor = 'admin/controller/' . substr($route, strlen('extension/' . $code . '/')) . '.php';

			foreach ([$editor, 'system/library/kit/package.php', 'admin/model/kit/update.php', 'admin/model/kit/setup.php'] as $required) {
				$this->check(is_file($target . '/' . $required) && filesize($target . '/' . $required) > 0, 'Incomplete package');
			}

			$this->check(isset($meta), 'Missing package metadata');

			return ['paths' => array_keys($paths), 'meta' => $meta];
		} finally {
			$zip->close();
		}
	}

	private function replace(array $installed, array $package, string $work, string $pending): void {
		$code = $installed['code'];
		$root = DIR_EXTENSION . $code;
		$archive = DIR_STORAGE . 'marketplace/' . $code . '.ocmod.zip';
		$backup = DIR_STORAGE . 'marketplace/' . $code . '-' . preg_replace('/[^A-Za-z0-9.-]/', '_', $installed['version']) . '.backup.zip';
		$undo = [];
		$move = function (string $from, string $to) use (&$undo): void {
			$this->check(rename($from, $to), 'Cannot switch release');
			$undo[$to] = $from;
		};

		$this->db->query('START TRANSACTION');

		try {
			$this->register($installed, $package);

			if (is_file($archive)) {
				$this->cleanup($backup);
				$move($archive, $backup);
			}

			$move($pending, $archive);
			$move($root, $work . '/old');
			$move($work . '/new', $root);
			$this->db->query('COMMIT');
		} catch (\Throwable $error) {
			$failed = false;

			foreach (array_reverse($undo, true) as $from => $to) {
				try {
					$failed = !rename($from, $to) || $failed;
				} catch (\Throwable $restoreError) {
					$failed = true;
				}
			}

			$this->db->query('ROLLBACK');

			if ($failed) {
				throw new \RuntimeException('Restore failed; previous files kept in ' . basename($work), 0, $error);
			}

			throw $error;
		}

		$this->cleanup($work . '/old');
	}

	private function register(array $installed, array $package): void {
		$id = (int)$installed['extension_install_id'];
		$fields = [];

		foreach (['name', 'description', 'author', 'version', 'link'] as $key) {
			$value = $package['meta'][$key] ?? '';
			$this->check(is_string($value), 'Invalid installer metadata');
			$fields[] = "`" . $key . "` = '" . $this->db->escape($value) . "'";
		}

		$this->db->query("UPDATE `" . DB_PREFIX . "extension_install` SET " . implode(', ', $fields) . " WHERE `extension_install_id` = " . $id);
		$this->db->query("DELETE FROM `" . DB_PREFIX . "extension_path` WHERE `extension_install_id` = " . $id);

		foreach ($package['paths'] as $path) {
			$this->model_setting_extension->addPath($id, $path);
		}
	}

	private function check(bool $condition, string $message): void {
		if (!$condition) {
			throw new \RuntimeException($message);
		}
	}

	private function cleanup(string $path): void {
		try {
			if (is_link($path) || is_file($path)) {
				unlink($path);
			} elseif (is_dir($path)) {
				$files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);

				foreach ($files as $file) {
					if ($file->isLink() || $file->isFile()) {
						unlink($file->getPathname());
					} else {
						rmdir($file->getPathname());
					}
				}

				rmdir($path);
			}
		} catch (\Throwable $error) {
			$this->log->write('OCN: could not remove temporary update files');
		}
	}
}
