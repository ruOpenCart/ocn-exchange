<?php
declare(strict_types=1);

namespace Ocn\Exchange;

use DomainException;
use XMLReader;
use ZipArchive;

/** Reads only a private upload. No extraction, formula evaluation or floating point conversion. */
final class ImportReader {
	private const INPUT = 8388608;
	private const EXPANDED = 16777216;
	private const CELLS = 1000128;
	private const ARCHIVE = 100663296;
	private const STRINGS = 250000;
	private const COLUMNS = 128;
	private const MAX_ROW = 65536;
	private const MAX_VALUE = 32767;
	private const FORMAT = 'error_reader_format';
	private const LIMIT = 'error_reader_limit';
	private const UNSAFE = 'error_reader_unsafe';
	private const ENCODING = 'error_reader_encoding';
	private const CELL = 'error_reader_cell';

	private array $names = [];
	private array $tables = [];
	private int $cells = 0;
	private int $rowCount = 0;
	private int $bytes = 0;

	public function __construct(
		private string $path,
		private string $format,
		private string $delimiter = ';',
		private string $encoding = 'UTF-8',
		private bool $categories = false
	) {
		$size = @filesize($path);
		if (!$size) {
			throw new DomainException(self::FORMAT);
		}
		if ($size > self::INPUT) {
			throw new DomainException(self::LIMIT);
		}
		if ($format === 'xlsx') {
			$this->book();
		} elseif ($format === 'csv') {
			if ($delimiter === 'tab') {
				$this->delimiter = "\t";
			}
			if (!in_array($this->delimiter, [';', ',', "\t"], true) || !in_array($encoding, ['UTF-8', 'Windows-1251'], true)) {
				throw new DomainException(self::FORMAT);
			}
			$this->names = ['CSV'];
		} elseif ($format === 'xml' || $format === 'yml') {
			require_once __DIR__ . '/xml_reader_table.php';
			$this->names = [strtoupper($format)];
		} else {
			throw new DomainException(self::FORMAT);
		}
	}

	public function sheets(): array {
		return $this->names;
	}

	/** @return \Generator<int,list<string>> Original worksheet row or CSV record, starting at one. */
	public function rows(int $sheet): \Generator {
		if (!isset($this->names[$sheet])) {
			throw new DomainException(self::FORMAT);
		}
		if ($this->format === 'xlsx') {
			[$file, $count] = $this->tables[$sheet];
			if (!rewind($file)) {
				throw new DomainException(self::FORMAT);
			}
			while ($count--) {
				$line = fgets($file);
				if (!$line || !str_ends_with($line, "\n")) {
					throw new DomainException(self::FORMAT);
				}
				[$number, $row] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
				yield $number => $row;
			}
		} elseif ($this->format !== 'csv') {
			yield from (new XmlReaderTable($this->path, $this->format, $this->categories))->rows();
		} else {
			yield from $this->csv();
		}
	}

	/** Bound records before allocating an array. fgetcsv alone permits unlimited fields and quoted lines. */
	private function csv(): \Generator {
		$file = @fopen($this->path, 'rb');
		if (!$file) {
			throw new DomainException(self::FORMAT);
		}
		try {
			if (fread($file, 3) !== "\xEF\xBB\xBF") {
				rewind($file);
			} elseif ($this->encoding !== 'UTF-8') {
				throw new DomainException(self::ENCODING);
			}
			$number = 0;
			$record = '';
			$quoted = false;
			$fields = 1;
			while (($line = fgets($file, self::MAX_ROW + 2)) !== false) {
				$record .= $line;
				if (strlen($record) > self::MAX_ROW) {
					throw new DomainException(self::LIMIT);
				}
				$length = strlen($line);
				for ($i = 0; $i < $length; $i++) {
					if ($line[$i] === '"') {
						if ($quoted && ($line[$i + 1] ?? '') === '"') {
							$i++;
							continue;
						}
						if ((!$quoted && $i && $line[$i - 1] !== $this->delimiter)
							|| ($quoted && isset($line[$i + 1]) && !in_array($line[$i + 1], [$this->delimiter, "\r", "\n"], true))) {
							throw new DomainException(self::FORMAT);
						}
						$quoted = !$quoted;
					} elseif (!$quoted && $line[$i] === "\r" && ($line[$i + 1] ?? '') !== "\n") {
						throw new DomainException(self::FORMAT);
					} elseif (!$quoted && $line[$i] === $this->delimiter && ++$fields > self::COLUMNS) {
						throw new DomainException(self::LIMIT);
					}
				}
				if ($quoted) {
					continue;
				}
				// One header record plus up to 100,000 data rows.
				if (++$number > 100001) {
					throw new DomainException(self::LIMIT);
				}
				if ($this->encoding !== 'UTF-8') {
					$record = @iconv($this->encoding, 'UTF-8', $record);
				}
				if ($record === false || str_contains($record, "\0") || !mb_check_encoding($record, 'UTF-8')) {
					throw new DomainException(self::ENCODING);
				}
				$row = str_getcsv($record, $this->delimiter, '"', '');
				if (count($row) !== $fields) {
					throw new DomainException(self::FORMAT);
				}
				$row[0] ??= '';
				$this->checkRow($row);
				yield $number => $row;
				$record = '';
				$fields = 1;
			}
			if ($quoted || !$number || !feof($file)) {
				throw new DomainException(self::FORMAT);
			}
		} finally {
			fclose($file);
		}
	}

	private function checkRow(array $row): void {
		$lengths = array_map('strlen', $row);
		$size = array_sum($lengths);
		$this->bytes += $size;
		if ($size > self::MAX_ROW || max($lengths) > self::MAX_VALUE || $this->bytes > self::EXPANDED) {
			throw new DomainException(self::LIMIT);
		}
	}

	/** Inspect all parts, including unselected worksheets. Never use the archive's paths on disk. */
	private function book(): void {
		if (!class_exists(ZipArchive::class) || !class_exists(XMLReader::class)) {
			throw new DomainException(self::FORMAT);
		}
		$zip = new ZipArchive();
		if (@$zip->open($this->path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
			throw new DomainException(self::FORMAT);
		}
		try {
			$entries = [];
			$size = 0;
			if ($zip->numFiles > 256) {
				throw new DomainException(self::LIMIT);
			}
			for ($i = 0; $i < $zip->numFiles; $i++) {
				$stat = $zip->statIndex($i);
				$name = $stat['name'] ?? '';
				if (!$name || isset($entries[strtolower($name)]) || strlen($name) > 255
					|| preg_match('~(?:^/|//|(?:^|/)\.{1,2}(?:/|$)|[\\\\:%\x00-\x1f]|externalLinks|vbaProject|macrosheets|activex|embeddings)~i', $name)
					|| !in_array($stat['comp_method'], [ZipArchive::CM_STORE, ZipArchive::CM_DEFLATE], true)
					|| $stat['encryption_method'] !== ZipArchive::EM_NONE) {
					throw new DomainException(self::UNSAFE);
				}
				$size += $stat['size'];
				if ($size > self::ARCHIVE) {
					throw new DomainException(self::LIMIT);
				}
				if (str_ends_with($name, '/') && !$stat['size']) {
					continue;
				}
				if (!preg_match('/\.(xml|rels)$/iD', $name)) {
					throw new DomainException(self::UNSAFE);
				}
				$entries[strtolower($name)] = $stat;
			}
			foreach (['[content_types].xml', '_rels/.rels', 'xl/workbook.xml', 'xl/_rels/workbook.xml.rels'] as $required) {
				if (!isset($entries[$required])) {
					throw new DomainException(self::FORMAT);
				}
			}
			// Read shared strings first. A worksheet can refer to a string many times.
			ksort($entries);
			$shared = $links = $sheets = $tables = [];
			foreach ($entries as $name => $stat) {
				$elements = $this->elements($zip, $stat);
				if (preg_match('~^xl/worksheets/[^/]+\.xml$~D', $name)) {
					if (count($tables) >= 16) {
						throw new DomainException(self::LIMIT);
					}
					$tables[$name] = $this->worksheet($elements, $shared);
					continue;
				}
				foreach ($elements as $node) {
					if ($name === 'xl/sharedstrings.xml') {
						if ($node->localName === 'si') {
							if (count($shared) >= self::STRINGS) {
								throw new DomainException(self::LIMIT);
							}
							$shared[] = '';
						} elseif ($node->localName === 't' && $shared) {
							$index = array_key_last($shared);
							$shared[$index] .= $node->readString();
							if (strlen($shared[$index]) > self::MAX_VALUE) {
								throw new DomainException(self::LIMIT);
							}
						}
					} elseif ($name === 'xl/_rels/workbook.xml.rels' && $node->localName === 'Relationship') {
						$id = $node->getAttribute('Id');
						if (count($links) > 256 || !$id || isset($links[$id])) {
							throw new DomainException(self::FORMAT);
						}
						$target = strtolower((string)$node->getAttribute('Target'));
						$links[$id] = str_starts_with($target, '/') ? substr($target, 1) : 'xl/' . $target;
					} elseif ($name === 'xl/workbook.xml' && $node->localName === 'sheet') {
						$id = $node->getAttribute('r:id') ?? $node->getAttributeNs('id', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');
						$title = $node->getAttribute('name');
						if (!$id || $title === null || $title === '' || isset($sheets[$id]) || strlen($title) > 128) {
							throw new DomainException(self::FORMAT);
						}
						$sheets[$id] = $title;
						if (count($sheets) > 16) {
							throw new DomainException(self::LIMIT);
						}
					}
				}
			}
			if (!$sheets || count($sheets) !== count($tables)) {
				throw new DomainException(self::FORMAT);
			}
			foreach ($sheets as $id => $title) {
				$path = $links[$id] ?? '';
				if (!isset($tables[$path])) {
					throw new DomainException(self::FORMAT);
				}
				$this->names[] = $title;
				$this->tables[] = $tables[$path];
				unset($tables[$path]);
			}
		} finally {
			$zip->close();
		}
	}

	/** @return \Generator<int,XMLReader> */
	private function elements(\ZipArchive $zip, array $stat): \Generator {
		// Bound actual decompression and verify the complete part before parsing.
		$file = tmpfile();
		$source = $zip->getStream($stat['name']);
		if (!$file || !$source) {
			throw new DomainException(self::FORMAT);
		}
		$crc = hash_init('crc32b');
		$remaining = $stat['size'];
		$tail = '';
		while ($remaining > 0) {
			$chunk = fread($source, min(65536, $remaining));
			if ($chunk === false || $chunk === '' || fwrite($file, $chunk) !== strlen($chunk)) {
				throw new DomainException(self::FORMAT);
			}
			$remaining -= strlen($chunk);
			hash_update($crc, $chunk);
			$xml = $tail . $chunk;
			$tail = substr($xml, -10);

			if (str_contains($xml, "\0") || stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
				throw new DomainException(self::UNSAFE);
			}
		}
		if (fread($source, 1) !== '' || !fflush($file) || hash_final($crc) !== sprintf('%08x', $stat['crc'])) {
			throw new DomainException(self::FORMAT);
		}
		fclose($source);
		$reader = new XMLReader();
		$previous = libxml_use_internal_errors(true);
		try {
			libxml_clear_errors();
			if (!$reader->open(stream_get_meta_data($file)['uri'], 'UTF-8', LIBXML_NONET | LIBXML_COMPACT)) {
				throw new DomainException(self::FORMAT);
			}
			while ($reader->read()) {
				if (libxml_get_last_error()) {
					throw new DomainException(self::FORMAT);
				}
				if ($reader->nodeType === XMLReader::DOC_TYPE || $reader->nodeType === XMLReader::ENTITY_REF) {
					throw new DomainException(self::UNSAFE);
				}
				if ($reader->depth > 48 || $reader->attributeCount > 128) {
					throw new DomainException(self::LIMIT);
				}
				if ($reader->nodeType !== XMLReader::ELEMENT) {
					continue;
				}
				if ($reader->localName === 'f' || $reader->localName === 'formula') {
					throw new DomainException(self::CELL);
				}
				if ($reader->localName === 'Relationship') {
					$target = (string)$reader->getAttribute('Target');
					if (strcasecmp($reader->getAttribute('TargetMode') ?? 'Internal', 'Internal')
						|| preg_match('~(?:^//|:|\\\\|%|[\x00-\x1F])~', $target)
						|| preg_match('~externalLink|vbaProject|oleObject|macroSheet~i', (string)$reader->getAttribute('Type'))) {
						throw new DomainException(self::UNSAFE);
					}
				}
				if (preg_match('/macroEnabled|vbaProject|macroSheet/i', (string)$reader->getAttribute('ContentType'))) {
					throw new DomainException(self::UNSAFE);
				}
				yield $reader;
			}
			if (libxml_get_last_error()) {
				throw new DomainException(self::FORMAT);
			}
		} finally {
			$reader->close();
			libxml_clear_errors();
			libxml_use_internal_errors($previous);
		}
	}

	/** Ignore the unreliable dimension hint. Validate and bound actual cell references. */
	private function worksheet(\Generator $elements, array $shared): array {
		$table = tmpfile();
		if (!$table) {
			throw new DomainException(self::FORMAT);
		}
		$count = 0;
		$row = [];
		$number = 0;
		$column = -1;
		$type = '';
		$value = '';
		foreach ($elements as $node) {
			$tag = $node->localName;
			if ($tag === 'row' || $tag === 'c') {
				if ($column >= 0) {
					$row[$column] = $this->cell($type, $value, $shared);
				}
				if ($tag === 'row') {
					if ($number) {
						$this->checkRow($row);
						$this->record($table, $number, $row, $count);
					}
					$next = $node->getAttribute('r') ?? (string)($number + 1);
					if (!ctype_digit($next) || (int)$next <= $number) {
						throw new DomainException(self::FORMAT);
					}
					$number = (int)$next;
					if ($number > self::CELLS || ++$this->rowCount > 100016) {
						throw new DomainException(self::LIMIT);
					}
					$row = [''];
					$column = -1;
					continue;
				}
				if (!$number) {
					throw new DomainException(self::FORMAT);
				}
				$ref = $node->getAttribute('r');
				$next = $column + 1;
				if ($ref !== null) {
					if (!preg_match('/^([A-Z]{1,3})(\d+)$/D', $ref, $match) || (int)$match[2] !== $number) {
						throw new DomainException(self::FORMAT);
					}
					$next = 0;
					foreach (str_split($match[1]) as $letter) {
						$next = $next * 26 + ord($letter) - 64;
					}
					$next--;
				}
				if ($next <= $column) {
					throw new DomainException(self::FORMAT);
				}
				$this->cells += $next - $column;
				if ($this->cells > self::CELLS || $next >= self::COLUMNS) {
					throw new DomainException(self::LIMIT);
				}
				$column = $next;
				$row = array_pad($row, $column + 1, '');
				$type = $node->getAttribute('t') ?? 'n';
				$value = '';
			} elseif ($column >= 0 && ($tag === 'v' || ($type === 'inlineStr' && $tag === 't'))) {
				$value .= $node->readString();
				if (strlen($value) > self::MAX_VALUE) {
					throw new DomainException(self::LIMIT);
				}
			}
		}
		if ($number) {
			if ($column >= 0) {
				$row[$column] = $this->cell($type, $value, $shared);
			}
			$this->checkRow($row);
			$this->record($table, $number, $row, $count);
		}
		if (!fflush($table)) {
			throw new DomainException(self::FORMAT);
		}
		return [$table, $count];
	}

	private function record($table, int $number, array $row, int &$count): void {
		$line = json_encode([$number, $row], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n";
		if (fwrite($table, $line) !== strlen($line)) {
			throw new DomainException(self::FORMAT);
		}
		$count++;
	}

	private function cell(string $type, string $value, array $shared): string {
		if ($type === 's') {
			if (!ctype_digit($value) || !isset($shared[(int)$value])) {
				throw new DomainException(self::FORMAT);
			}
			return $shared[(int)$value];
		}
		if (!in_array($type, ['n', 'inlineStr', 'str', 'd', 'b'], true)) {
			throw new DomainException(self::CELL);
		}
		return $value;
	}
}
