<?php
declare(strict_types=1);

namespace Ocn\Exchange;

require_once __DIR__ . '/api_store.php';

final class ApiError extends \RuntimeException {}

final class ApiService {
	public const MAX_BODY = 4096;
	private const FLAG = 'module_ocn_exchange_api_';

	public function __construct(private ApiStore $store, private object $config, private object $cache) {}

	private function enabled(string $flag): bool {
		return in_array($this->config->get($flag), [1, '1', true], true);
	}

	public function handle(array $server, array $query, string $digest, callable $read): array {
		try {
			return [200, $this->dispatch($server, $query, $digest, $read)];
		} catch (ApiError $e) {
			return [$e->getCode(), ['error' => $e->getMessage()]];
		} catch (\Throwable $e) {
			// OpenCart DB exceptions can include SQL. Do not log or echo the request or exception.
			return [503, ['error' => 'unavailable']];
		}
	}

	private function dispatch(array $server, array $query, string $digest, callable $read): array {
		if (!$this->enabled('module_exchange_status') || !$this->enabled(self::FLAG . 'status')
			|| !in_array($this->config->get('config_store_id'), ['0', 0], true) || isset($query['store_id'])
			|| $this->config->get('config_maintenance') || !preg_match('/^[a-f0-9]{64}$/D', $digest)) {
			throw new ApiError('disabled', 404);
		}
		// OpenCart also populates HTTPS from forwarded headers. Require the web server's TLS port.
		if (($server['HTTPS'] ?? '') !== '1' || ($server['SERVER_PORT'] ?? '') !== '443') {
			throw new ApiError('https_required', 403);
		}
		if (!preg_match('/^Bearer ([a-f0-9]{64})$/D', $server['HTTP_AUTHORIZATION'] ?? '', $match)
			|| !hash_equals($digest, hash('sha256', $match[1]))) {
			throw new ApiError('unauthorized', 401);
		}
		$resource = $query['resource'] ?? '';
		if (!in_array($resource, ['products', 'orders', 'customers'], true)) {
			throw new ApiError('invalid_resource', 400);
		}
		if (!$this->enabled(self::FLAG . $resource . '_read')) {
			throw new ApiError('forbidden', 403);
		}
		$action = $query['action'] ?? 'list';
		$method = $server['REQUEST_METHOD'] ?? '';
		if ($method === 'GET' && $action === 'list') {
			$after = $query['after'] ?? '0';
			if (!is_string($after) || !preg_match('/^(0|[1-9][0-9]{0,9})$/D', $after) || (int)$after > 4294967295) {
				throw new ApiError('invalid_after', 400);
			}
			return $this->store->page($resource, (int)$after);
		}
		if ($method !== 'POST' || !in_array($action, ['changes', 'update'], true)) {
			throw new ApiError('method_not_allowed', 405);
		}
		if ($action === 'update' && ($resource !== 'products' || !$this->enabled(self::FLAG . 'products_write'))) {
			throw new ApiError('forbidden', 403);
		}
		if (!preg_match('~^application/json(?:;\s*charset=utf-8)?$~iD', $server['CONTENT_TYPE'] ?? '')) {
			throw new ApiError('json_required', 415);
		}
		$raw = $read();
		if (!is_string($raw) || strlen($raw) > self::MAX_BODY) {
			throw new ApiError('invalid_size', 413);
		}
		$data = json_decode($raw, true, 5);
		if (!is_array($data) || array_is_list($data)) {
			throw new ApiError('invalid_json', 400);
		}
		if ($action === 'changes') {
			$checkpoint = $data['checkpoint'] ?? null;
			if (count($data) !== 1 || !is_string($checkpoint)
				|| !preg_match('/^(?:[a-f0-9]{32}|reset|)$/D', $checkpoint)) {
				throw new ApiError('invalid_checkpoint', 400);
			}
			return $this->store->changes($resource, $checkpoint);
		}

		$key = $server['HTTP_IDEMPOTENCY_KEY'] ?? '';
		if (!preg_match('/^[a-zA-Z0-9_-]{16,96}$/D', $key)) {
			throw new ApiError('invalid_key', 400);
		}
		if (array_diff(array_keys($data), ['product_id', 'revision', 'price', 'quantity', 'confirm'])
			|| !is_int($data['product_id'] ?? null) || $data['product_id'] < 1 || $data['product_id'] > 2147483647
			|| !is_string($data['revision'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $data['revision'])
			|| ($data['confirm'] ?? null) !== true || !isset($data['price']) && !isset($data['quantity'])
			|| array_key_exists('price', $data) && (!is_string($data['price']) || !preg_match('/^(?:0|[1-9][0-9]{0,10})\.[0-9]{4}$/D', $data['price']))
			|| array_key_exists('quantity', $data) && (!is_int($data['quantity']) || $data['quantity'] < 0 || $data['quantity'] > 2147483647)) {
			throw new ApiError('invalid_update', 422);
		}
		ksort($data);
		$result = $this->store->update(hash('sha256', $key), $data);
		$this->cache->delete('product');
		return $result;
	}
}
