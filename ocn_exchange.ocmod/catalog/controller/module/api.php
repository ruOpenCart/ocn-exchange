<?php
namespace Opencart\Catalog\Controller\Extension\OcnExchange\Module;

use Ocn\Exchange\ApiService;
use Ocn\Exchange\ApiStore;

require_once DIR_EXTENSION . 'ocn_exchange/system/library/exchange/api.php';

class Api extends \Opencart\System\Engine\Controller {
	public function index(): void {
		$this->response->addHeader('Content-Type: application/json; charset=utf-8');
		$this->response->addHeader('Cache-Control: private, no-store');
		$this->response->addHeader('X-Content-Type-Options: nosniff');
		$api = new ApiService(new ApiStore($this->db), $this->config, $this->cache);
		[$status, $result] = $api->handle($this->request->server, $this->request->get,
			(string)getenv('OCN_EXCHANGE_API_SHA256'), static fn() => file_get_contents('php://input', false, null, 0, ApiService::MAX_BODY + 1));
		http_response_code($status);
		if ($status === 401) {
			$this->response->addHeader('WWW-Authenticate: Bearer');
		}
		$this->response->setOutput(json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE));
	}
}
