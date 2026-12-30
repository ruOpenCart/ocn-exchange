<?php
namespace Opencart\Admin\Model\Extension\OcnExchange\Module;

require_once __DIR__ . '/detail_fields.php';
require_once __DIR__ . '/supplier.php';

class Profile extends \Opencart\System\Engine\Model {
	private const TABLE = DB_PREFIX . 'ocn_exchange_profile';
	private const COMMON = ['store_id','language_id','format','delimiter','decimal','columns'];
	private const IMPORT = ['mode','encoding','sheet','header','key','mapping', ...Supplier::SETTINGS];
	private const EXPORT = ['writer','entity','category_id','subcategories','manufacturer_id','status','stock','name','model','sku','ids'];
	private const FIELDS = ['supplier_sku','product_id','sku','model','name','price','quantity','status','manufacturer','category',
		'subtract','stock_status_id','date_modified','export_id','category_id','category_path','parent_id','parent_path', ...DetailFields::EXTRA];

	public function install(): void {
		$this->db->query('CREATE TABLE IF NOT EXISTS ' . self::TABLE . " (
			id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, name VARCHAR(80) NOT NULL,
			kind VARCHAR(8) NOT NULL, settings MEDIUMTEXT NOT NULL, INDEX(user_id)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
	}

	public function uninstall(): void {
		$this->db->query('DROP TABLE IF EXISTS ' . self::TABLE);
	}

	private function mine(): string {
		return 'user_id=' . (int)$this->user->getId();
	}

	public function all(): array {
		$rows = $this->db->query('SELECT id,name,kind,settings FROM ' . self::TABLE . ' WHERE ' . $this->mine() . ' ORDER BY name,id')->rows;
		foreach ($rows as $index => &$row) {
			$row['id'] = (int)$row['id'];
			$row['settings'] = json_decode($row['settings'], true, flags: JSON_THROW_ON_ERROR);
			if (in_array('downloads', $this->fields($row['kind'], $row['settings']), true)
				&& !$this->user->hasPermission('access', 'catalog/download')) {
				unset($rows[$index]);
			}
		}
		return array_values($rows);
	}

	private function fields(string $kind, array $settings): array {
		return $settings[$kind === 'export' ? 'columns' : 'mapping'] ?? [];
	}

	private function find(int $id): array {
		$row = $this->db->query('SELECT name,kind,settings FROM ' . self::TABLE . " WHERE id=$id AND " . $this->mine())->row;
		if (!$row) {
			throw new \DomainException('catalog_profile_invalid');
		}
		return $row;
	}

	public function label(int $id, string $kind, array $columns = []): string {
		if (!$id) {
			return '';
		}
		if (!$this->user->hasPermission('access', 'extension/ocn_exchange/profile')) {
			throw new \DomainException('error_permission');
		}
		$row = $this->find($id);
		$settings = json_decode($row['settings'], true, flags: JSON_THROW_ON_ERROR);
		DetailFields::checkAccess($this->user, $this->fields($row['kind'], $settings));
		if ($row['kind'] !== $kind || ($kind === 'import' && $columns !== $settings['columns'])) {
			throw new \DomainException('catalog_profile_headers');
		}
		return $row['name'];
	}

	/** One read binds both the name and the rules to this user's saved headers. */
	public function importSettings(int $id, array $columns): array {
		if (!$id) {
			return ['', []];
		}
		if (!$this->user->hasPermission('access', 'extension/ocn_exchange/profile')) {
			throw new \DomainException('error_permission');
		}
		$row = $this->find($id);
		$settings = json_decode($row['settings'], true, flags: JSON_THROW_ON_ERROR);
		DetailFields::checkAccess($this->user, $this->fields($row['kind'], $settings));
		if ($row['kind'] !== 'import' || $settings['columns'] !== $columns) {
			throw new \DomainException('catalog_profile_headers');
		}
		return [$row['name'], $settings];
	}

	public function save(int $id, string $name, string $kind, array $settings): int {
		$name = trim($name);
		if ($name === '' || mb_strlen($name) > 80 || !in_array($kind, ['import','export'], true)
			|| !$this->user->hasPermission('access', 'extension/ocn_exchange/' . $kind)) {
			throw new \DomainException('catalog_profile_invalid');
		}
		$keys = array_merge(self::COMMON, $kind === 'import' ? self::IMPORT : self::EXPORT);
		if (array_diff(array_keys($settings), $keys) || !in_array($settings['format'] ?? '', ['xlsx','csv','xml','yml'], true)) {
			throw new \DomainException('catalog_profile_invalid');
		}
		foreach ($settings as $key => $value) {
			if (in_array($key, ['columns','mapping'], true)) {
				if (!is_array($value) || !array_is_list($value) || count($value) > 128) {
					throw new \DomainException('catalog_profile_invalid');
				}
				foreach ($value as $field) {
					if (!is_string($field) || mb_strlen($field) > 255
						|| (($key === 'mapping' || $kind === 'export') && $field !== '' && !in_array($field, self::FIELDS, true))) {
						throw new \DomainException('catalog_profile_invalid');
					}
				}
			} elseif (!is_string($value) || strlen($value) > match ($key) { 'ids'=>12000, 'sku_map','category_map'=>2097152, default=>2048 }) {
				throw new \DomainException('catalog_profile_invalid');
			}
		}
		if (empty($settings['columns']) || ($kind === 'import' && count($settings['columns']) !== count($settings['mapping'] ?? []))) {
			throw new \DomainException('catalog_profile_invalid');
		}
		DetailFields::checkAccess($this->user, $this->fields($kind, $settings));
		if (Supplier::active($settings)) {
			foreach (['sku_map', 'category_map'] as $field) {
				$settings[$field] = trim(str_replace("\r\n", "\n", $settings[$field] ?? ''));
			}
			Supplier::compile($settings);
		} elseif (in_array('supplier_sku', $settings['mapping'] ?? [], true)
			|| in_array('supplier_sku', $settings['columns'], true) && $kind === 'export'
			|| array_intersect(array_keys($settings), array_slice(Supplier::SETTINGS, 1))) {
			throw new \DomainException('catalog_mapping');
		}
		// The handler is determined by the format in this edition. No file, job or confirmation is stored.
		$fields = "name='" . $this->db->escape($name) . "',kind='$kind',settings='" .
			$this->db->escape(json_encode($settings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) . "'";
		if ($id) {
			if ($this->find($id)['kind'] !== $kind) {
				throw new \DomainException('catalog_profile_invalid');
			}
			$this->db->query('UPDATE ' . self::TABLE . " SET $fields WHERE id=$id AND " . $this->mine());
			return $id;
		}
		$this->db->query('INSERT INTO ' . self::TABLE . " SET $fields," . $this->mine());
		return (int)$this->db->getLastId();
	}

	public function delete(int $id): void {
		$this->find($id);
		$this->db->query('DELETE FROM ' . self::TABLE . " WHERE id=$id AND " . $this->mine());
	}
}
