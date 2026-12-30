<?php
declare(strict_types=1);

namespace OcnExchange;

use RuntimeException;
use Throwable;

/** Download one supplier file to a fresh path inside the worker's private directory. */
final class Source {
	private const LOGIN_DENIED = 67; // CURLE_LOGIN_DENIED is absent from PHP's cURL constants.
	private const LIMIT = 8388608;

	public static function validate(string $url, string $secret, string $pin): void {
		self::endpoint($url, $secret, $pin);
	}

	private static function endpoint(string $url, string $secret, string $pin, bool $image = false): array {
		// A closed grammar avoids differences between PHP and cURL URL parsing.
		if (strlen($url) > 2048 || !preg_match(
			'~\A(https|sftp)://(\[[a-fA-F0-9:.]+\]|[a-zA-Z0-9.-]+)(?::([0-9]+))?(/(?:[a-zA-Z0-9._/-]|%[a-fA-F0-9]{2})+\.(?i:'
				. ($image ? 'jpe?g|png|webp' : 'csv|xlsx|xml|yml|json') . '))\z~',
			$url, $parts
		)) {
			throw new RuntimeException('source_invalid');
		}
		[, $scheme, $host, $port, $path] = $parts;
		$ssh = $scheme === 'sftp';
		if ($image && $ssh) {
			throw new RuntimeException('source_invalid');
		}
		$expected = $ssh ? 22 : 443;
		$decoded = rawurldecode($path);
		if (($port !== '' && $port !== (string)$expected) || !preg_match('//u', $decoded)
			|| preg_match('~[[:cntrl:]\\\\?#%]|//|/(?:\.|\.\.)/~', $decoded) || preg_match('~%2f~i', $path)
			|| ($secret !== '' && !preg_match('/\A[A-Z][A-Z0-9_]{0,31}\z/', $secret))) {
			throw new RuntimeException('source_invalid');
		}
		$host = strtolower($host);
		$literal = trim($host, '[]');
		if (filter_var($literal, FILTER_VALIDATE_IP)) {
			if (str_contains($literal, ':') !== ($host[0] === '[')) {
				throw new RuntimeException('source_invalid');
			}
			self::publicAddress($literal);
		} elseif (strlen($host) > 253 || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
			|| !preg_match('/\.[a-z][a-z0-9-]*\z/', $host) || preg_match('/\.(?:localhost|local|internal|home|lan)\z/', $host)) {
			throw new RuntimeException('source_blocked');
		}
		if ($ssh) {
			if (!$secret || !preg_match('~\A(?:SHA256:)?([A-Za-z0-9+/]{43})=?\z~', $pin, $fingerprint)
				|| base64_encode(base64_decode($fingerprint[1])) !== $fingerprint[1] . '=') {
				throw new RuntimeException('source_invalid');
			}
			$pin = $fingerprint[1] . '=';
		} elseif ($pin !== '') {
			throw new RuntimeException('source_invalid');
		}

		return [$scheme, $host, $expected, $path, $pin];
	}

	private static function publicAddress(string $ip): void {
		// Reject special-purpose routes too, including CGNAT, metadata and transition networks.
		if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
			[$a, $b, $c] = array_map('intval', explode('.', $ip));
			if ($a === 0 || $a === 10 || $a === 127 || $a >= 224
				|| ($a === 100 && $b >= 64 && $b <= 127)
				|| ($a === 169 && $b === 254) || ($a === 172 && $b >= 16 && $b <= 31)
				|| ($a === 192 && ($b === 168 || ($b === 0 && ($c === 0 || $c === 2)) || ($b === 88 && $c === 99)))
				|| ($a === 198 && ($b === 18 || $b === 19 || ($b === 51 && $c === 100)))
				|| ($a === 203 && $b === 0 && $c === 113) || $ip === '168.63.129.16') {
				throw new RuntimeException('source_blocked');
			}
		} elseif (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
			[, $a, $b] = unpack('n2', inet_pton($ip));
			// Only global unicast 2000::/3, excluding protocol assignments, 6to4 and documentation.
			if ($a < 0x2000 || $a > 0x3fff || ($a === 0x2001 && ($b < 0x0200 || $b === 0x0db8))
				|| $a === 0x2002 || ($a === 0x3fff && $b < 0x1000)) {
				throw new RuntimeException('source_blocked');
			}
		} else {
			throw new RuntimeException('source_blocked');
		}
	}

	private static function resolve(string $host, int $port): array {
		if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)) {
			return [];
		}
		$records = @dns_get_record($host . '.', DNS_A | DNS_AAAA);
		$addresses = [];
		foreach ($records ?: [] as $record) {
			if (isset($record['ip']) || isset($record['ipv6'])) {
				$ip = $record['ip'] ?? $record['ipv6'];
				self::publicAddress($ip);
				$addresses[] = $ip;
			}
		}
		if (!$addresses) {
			throw new RuntimeException('source_failed');
		}
		// Pin one checked address for this fresh connection, retaining the original TLS name.
		$ip = $addresses[0];
		if (str_contains($ip, ':')) {
			$ip = '[' . $ip . ']';
		}
		return [CURLOPT_RESOLVE => ["$host:$port:$ip"]];
	}

	public static function fetch(string $url, string $secret, string $pin, string $destination): void {
		self::transfer($url, $secret, $pin, $destination);
	}

	public static function image(string $url): string {
		return self::transfer($url, '', '', null);
	}

	private static function transfer(string $url, string $secret, string $pin, ?string $destination): string {
		$image = $destination === null;
		$limit = $image ? 4194304 : self::LIMIT;
		[$scheme, $host, $port, $path, $pin] = self::endpoint($url, $secret, $pin, $image);
		$ssh = $scheme === 'sftp';
		$version = function_exists('curl_version') ? curl_version() : [];
		if (!in_array($scheme, $version['protocols'] ?? [], true) || !function_exists('dns_get_record')
			|| ($ssh && (!defined('CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256') || !str_starts_with($version['libssh_version'] ?? '', 'libssh2/')))) {
			throw new RuntimeException('source_support');
		}
		$origin = "$scheme://$host";
		$options = [];
		if ($secret !== '') {
			$key = 'OCN_EXCHANGE_' . $secret;
			$user = getenv($key . '_USER');
			$password = getenv($key . '_PASSWORD');
			if (getenv($key . '_ORIGIN') !== $origin || $user === false || $user === '' || str_contains($user, ':')
				|| $password === false || $password === '') {
				throw new RuntimeException('source_auth');
			}
			$options[CURLOPT_USERNAME] = $user;
			$options[CURLOPT_PASSWORD] = $password;
		}
		if ($ssh) {
			$options[CURLOPT_SSH_AUTH_TYPES] = CURLSSH_AUTH_PASSWORD;
			$options[CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256] = $pin;
		} else {
			$options[CURLOPT_HTTPAUTH] = CURLAUTH_BASIC;
			$options[CURLOPT_SSL_VERIFYHOST] = 2;
			$options[CURLOPT_SSL_VERIFYPEER] = true;
		}
		if (defined('CURLOPT_PROTOCOLS_STR')) {
			$options[CURLOPT_PROTOCOLS_STR] = $scheme;
		} else {
			$options[CURLOPT_PROTOCOLS] = $ssh ? CURLPROTO_SFTP : CURLPROTO_HTTPS;
		}
		$options += self::resolve($host, $port);
		$stream = $image ? fopen('php://memory', 'w+b') : @fopen($destination, 'xb');
		if (!$stream) {
			throw new RuntimeException('source_failed');
		}
		$success = false;
		$error = 'source_failed';
		$bytes = 0;
		try {
			$curl = curl_init();
			$options += [
				CURLOPT_URL => $origin . $path,
				CURLOPT_PROXY => '',
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_FRESH_CONNECT => true,
				CURLOPT_FORBID_REUSE => true,
				CURLOPT_CONNECTTIMEOUT => 8,
				CURLOPT_TIMEOUT => $image ? 10 : 60,
				CURLOPT_MAXFILESIZE => $limit,
				CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use ($stream, &$bytes, &$error, $limit): int {
					$length = strlen($chunk);
					if ($bytes + $length > $limit) {
						$error = 'source_size';
						return 0;
					}
					if (@fwrite($stream, $chunk) !== $length) {
						return 0;
					}
					$bytes += $length;
					return $length;
				},
			];
			if (!$curl || !@curl_setopt_array($curl, $options)) {
				$error = 'source_support';
			} else {
				$result = @curl_exec($curl);
				$status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
				if (curl_errno($curl) === CURLE_FILESIZE_EXCEEDED) {
					$error = 'source_size';
				} elseif ($status === 401 || $status === 403 || curl_errno($curl) === self::LOGIN_DENIED) {
					$error = 'source_auth';
				} elseif ($result === true && ($ssh || $status === 200) && $bytes > 0 && @fflush($stream)) {
					$data = $image ? stream_get_contents($stream, -1, 0) : '';
					$success = !$image || ($data !== false && strlen($data) === $bytes);
				}
			}
		} catch (Throwable) {
			// Never expose backend messages, credentials or the remote path.
		} finally {
			if (!@fclose($stream) || !$success) {
				if (!$image) {
					@unlink($destination);
				}
				throw new RuntimeException($error);
			}
		}
		return $data;
	}
}
