<?php
namespace Opencart\Admin\Model\Extension\OcnExchange\Module;

require_once __DIR__ . '/detail_fields.php';

/** Additive migration from beta.1. beta.2 already has these columns and indexes. */
class Upgrade extends \Opencart\System\Engine\Model {
	private const PREFIX = DB_PREFIX . 'ocn_exchange_';
	private const COLUMNS = [
		'snapshot' => [
			'name' => 'VARCHAR(255) NOT NULL',
			'status' => 'TINYINT NOT NULL',
			'category' => 'MEDIUMTEXT NOT NULL'
		],
		'result' => [
			'priority' => 'INT NOT NULL DEFAULT 0',
			'model_hash' => 'BINARY(32) NULL',
			'sku_hash' => 'BINARY(32) NULL',
			'seo_key' => 'VARCHAR(191) NULL'
		],
		'operation' => [
			'mode' => "VARCHAR(12) NOT NULL DEFAULT 'prices'",
			'profile' => "VARCHAR(80) NOT NULL DEFAULT ''",
			'new_count' => 'INT NOT NULL DEFAULT 0',
			'created_count' => 'INT NOT NULL DEFAULT 0'
		],
		'journal' => [
			'priority' => 'INT NOT NULL DEFAULT 0',
			'is_new' => 'TINYINT NOT NULL DEFAULT 0'
		]
	];
	private const INDEXES = [
		'result' => ['job,model_hash', 'job,sku_hash', 'job,priority,line', 'job,seo_key'],
		'journal' => ['operation,status,priority,line']
	];

	public function run(): void {
		if (!$this->user->hasPermission('modify', 'extension/ocn_exchange/module/exchange') || !$this->pending()) {
			return;
		}

		// ALTER TABLE commits implicitly. Serialize upgrades and recheck after acquiring the lock.
		$lock = "SHA2(CONCAT(DATABASE(), ':" . $this->db->escape(self::PREFIX) . "upgrade'), 256)";
		if (!(int)$this->db->query("SELECT GET_LOCK($lock, 15) AS acquired")->row['acquired']) {
			throw new \RuntimeException('OCN Exchange schema upgrade is busy');
		}
		try {
			foreach ($this->pending() as $table => $changes) {
				if ($table === 'api') {
					$this->load->model('extension/ocn_exchange/module/api');
					$this->model_extension_ocn_exchange_module_api->install();
				} elseif ($table === 'details') {
					DetailFields::install($this->db);
				} elseif ($table === 'profile' || $table === 'mutex') {
					// Install only the missing structures, without changing settings or user groups.
					$model = $table === 'profile' ? 'profile' : 'operation';
					$this->load->model('extension/ocn_exchange/module/' . $model);
					$this->{'model_extension_ocn_exchange_module_' . $model}->install();
				} else {
					$this->db->query('ALTER TABLE ' . self::PREFIX . $table . ' ' . implode(', ', $changes));
				}
			}
		} finally {
			$this->db->query("SELECT RELEASE_LOCK($lock)");
		}
	}

	/** Inspect actual structures so a retry can continue after any completed DDL statement. */
	private function pending(): array {
		$names = [...array_keys(self::COLUMNS), 'profile', 'mutex', 'details', 'api_sync','api_seen','api_write'];
		$list = implode(',', array_map(fn($name) => "'" . $this->db->escape(self::PREFIX . $name) . "'", $names));
		$where = "TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ($list)";
		$columns = $indexes = $pending = [];
		foreach ($this->db->query("SELECT TABLE_NAME AS tbl, COLUMN_NAME AS col FROM information_schema.COLUMNS WHERE $where")->rows as $row) {
			$columns[substr($row['tbl'], strlen(self::PREFIX))][$row['col']] = true;
		}
		// MySQL generates index names from the first column. Compare ordered columns instead.
		foreach ($this->db->query("SELECT TABLE_NAME AS tbl, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols
			FROM information_schema.STATISTICS WHERE $where GROUP BY TABLE_NAME, INDEX_NAME")->rows as $row) {
			$indexes[substr($row['tbl'], strlen(self::PREFIX))][$row['cols']] = true;
		}
		foreach (self::COLUMNS as $table => $fields) {
			foreach ($fields as $name => $definition) {
				if (!isset($columns[$table][$name])) {
					$pending[$table][] = "ADD COLUMN $name $definition";
				}
			}
			foreach (self::INDEXES[$table] ?? [] as $index) {
				if (!isset($indexes[$table][$index])) {
					$name = $index === 'job,seo_key' ? 'by_seo' : '';
					$pending[$table][] = "ADD INDEX $name ($index)";
				}
			}
		}
		if (!isset($columns['details'])) {
			$pending['details'] = [];
		}
		if (!isset($columns['profile'])) {
			$pending['profile'] = [];
		}
		if (!isset($columns['mutex']) || !$this->db->query('SELECT id FROM ' . self::PREFIX . 'mutex WHERE id=1')->num_rows) {
			$pending['mutex'] = [];
		}
		if (!isset($columns['api_sync'], $columns['api_seen'], $columns['api_write'])) $pending['api'] = [];
		return $pending;
	}
}
