<?php
namespace Opencart\Admin\Model\Extension\OcnExchange\Module;

use OcnExchange\Source;
use Opencart\System\Library\Mail;

require_once DIR_EXTENSION . 'ocn_exchange/system/library/source.php';
require_once __DIR__ . '/profile.php';
require_once __DIR__ . '/import_job.php';
require_once __DIR__ . '/operation.php';
require_once __DIR__ . '/schedule_policy.php';
require_once __DIR__ . '/schedule_apply.php';

final class Schedule extends \Opencart\System\Engine\Model {
	use ScheduleApply;
	private const DIR = DIR_STORAGE . 'ocn_exchange/schedules/';
	private const PERMISSIONS = [
		'access'=>['extension/ocn_exchange/module/exchange','extension/ocn_exchange/import','extension/ocn_exchange/profile',
			'extension/ocn_exchange/schedule','catalog/product'],
		'modify'=>['extension/ocn_exchange/import','extension/ocn_exchange/schedule']
	];

	private static function lock() {
		if (!is_dir(self::DIR) && !@mkdir(self::DIR, 0700, true) && !is_dir(self::DIR)) {
			throw new \DomainException('task_storage');
		}
		$handle = fopen(self::DIR . 'worker.lock', 'c');
		if (!$handle) throw new \DomainException('task_storage');
		if (!flock($handle, LOCK_EX | LOCK_NB)) {
			fclose($handle);
			throw new \DomainException('task_busy');
		}
		// With the global lock held, no live download or atomic write can own these files.
		foreach (glob(self::DIR . '*.*') as $path) {
			if (preg_match('/^[a-f0-9]{32}\.(?:tmp|part)$/D', basename($path)) && !unlink($path)) {
				throw new \DomainException('task_storage');
			}
		}
		return $handle;
	}

	public static function purge(): void {
		if (!is_dir(self::DIR)) return;
		$lock = self::lock();
		try {
			foreach (glob(self::DIR . '*.json') as $path) {
				if (preg_match('/^[a-f0-9]{32}\.json$/D', basename($path)) && !unlink($path)) {
					throw new \DomainException('task_storage');
				}
			}
		} finally {
			fclose($lock);
		}
	}

	private function read(string $id): array {
		if (!preg_match('/^[a-f0-9]{32}$/D', $id) || !is_file(self::DIR . $id . '.json')) {
			throw new \DomainException('task_invalid');
		}
		$row = json_decode(file_get_contents(self::DIR . $id . '.json'), true, 8, JSON_THROW_ON_ERROR);
		if (($row['id'] ?? '') !== $id) throw new \DomainException('task_storage');
		return $row;
	}

	private function write(array $row): void {
		$tmp = self::DIR . bin2hex(random_bytes(16)) . '.tmp';
		$json = json_encode($row, JSON_THROW_ON_ERROR);
		try {
			if (file_put_contents($tmp, $json) !== strlen($json) || !rename($tmp, self::DIR . $row['id'] . '.json')) {
				throw new \DomainException('task_storage');
			}
		} finally {
			if (is_file($tmp)) unlink($tmp);
		}
	}

	private function allowed(): bool {
		foreach (self::PERMISSIONS as $type=>$routes) {
			foreach ($routes as $route) {
				if (!$this->user->hasPermission($type, $route)) return false;
			}
		}
		return (bool)$this->config->get('module_exchange_status');
	}

	private function profiles(): array {
		$result = [];
		foreach ((new Profile($this->registry))->all() as $profile) {
			if ($profile['kind'] === 'import' && Supplier::active($profile['settings'])) {
				$result[$profile['id']] = $profile;
			}
		}
		return $result;
	}

	private function create(array $data): void {
		$profile = $this->profiles()[(int)($data['profile_id'] ?? 0)] ?? null;
		$url = trim(html_entity_decode((string)($data['url'] ?? ''), ENT_QUOTES, 'UTF-8'));
		$secret = trim((string)($data['secret'] ?? ''));
		$pin = trim((string)($data['pin'] ?? ''));
		$interval = filter_var($data['interval'] ?? '', FILTER_VALIDATE_INT);
		if (!$profile || !in_array($interval, [15,60,360,1440], true)
			|| strtolower(pathinfo($url, PATHINFO_EXTENSION)) !== $profile['settings']['format']) {
			throw new \DomainException('task_invalid');
		}
		Source::validate($url, $secret, $pin);
		$owner = (int)$this->user->getId();
		$id = bin2hex(random_bytes(16));
		$options = [];
		if (($data['auto_apply'] ?? '') === '1') {
			self::acknowledge($data);
			$options = SchedulePolicy::limits($data) + ['auto_apply'=>true, 'fingerprint'=>SchedulePolicy::fingerprint($profile['settings'])];
			$this->authorize($owner);
		}
		$this->write(compact('id','owner','url','secret','pin','interval') + $options + [
			'profile_id'=>$profile['id'], 'name'=>$profile['name'], 'email'=>($data['email'] ?? '') === '1',
			'enabled'=>true, 'last'=>0, 'next'=>time() + $interval * 60, 'status'=>'waiting', 'reason'=>'task_waiting'
		]);
	}

	public function manage(string $action, array $data): array {
		if (!$this->allowed()) throw new \DomainException('error_permission');
		if ($action !== 'list') {
			$lock = self::lock();
			try {
				if ($action === 'save') {
					$this->create($data);
				} else {
					$row = $this->read((string)($data['id'] ?? ''));
					if ($row['owner'] !== (int)$this->user->getId()) throw new \DomainException('error_permission');
					if ($action === 'delete') {
						if (($data['ocn_risk_ack'] ?? '') !== '1') throw new \DomainException('error_risk_ack');
						if (!unlink(self::DIR . $row['id'] . '.json')) throw new \DomainException('task_storage');
					} elseif ($action === 'toggle') {
						if (!$row['enabled'] && !empty($row['auto_apply'])) {
							self::acknowledge($data);
							$this->guard($row);
						}
						$row['enabled'] = !$row['enabled'];
						$row['next'] = time() + $row['interval'] * 60;
						$this->write($row);
					} elseif ($action === 'run' && $row['enabled']) {
						if (!empty($row['auto_apply'])) {
							self::acknowledge($data);
							if ($row['reason'] === 'task_interrupted') throw new \DomainException('auto_conflict');
						}
						if ($this->config->get('config_maintenance')) throw new \DomainException('task_maintenance');
						$this->execute($row);
					} else {
						throw new \DomainException('task_invalid');
					}
				}
			} finally {
				fclose($lock);
			}
		}
		$profiles = $schedules = [];
		foreach ($this->profiles() as $item) {
			$profiles[] = ['id'=>$item['id'],'name'=>$item['name'],'format'=>$item['settings']['format']];
		}
		foreach (glob(self::DIR . '*.json') as $path) {
			$row = $this->read(basename($path, '.json'));
			if ($row['owner'] !== (int)$this->user->getId()) continue;
			$row['message'] = sprintf($this->language->get($row['reason']), $row['rows'] ?? 0, $row['issues'] ?? 0);
			if (!empty($row['mail_failed'])) $row['message'] .= ' ' . $this->language->get('task_mail_failed');
			foreach (['next','last'] as $key) {
				$row[$key] = $row[$key] ? gmdate('Y-m-d H:i:s', $row[$key]) : '';
			}
			unset($row['secret'], $row['pin'], $row['owner'], $row['fingerprint']);
			$schedules[] = $row;
		}
		return compact('profiles','schedules');
	}

	private function execute(array $row): bool {
		unset($row['job'], $row['revision'], $row['rows'], $row['issues'], $row['mail_failed'], $row['operation'], $row['applied']);
		$auto = !empty($row['auto_apply']);
		$row['last'] = time();
		$row['next'] = time() + $row['interval'] * 60;
		$row['status'] = 'error';
		$row['reason'] = 'task_interrupted';
		$this->write($row);
		$tmp = self::DIR . bin2hex(random_bytes(16)) . '.part';
		try {
			if (!$this->allowed()) throw new \DomainException('error_permission');
			$profile = $auto ? $this->guard($row) : ($this->profiles()[$row['profile_id']] ?? null);
			if (!$profile || $profile['settings']['format'] !== strtolower(pathinfo($row['url'], PATHINFO_EXTENSION))) {
				throw new \DomainException('task_profile');
			}
			$row['name'] = $profile['name'];
			$settings = ['file_days'=>(int)$this->config->get('module_exchange_file_days'),
				'report_days'=>(int)$this->config->get('module_exchange_report_days')];
			Source::fetch($row['url'], $row['secret'], $row['pin'], $tmp);
			$row += (new ImportJob($this->registry))->scheduled($tmp, $profile['id'], $profile['settings'], $settings);
			if ($auto && $row['issues']) throw new \DomainException('task_issues');
			$row['reason'] = $row['issues'] ? 'task_issues' : 'task_done';
			if ($auto) $row['reason'] = $this->apply($row, $settings['report_days']);
			$row['status'] = $row['issues'] ? 'error' : 'ok';
		} catch (\Throwable $e) {
			$row['reason'] = self::reason($e);
			if ($auto || in_array($row['reason'], ['error_permission','task_profile'], true)) $row['enabled'] = false;
		} finally {
			if (is_file($tmp)) unlink($tmp);
		}
		$row['next'] = time() + $row['interval'] * 60;
		if ($row['status'] === 'error') {
			$this->notify($row);
		}
		$this->write($row);
		return $row['status'] === 'ok';
	}

	public static function reason(\Throwable $error): string {
		$code = $error->getMessage();
		return in_array($code, ['error_permission','error_risk_ack','task_storage','task_maintenance','task_busy','task_invalid','task_profile',
			'source_invalid','source_blocked','source_auth','source_failed','source_size','source_support',
			'catalog_profile_headers','supplier_profile_changed','task_issues','auto_conflict','auto_limit','auto_profile'], true) ? $code : 'task_failed';
	}

	private function notify(array &$row): void {
		$text = 'OCN Exchange ' . $row['id'] . ' ' . $row['reason'];
		$log = new \Opencart\System\Library\Log('ocn_exchange.log');
		$log->write($text);
		if (!$row['email']) return;
		try {
			$to = (string)$this->config->get('config_email');
			$engine = (string)$this->config->get('config_mail_engine');
			if (!filter_var($to, FILTER_VALIDATE_EMAIL) || !in_array($engine, ['mail','smtp'], true)) {
				throw new \RuntimeException();
			}
			$options = [];
			foreach (['parameter','smtp_hostname','smtp_username','smtp_password','smtp_port','smtp_timeout'] as $key) {
				$options[$key] = (string)$this->config->get('config_mail_' . $key);
			}
			$options['smtp_password'] = html_entity_decode($options['smtp_password'], ENT_QUOTES, 'UTF-8');
			$mail = new Mail($engine, $options);
			$mail->setTo($to);
			$mail->setFrom($to);
			$mail->setSender('OCN Exchange');
			$mail->setSubject('OCN Exchange | ' . $row['reason']);
			$mail->setText($text . "\n" . $row['name'] . "\n" . sprintf($this->language->get($row['reason']), $row['rows'] ?? 0, $row['issues'] ?? 0));
			if (!$mail->send()) throw new \RuntimeException();
		} catch (\Throwable $error) {
			$row['mail_failed'] = true;
			$log->write($text . ' mail_failed');
		}
	}

	private function asOwner(int $owner): void {
		$group = $this->db->query('SELECT g.permission FROM ' . DB_PREFIX . 'user u JOIN ' . DB_PREFIX .
			"user_group g USING(user_group_id) WHERE u.user_id=$owner AND u.status=1")->row;
		$this->registry->set('user', new class($owner, json_decode($group['permission'] ?? '{}', true) ?: []) {
			public function __construct(private int $id, private array $permissions) {}
			public function getId(): int { return $this->id; }
			public function hasPermission(string $type, string $route): bool {
				return in_array($route, $this->permissions[$type] ?? [], true);
			}
		});
	}

	public function worker(string $only): int {
		if (PHP_SAPI !== 'cli') throw new \DomainException('error_permission');
		$lock = self::lock();
		try {
			$failed = false;
			if ($only && !preg_match('/^[a-f0-9]{32}$/D', $only)) throw new \DomainException('task_invalid');
			$ids = $only ? (is_file(self::DIR . $only . '.json') ? [$only] : [])
				: array_map(fn($path)=>basename($path, '.json'), glob(self::DIR . '*.json'));
			foreach ($ids as $id) {
				$row = $this->read($id);
				if ($row['reason'] === 'task_interrupted') {
					if (!empty($row['auto_apply'])) $row['enabled'] = false;
					$row['reason'] = 'task_stopped';
					$this->notify($row);
					$this->write($row);
					$failed = true;
				}
				if (!$row['enabled'] || (!$only && $row['next'] > time())) continue;
				$this->asOwner((int)$row['owner']);
				if (!$this->execute($row)) $failed = true;
				$done = $this->read($id);
				echo "$id " . $done['reason'] . ' ' . ($done['rows'] ?? 0) . PHP_EOL;
			}
			if (!$only || !$ids) {
				require_once __DIR__ . '/flow_store.php';
				$flows = new FlowStore($this->registry);
				if ($flows->worker($only, $this->asOwner(...))) $failed = true;
			}
			return $failed ? 1 : 0;
		} finally {
			fclose($lock);
		}
	}
}
