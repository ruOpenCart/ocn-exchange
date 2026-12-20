<?php
namespace Opencart\System\Library\Extension\OcnExchange\Kit;

require_once __DIR__ . '/version.php';

/**
 * Release list and verified download from GitHub releases of one repository.
 * Tags are "v" followed by a SemVer number. Tags in other formats are ignored, so numbers of an older scheme are never compared.
 */
final class Release {
	public function __construct(private string $repository, private string $asset) {}

	/** @return array{limited: bool, releases: array<string, array{version: string, url: string, beta: ?bool, digest: string}>} */
	public function catalog(): array {
		try {
			$body = $this->request('https://api.github.com/repos/' . $this->repository . '/releases?per_page=100', 4194304);
		} catch (\RuntimeException $error) {
			if (!in_array($error->getCode(), [403, 429], true)) {
				throw $error;
			}

			// The Atom feed is display-only: it has neither the asset digest nor the prerelease flag.
			$feed = new \SimpleXMLElement($this->request('https://github.com/' . $this->repository . '/releases.atom', 4194304), LIBXML_NONET);
			$list = [];

			foreach ($feed->entry as $entry) {
				$list[] = ['draft' => false, 'tag_name' => basename((string)$entry->id), 'prerelease' => null];
			}

			return ['limited' => true, 'releases' => $this->select($list)];
		}

		$list = json_decode($body, true, 32, JSON_THROW_ON_ERROR);

		if (!is_array($list) || !array_is_list($list)) {
			throw new \RuntimeException('Invalid release list');
		}

		return ['limited' => false, 'releases' => $this->select($list)];
	}

	public function select(array $releases): array {
		$versions = [];

		foreach ($releases as $release) {
			$tag = $release['tag_name'] ?? '';

			if (($release['draft'] ?? true) !== false || !is_string($tag) || !str_starts_with($tag, 'v') || !Version::valid(substr($tag, 1))) {
				continue;
			}

			$version = substr($tag, 1);
			$beta = $release['prerelease'] ?? null;
			$versions[$version] = [
				'version' => $version,
				'url' => 'https://github.com/' . $this->repository . '/releases/tag/' . rawurlencode($tag),
				// A SemVer pre-release is always a beta, whatever the release page says.
				'beta' => Version::prerelease($version) ? true : (is_bool($beta) ? $beta : null),
				'digest' => ''
			];

			foreach ($release['assets'] ?? [] as $asset) {
				if (($asset['name'] ?? '') === $this->asset && ($asset['state'] ?? '') === 'uploaded' && preg_match('/^sha256:([a-f0-9]{64})$/D', $asset['digest'] ?? '', $hash)) {
					$versions[$version]['digest'] = $hash[1];
					break;
				}
			}
		}

		uksort($versions, static fn(string $a, string $b): int => Version::compare((string)$b, (string)$a));

		return $versions;
	}

	/**
	 * Why a release cannot be installed, or an empty string.
	 * current: the installed version; legacy: the installed number is not SemVer; limited: GitHub API is rate limited;
	 * missing: no verified archive; permissions; installation: files or tables cannot be replaced safely.
	 */
	public static function reason(array $release, string $current, bool $limited, bool $modify, bool $writable): string {
		return match (true) {
			!Version::valid($current) => 'legacy',
			Version::compare($release['version'], $current) === 0 => 'current',
			$limited => 'limited',
			!$release['digest'] || $release['beta'] === null => 'missing',
			!$modify => 'permissions',
			!$writable => 'installation',
			default => ''
		};
	}

	/** Downloads the release archive, checks its SHA-256 and returns a temporary file in DIR_DOWNLOAD. */
	public function download(array $release): string {
		$url = 'https://github.com/' . $this->repository . '/releases/download/' . rawurlencode('v' . $release['version']) . '/' . rawurlencode($this->asset);
		$zip = $this->request($url, 33554432, true);

		if (!preg_match('/^[a-f0-9]{64}$/D', $release['digest']) || !hash_equals($release['digest'], hash('sha256', $zip))) {
			throw new \RuntimeException('ZIP checksum mismatch');
		}

		$path = tempnam(DIR_DOWNLOAD, 'ocn-');

		if (!$path || file_put_contents($path, $zip) !== strlen($zip)) {
			if ($path) {
				unlink($path);
			}

			throw new \RuntimeException('Cannot stage release archive');
		}

		return $path;
	}

	private function request(string $url, int $limit, bool $download = false): string {
		if (!function_exists('curl_init')) {
			throw new \RuntimeException('cURL required');
		}

		$data = '';
		$ch = curl_init($url);
		curl_setopt_array($ch, [
			CURLOPT_USERAGENT => 'OCN-Kit',
			CURLOPT_HTTPHEADER => ['Accept: ' . ($download ? 'application/octet-stream' : 'application/vnd.github+json')],
			CURLOPT_CONNECTTIMEOUT => 6,
			CURLOPT_TIMEOUT => $download ? 60 : 15,
			CURLOPT_FOLLOWLOCATION => $download,
			CURLOPT_MAXREDIRS => 3,
			CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
			CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
			CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$data, $limit): int {
				if (strlen($data) + strlen($chunk) > $limit) {
					return 0;
				}

				$data .= $chunk;

				return strlen($chunk);
			}
		]);

		if (!curl_exec($ch) || curl_getinfo($ch, CURLINFO_HTTP_CODE) !== 200) {
			$status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);

			throw new \RuntimeException('GitHub HTTP ' . $status . ', curl ' . curl_errno($ch), $status);
		}

		return $data;
	}
}
