<?php
declare(strict_types=1);

namespace Ocn\Exchange;

use DomainException;

/** Keep insertion order, scores and byte offsets in RAM, rows on temporary storage. */
final class FlowMerge {
	private array $scores = [];
	private array $offsets = [];
	private $file;
	private int $size = 0;

	public function __construct() {
		$this->file = tmpfile();
		if (!$this->file) throw new DomainException('flow_limit');
	}

	public function add(string $key, int $score, array $row, string $origin): void {
		if (isset($this->scores[$key]) && $score >= $this->scores[$key]) return;
		if (!isset($this->scores[$key]) && count($this->scores) >= 200000) throw new DomainException('flow_limit');
		$data = json_encode([$row, $origin], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n";
		$length = strlen($data);
		if ($this->size + $length > 268435456 || fwrite($this->file, $data) !== $length) throw new DomainException('flow_limit');
		$this->scores[$key] = $score;
		$this->offsets[$key] = $this->size;
		$this->size += $length;
	}

	public function rows(): \Generator {
		$this->scores = [];
		foreach ($this->offsets as $offset) {
			if (ftell($this->file) !== $offset && fseek($this->file, $offset) !== 0) throw new DomainException('flow_limit');
			$data = fgets($this->file);
			if ($data === false) throw new DomainException('flow_limit');
			yield json_decode($data, true, 4, JSON_THROW_ON_ERROR);
		}
	}
}
