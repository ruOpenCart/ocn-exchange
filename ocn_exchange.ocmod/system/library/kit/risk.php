<?php
namespace Opencart\System\Library\Extension\OcnExchange\Kit;

/** Explicit user acknowledgement, in addition to the route's token and permissions. */
final class Risk {
	public static function acknowledged(object $request): bool {
		return ($request->server['REQUEST_METHOD'] ?? '') === 'POST'
			&& ($request->post['ocn_risk_ack'] ?? null) === '1';
	}
}
