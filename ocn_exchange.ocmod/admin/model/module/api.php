<?php
namespace Opencart\Admin\Model\Extension\OcnExchange\Module;

class Api extends \Opencart\System\Engine\Model {
	public function install(): void {
		$p = DB_PREFIX . 'ocn_exchange_api_';
		$this->db->query("CREATE TABLE IF NOT EXISTS {$p}sync (
			stream VARCHAR(16) PRIMARY KEY, accepted CHAR(32) NOT NULL, after_id INT UNSIGNED NOT NULL,
			pending CHAR(32) NOT NULL, pending_after INT UNSIGNED NOT NULL, revisions TEXT NOT NULL
		) ENGINE=InnoDB DEFAULT CHARSET=ascii");
		$this->db->query("CREATE TABLE IF NOT EXISTS {$p}seen (
			stream VARCHAR(16) NOT NULL, entity INT UNSIGNED NOT NULL, revision CHAR(64) NOT NULL,
			PRIMARY KEY(stream, entity)
		) ENGINE=InnoDB DEFAULT CHARSET=ascii");
		$this->db->query("CREATE TABLE IF NOT EXISTS {$p}write (
			request_hash CHAR(64) PRIMARY KEY, payload_hash CHAR(64) NOT NULL, revision CHAR(64) NOT NULL,
			created DATETIME NOT NULL, INDEX(created)
		) ENGINE=InnoDB DEFAULT CHARSET=ascii");
		foreach (['products', 'orders', 'customers'] as $stream) {
			$this->db->query("INSERT IGNORE INTO {$p}sync (stream,accepted,after_id,pending,pending_after,revisions)
				VALUES ('$stream','',0,'',0,'[]')");
		}
	}

	public function uninstall(): void {
		foreach (['sync', 'seen', 'write'] as $table) {
			$this->db->query('DROP TABLE IF EXISTS ' . DB_PREFIX . 'ocn_exchange_api_' . $table);
		}
	}
}
