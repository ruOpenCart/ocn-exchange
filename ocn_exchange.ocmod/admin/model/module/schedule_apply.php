<?php
namespace Opencart\Admin\Model\Extension\OcnExchange\Module;

trait ScheduleApply {
	private static function acknowledge(array $data): void {
		if (($data['auto_ack'] ?? '') !== '1' || ($data['ocn_risk_ack'] ?? '') !== '1') {
			throw new \DomainException('error_risk_ack');
		}
	}

	// Re-read the owner and store settings after the download, even for an active admin session.
	private function authorize(int $owner, string $lock = ''): void {
		$group = $this->db->query('SELECT g.permission FROM ' . DB_PREFIX . 'user u JOIN ' . DB_PREFIX .
			"user_group g USING(user_group_id) WHERE u.user_id=$owner AND u.status=1" . $lock)->row;
		$permissions = json_decode($group['permission'] ?? '{}', true);
		foreach (self::PERMISSIONS as $type=>$routes) {
			$routes[] = 'extension/ocn_exchange/operation';
			if ($type === 'modify') $routes[] = 'catalog/product';
			if (array_diff($routes, $permissions[$type] ?? [])) throw new \DomainException('error_permission');
		}
		$flags = array_column($this->db->query('SELECT `key`,value FROM ' . DB_PREFIX .
			"setting WHERE store_id=0 AND `key` IN ('module_exchange_status','config_maintenance')" . $lock)->rows, 'value', 'key');
		if (empty($flags['module_exchange_status'])) throw new \DomainException('error_permission');
		if (!empty($flags['config_maintenance'])) throw new \DomainException('task_maintenance');
	}

	private function guard(array $row, bool $writing = false): array {
		$owner = (int)$row['owner'];
		$id = (int)$row['profile_id'];
		$lock = $writing ? ' LOCK IN SHARE MODE' : '';
		$this->authorize($owner, $lock);
		$profile = $this->db->query('SELECT id,name,settings FROM ' . DB_PREFIX .
			"ocn_exchange_profile WHERE id=$id AND user_id=$owner AND kind='import'" . $lock)->row;
		if (!$profile) throw new \DomainException('auto_profile');
		$profile['settings'] = json_decode($profile['settings'], true, flags: JSON_THROW_ON_ERROR);
		if (SchedulePolicy::fingerprint($profile['settings']) !== $row['fingerprint']) {
			throw new \DomainException('auto_profile');
		}
		return $profile;
	}

	private function apply(array &$row, int $days): string {
		$limits = SchedulePolicy::limits($row);
		$this->guard($row);
		$id = $row['job'];
		$count = (int)$this->db->query('SELECT COUNT(*) AS n FROM ' . DB_PREFIX .
			"ocn_exchange_result WHERE job='$id' AND status<>'unchanged'")->row['n'];
		if (!$count) return 'auto_unchanged';
		if ($count > $limits['auto_rows'] || $days < 1 || $days > 365) throw new \DomainException('auto_limit');
		$model = new Operation($this->registry);
		$rights = ['apply'=>true, 'rollback'=>false];
		$preview = $model->execute('preview', ['job'=>$id,'revision'=>$row['revision']], $rights, $days);
		if (!$preview['token'] || $preview['mode'] !== 'products' || $preview['excluded'] || $preview['new_count']
			|| $preview['total'] !== $count) throw new \DomainException('auto_conflict');
		$result = $model->automatic($preview['operation'], $preview['token'], $count, $days,
			function (array $journal) use ($row, $limits): void {
				$this->guard($row, true);
				foreach ($journal as $item) {
					$payload = json_decode($item['payload'], true, flags: JSON_THROW_ON_ERROR);
					SchedulePolicy::check($payload, $limits, !empty($row['protect_stock']));
				}
			});
		$row['operation'] = $result['operation'];
		$row['applied'] = $result['applied'];
		return 'auto_done';
	}
}
