<?php
namespace Opencart\Admin\Model\Extension\OcnExchange\Module;

use DomainException;
use Opencart\System\Library\Extension\OcnNotifications\Queue;
use Opencart\System\Library\Extension\OcnNotifications\Telegram;

trait FlowQueueNotify {
	// Notifications' Queue::enqueue is order-specific. Use its configured manager channel.
	private function notificationTarget(array $output): array {
		$route = 'extension/ocn_notifications/send';
		if (!$this->user->hasPermission('access', $route) || !$this->user->hasPermission('modify', $route)
			|| !$this->user->hasPermission('access', 'extension/ocn_notifications/module/ocn_notifications')) {
			throw new DomainException('error_permission');
		}
		try {
			$path = DIR_EXTENSION . 'ocn_notifications/system/library/queue.php';
			$store = filter_var($output['store_id'] ?? 0, FILTER_VALIDATE_INT);
			if (!is_file($path) || $store === false || $store < 0) throw new DomainException();
			require_once $path;
			$channel = new Telegram();
			$config = (new Queue($this->db, $channel))->settings($store);
			if (empty($config['enabled']) || empty($config['revision']) || empty($config['identity_hash'])
				|| !hash_equals($config['identity_hash'], $channel->identity($store, $config['chat']))) {
				throw new DomainException();
			}
			return [$channel, $config, $store];
		} catch (\Throwable $e) {
			throw new DomainException('task_notification');
		}
	}

	private function notifyFlow(array $row, array $output, array $entry): void {
		$id = $row['id'];
		$status = 'failed';
		try {
			if (!$output || $entry['reason'] === 'error_permission') throw new DomainException();
			[$channel, $config, $store] = $this->notificationTarget($output);
			if ($config['revision'] !== $row['schedule']['notification_revision']) throw new DomainException();
			$template = $config['locale'] === 'ru-ru'
				? "OCN Exchange %s\n%s · строк %d · ошибок %d · пропущено %d · применено %d"
				: "OCN Exchange %s\n%s · rows %d · issues %d · missing %d · applied %d";
			$text = sprintf($template, $id, $entry['reason'], $entry['rows'], $entry['issues'], $entry['missing'], $entry['applied']);
			$sent = $channel->send($store, $config['chat'], $config['identity_hash'], $text);
			if ($sent[0] === 'accepted') $status = 'accepted';
		} catch (\Throwable $e) {
			// Delivery must never cause a committed catalog operation to run again.
		}
		self::locked(static function () use ($id, $entry, $status) {
			if (!is_file(self::DIR . $id . '.json')) return;
			$current = self::read($id);
			$index = array_search($entry, $current['runs'], true);
			if ($index !== false) {
				$current['runs'][$index]['notification'] = $status;
				self::write($current);
			}
		}, true);
	}
}
