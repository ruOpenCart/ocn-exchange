<?php
namespace Opencart\Admin\Model\Extension\OcnExchange\Module;

/** Product columns shared by templates, snapshot comparison, profiles and reports. */
final class DetailFields {
	public const STOCK = ['options','variants'];
	public const LAYERS = [...self::STOCK,'discounts','specials','translations'];
	public const EXTRA = [...self::LAYERS,'image','images','attributes','downloads','meta_title','meta_description','meta_keyword','seo_keyword'];
	public const ALL = ['manufacturer', ...self::EXTRA];
	public const REPORT = ['model','sku','name','price','quantity','status','category', ...self::ALL];

	public static function checkAccess(object $user, array $fields): void {
		if (in_array('downloads', $fields, true) && !$user->hasPermission('access', 'catalog/download')) {
			throw new \DomainException('error_permission');
		}
	}

	public static function install(object $db): void {
		$db->query('CREATE TABLE IF NOT EXISTS ' . DB_PREFIX . 'ocn_exchange_details (
			id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
			job VARCHAR(191) NULL, product_id INT NULL, payload TEXT NULL,
			INDEX by_product(job,product_id)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
	}
}
