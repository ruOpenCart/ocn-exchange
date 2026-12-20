<?php
namespace Opencart\System\Library\Extension\OcnExchange\Kit;

/**
 * Product versions follow SemVer 2.0. OpenCart and PHP versions are compared by numeric components.
 */
final class Version {
	private const SEMVER = '/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-((?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*)(?:\.(?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*))*))?(?:\+([0-9a-zA-Z-]+(?:\.[0-9a-zA-Z-]+)*))?$/D';

	public static function valid(string $version): bool {
		return (bool)preg_match(self::SEMVER, $version);
	}

	public static function prerelease(string $version): bool {
		return preg_match(self::SEMVER, $version, $match) === 1 && ($match[4] ?? '') !== '';
	}

	/**
	 * Precedence by SemVer 2.0: build metadata is ignored, 1.0.0-beta.2 < 1.0.0-beta.11 < 1.0.0-rc.1 < 1.0.0.
	 */
	public static function compare(string $a, string $b): int {
		if (!preg_match(self::SEMVER, $a, $x) || !preg_match(self::SEMVER, $b, $y)) {
			throw new \InvalidArgumentException('Not a SemVer version');
		}

		for ($i = 1; $i <= 3; $i++) {
			if ($x[$i] !== $y[$i]) {
				return self::compareDigits($x[$i], $y[$i]);
			}
		}

		$left = ($x[4] ?? '') === '' ? [] : explode('.', $x[4]);
		$right = ($y[4] ?? '') === '' ? [] : explode('.', $y[4]);

		if (!$left || !$right) {
			return count($right) <=> count($left);
		}

		foreach ($left as $index => $part) {
			if (!isset($right[$index])) {
				return 1;
			}

			$other = $right[$index];
			$numeric = ctype_digit($part);

			if ($numeric !== ctype_digit($other)) {
				return $numeric ? -1 : 1;
			}

			$result = $numeric ? self::compareDigits($part, $other) : strcmp($part, $other);

			if ($result !== 0) {
				return $result <=> 0;
			}
		}

		return count($left) < count($right) ? -1 : 0;
	}

	// SemVer numeric identifiers have no size limit and no leading zeros.
	private static function compareDigits(string $a, string $b): int {
		return (strlen($a) <=> strlen($b)) ?: (strcmp($a, $b) <=> 0);
	}

	/**
	 * Leading numeric components only: "8.3.6-1ubuntu" is [8, 3, 6], "4.1.0.4" is [4, 1, 0, 4].
	 *
	 * @return list<int>
	 */
	public static function numbers(string $version): array {
		preg_match('/^\d+(?:\.\d+)*/', trim($version), $match);

		return $match ? array_map('intval', explode('.', $match[0])) : [];
	}

	/**
	 * Missing components count as zero, so 8.1 equals 8.1.0 and 4.1.0.4 is greater than 4.1.0.
	 */
	public static function compareNumbers(string $a, string $b): int {
		$x = self::numbers($a);
		$y = self::numbers($b);

		for ($i = 0, $count = max(count($x), count($y)); $i < $count; $i++) {
			$result = ($x[$i] ?? 0) <=> ($y[$i] ?? 0);

			if ($result !== 0) {
				return $result;
			}
		}

		return 0;
	}
}
