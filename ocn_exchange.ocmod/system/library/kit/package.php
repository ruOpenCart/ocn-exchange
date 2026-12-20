<?php
namespace Opencart\System\Library\Extension\OcnExchange\Kit;

require_once __DIR__ . '/version.php';

/**
 * The package's own install.json: code, product version, compatibility and OCN options.
 */
final class Package {
	private function __construct(private string $root, private array $manifest) {}

	/** The package this copy of the kit is embedded in. */
	public static function current(): self {
		static $package;

		return $package ??= self::load(dirname(__DIR__, 3));
	}

	public static function load(string $root): self {
		$json = is_file($root . '/install.json') ? file_get_contents($root . '/install.json') : false;
		$manifest = $json === false ? null : json_decode($json, true);

		return new self($root, is_array($manifest) ? $manifest : []);
	}

	public static function fromManifest(array $manifest): self {
		return new self('', $manifest);
	}

	public function root(): string {
		return $this->root;
	}

	public function code(): string {
		$code = $this->manifest['code'] ?? '';

		return is_string($code) && preg_match('/^[a-z][a-z0-9_]{1,63}$/D', $code) ? $code : '';
	}

	public function name(): string {
		return is_string($this->manifest['name'] ?? null) ? $this->manifest['name'] : $this->code();
	}

	/** Empty when the manifest carries no valid SemVer number, for example a 4.1.6.0 beta. */
	public function version(): string {
		$version = $this->manifest['version'] ?? '';

		return is_string($version) && Version::valid($version) ? $version : '';
	}

	public function rawVersion(): string {
		return is_string($this->manifest['version'] ?? null) ? $this->manifest['version'] : '';
	}

	/** @return array{repository: string, asset: string}|array{} */
	public function release(): array {
		$release = $this->manifest['ocn']['release'] ?? [];
		$repository = $release['repository'] ?? '';
		$asset = $release['asset'] ?? '';

		if (!is_string($repository) || !preg_match('~^[A-Za-z0-9-]+/[A-Za-z0-9._-]+$~D', $repository) || !is_string($asset) || !preg_match('/^[A-Za-z0-9._-]+\.zip$/D', $asset)) {
			return [];
		}

		return ['repository' => $repository, 'asset' => $asset];
	}

	/** @return array{route: string, module: string, icon: string, sort_order: int}|array{} */
	public function menu(): array {
		$menu = $this->manifest['ocn']['menu'] ?? [];
		$route = $menu['route'] ?? '';
		$module = $menu['module'] ?? '';
		$icon = $menu['icon'] ?? 'fa-solid fa-puzzle-piece';

		if (!is_string($route) || !str_starts_with($route, 'extension/' . $this->code() . '/') || !preg_match('~^[a-z0-9_/]+$~D', $route)) {
			return [];
		}

		return [
			'route' => $route,
			'module' => is_string($module) && str_starts_with($module, $this->code() . '.') ? $module : '',
			'icon' => is_string($icon) && preg_match('/^fa-(?:solid|regular|brands) fa-[a-z0-9-]+$/D', $icon) ? $icon : 'fa-solid fa-puzzle-piece',
			'sort_order' => (int)($menu['sort_order'] ?? 0)
		];
	}

	/** @return array{opencart_min: string, opencart_tested: list<string>, php_min: string}|array{} */
	public function compatibility(): array {
		$block = $this->manifest['compatibility'] ?? null;

		if (!is_array($block)) {
			return [];
		}

		$tested = array_values(array_filter((array)($block['opencart_tested'] ?? []), static fn($version): bool => is_string($version) && Version::numbers($version)));

		return [
			'opencart_min' => is_string($block['opencart_min'] ?? null) ? $block['opencart_min'] : '',
			'opencart_tested' => $tested,
			'php_min' => is_string($block['php_min'] ?? null) ? $block['php_min'] : ''
		];
	}

	/**
	 * Compares the running OpenCart and PHP with the manifest.
	 * OpenCart: below (under the minimum), tested (listed), untested (newer or older than the minimum but not listed), unknown.
	 * PHP: below, ok, unknown. The overall status is the worst of both.
	 */
	public function check(string $opencart = VERSION, string $php = PHP_VERSION): array {
		$block = $this->compatibility();
		$result = [
			'opencart' => ['current' => $opencart, 'min' => $block['opencart_min'] ?? '', 'tested' => $block['opencart_tested'] ?? [], 'status' => 'unknown'],
			'php' => ['current' => $php, 'min' => $block['php_min'] ?? '', 'status' => 'unknown']
		];

		if ($result['opencart']['min'] !== '' && Version::numbers($result['opencart']['min'])) {
			if (Version::compareNumbers($opencart, $result['opencart']['min']) < 0) {
				$result['opencart']['status'] = 'below';
			} else {
				$result['opencart']['status'] = 'untested';

				foreach ($result['opencart']['tested'] as $tested) {
					if (Version::compareNumbers($opencart, $tested) === 0) {
						$result['opencart']['status'] = 'tested';
						break;
					}
				}
			}
		}

		if ($result['php']['min'] !== '' && Version::numbers($result['php']['min'])) {
			$result['php']['status'] = Version::compareNumbers($php, $result['php']['min']) < 0 ? 'below' : 'ok';
		}

		$statuses = [$result['opencart']['status'], $result['php']['status']];
		$result['status'] = match (true) {
			in_array('below', $statuses, true) => 'below',
			in_array('unknown', $statuses, true) => 'unknown',
			$result['opencart']['status'] === 'untested' => 'untested',
			default => 'ok'
		};

		return $result;
	}
}
