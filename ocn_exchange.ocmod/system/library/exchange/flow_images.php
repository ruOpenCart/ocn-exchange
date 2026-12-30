<?php
declare(strict_types=1);

namespace Ocn\Exchange;

use DomainException;
use OcnExchange\Source;

require_once __DIR__ . '/../source.php';

/** A preview validates the same bytes as a full run, with no filesystem writes. */
final class FlowImages {
	private array $paths = [];
	private array $pending = [];
	private int $received = 0;
	private int $encoded = 0;

	public function rows(iterable $rows, array $fields, bool $stage): \Generator {
		foreach ($rows as $row) {
			foreach (array_intersect(['image','images'], $fields) as $field) {
				if (!isset($row[$field]) || $row[$field] === '') {
					continue;
				}
				$values = $field === 'images' ? explode('|', $row[$field]) : [$row[$field]];
				foreach ($values as $i => $value) {
					$url = trim((string)$value);
					if (str_starts_with($url, 'catalog/')) {
						continue;
					}
					$values[$i] = $this->paths[$url] ??= $this->prepare($url, $stage);
				}
				$row[$field] = implode('|', $values);
			}
			yield $row;
		}
	}

	private function prepare(string $url, bool $stage): string {
		if (count($this->paths) >= 20 || $this->received >= 33554432) {
			throw new DomainException('flow_limit');
		}
		try {
			$data = Source::image($url);
		} catch (\RuntimeException $e) {
			throw new DomainException($e->getMessage() === 'source_size' ? 'flow_limit' : 'flow_image');
		}
		$this->received += strlen($data);
		if ($this->received > 33554432) {
			throw new DomainException('flow_limit');
		}
		$info = @getimagesizefromstring($data);
		$ext = match ($info[2] ?? 0) {
			IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp', default => ''
		};
		$suffix = strtolower(pathinfo($url, PATHINFO_EXTENSION));
		if (!$ext || ($suffix === 'jpeg' ? 'jpg' : $suffix) !== $ext || !$info[0] || !$info[1]
			|| $info[0] > 8192 || $info[1] > 8192 || $info[0] * $info[1] > 8000000
			|| !function_exists('imagecreatefromstring') || ($ext === 'webp' && !function_exists('imagewebp'))) {
			throw new DomainException('flow_image');
		}
		// Never publish original bytes, even when the header looks like a supported image.
		$image = @imagecreatefromstring($data);
		if (!$image || imagesx($image) !== $info[0] || imagesy($image) !== $info[1]) {
			throw new DomainException('flow_image');
		}
		imagesavealpha($image, true);
		ob_start();
		try {
			$ok = match ($ext) {
				'jpg'=>@imagejpeg($image, null, 90), 'png'=>@imagepng($image), 'webp'=>@imagewebp($image, null, 90)
			};
			$bytes = ob_get_contents();
		} finally {
			ob_end_clean();
		}
		if (!$ok || !$bytes || !@getimagesizefromstring($bytes)) {
			throw new DomainException('flow_image');
		}
		$this->encoded += strlen($bytes);
		if (strlen($bytes) > 4194304 || $this->encoded > 33554432) {
			throw new DomainException('flow_limit');
		}
		$path = 'catalog/ocn_exchange/' . hash('sha256', $bytes) . '.' . $ext;
		if ($stage) {
			$this->pending[$path] = $bytes;
		}
		return $path;
	}

	public function save(): void {
		if (!$this->pending) {
			return;
		}
		$root = realpath(DIR_IMAGE . 'catalog');
		if (!$root || is_link(DIR_IMAGE . 'catalog')) {
			throw new DomainException('flow_image');
		}
		$dir = $root . DIRECTORY_SEPARATOR . 'ocn_exchange';
		if ((!is_dir($dir) && !@mkdir($dir, 0755) && !is_dir($dir)) || is_link($dir) || realpath($dir) !== $dir) {
			throw new DomainException('flow_image');
		}
		foreach ($this->pending as $path => $bytes) {
			$file = $dir . DIRECTORY_SEPARATOR . basename($path);
			$handle = @fopen($file, 'xb');
			if (!$handle) {
				if (!is_link($file) && is_file($file) && hash_file('sha256', $file) === hash('sha256', $bytes)) {
					continue;
				}
				throw new DomainException('flow_image');
			}
			$ok = @fwrite($handle, $bytes) === strlen($bytes) && @fflush($handle);
			if (!fclose($handle) || !$ok) {
				@unlink($file);
				throw new DomainException('flow_image');
			}
		}
		$this->pending = [];
	}
}
