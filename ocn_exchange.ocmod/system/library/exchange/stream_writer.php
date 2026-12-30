<?php
declare(strict_types=1);

namespace Ocn\Exchange;

use InvalidArgumentException;
use RuntimeException;
use XMLWriter;
use ZipArchive;

/** Single pass over rows. Only the current row and workbook metadata stay in memory. */
final class StreamWriter {
	private const MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
	private const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
	private const RELS = 'http://schemas.openxmlformats.org/package/2006/relationships';
	private const MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.';
	private const STYLES = <<<'XML'
<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
	<numFmts count="1"><numFmt numFmtId="164" formatCode="0.0000"/></numFmts>
	<fonts count="2">
		<font><sz val="11"/><name val="Calibri"/></font>
		<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>
	</fonts>
	<fills count="3">
		<fill><patternFill patternType="none"/></fill>
		<fill><patternFill patternType="gray125"/></fill>
		<fill><patternFill patternType="solid"><fgColor rgb="FF185680"/><bgColor indexed="64"/></patternFill></fill>
	</fills>
	<borders count="1"><border/></borders>
	<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>
	<cellXfs count="5">
		<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>
		<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment vertical="center"/></xf>
		<xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>
		<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>
		<xf numFmtId="1" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>
	</cellXfs>
	<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>
</styleSheet>
XML;

	public function __construct(private ?string $temporaryDirectory = null) {
	}

	public function write(string $path, array $types, iterable $rows, array $header = []): void {
		$this->writeSheets($path, [['name' => 'Sheet1', 'types' => $types, 'rows' => $rows, 'header' => $header]]);
	}

	/** @param iterable<array{name:string,types:list<string>,rows:iterable,header?:list<string>}> $sheets */
	public function writeSheets(string $path, iterable $sheets): void {
		if (!class_exists(ZipArchive::class) || !class_exists(XMLWriter::class)) {
			throw new RuntimeException('XLSX requires ZipArchive and XMLWriter');
		}
		$files = [];
		$zip = new ZipArchive();
		try {
			$archive = $files[] = $this->temporaryFile();
			if ($zip->open($archive, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
				throw new RuntimeException('Cannot create XLSX');
			}
			$names = [];
			foreach ($sheets as $sheet) {
				$name = $sheet['name'];
				$key = mb_strtolower($name, 'UTF-8');
				if (isset($names[$key]) || count($names) >= 16 || trim($name) === '' || mb_strlen($name, 'UTF-8') > 31
					|| trim($name, "'") !== $name || strpbrk($name, ':\\/?*[]') !== false || preg_match('/[\p{Cc}\x{FFFE}\x{FFFF}]/u', $name) !== 0) {
					throw new InvalidArgumentException('Invalid or duplicate worksheet name or too many sheets');
				}
				$names[$key] = $name;
				$number = count($names);
				$file = $files[] = $this->temporaryFile();
				$this->worksheet($file, $sheet['types'], $sheet['rows'], $sheet['header'] ?? []);
				if (!$zip->addFile($file, "xl/worksheets/sheet$number.xml")) {
					throw new RuntimeException('Cannot add XLSX worksheet');
				}
			}
			if (!$names) {
				throw new InvalidArgumentException('Missing worksheets');
			}
			$this->metadata($zip, array_values($names));
			if (!$zip->close()) {
				throw new RuntimeException('Cannot finish XLSX');
			}
			// Publish only the completed archive, including when writing to php://output.
			$size = filesize($archive);
			$input = fopen($archive, 'rb');
			if (!$input) {
				throw new RuntimeException('Cannot open XLSX');
			}
			try {
				if (!$size || file_put_contents($path, $input) !== $size) {
					throw new RuntimeException('Incomplete XLSX write');
				}
			} finally {
				fclose($input);
			}
		} finally {
			// libzip reads added files lazily. Release it before removing them on Windows.
			unset($zip);
			foreach ($files as $file) {
				if (is_file($file)) {
					unlink($file);
				}
			}
		}
	}

	private function temporaryFile(): string {
		$file = tempnam($this->temporaryDirectory ?? sys_get_temp_dir(), 'ocx');
		if ($file === false) {
			throw new RuntimeException('Cannot create temporary XLSX file');
		}
		return $file;
	}

	private function metadata(ZipArchive $zip, array $names): void {
		$root = '<Relationships xmlns="' . self::RELS . '">';
		$links = $root . '<Relationship Id="styles" Type="' . self::REL . '/styles" Target="styles.xml"/>';
		$book = '<workbook xmlns="' . self::MAIN . '" xmlns:r="' . self::REL . '"><sheets>';
		$parts = '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
			. '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
			. '<Default Extension="xml" ContentType="application/xml"/>'
			. '<Override PartName="/xl/workbook.xml" ContentType="' . self::MIME . 'sheet.main+xml"/>'
			. '<Override PartName="/xl/styles.xml" ContentType="' . self::MIME . 'styles+xml"/>';
		foreach ($names as $index => $name) {
			$id = $index + 1;
			$file = "worksheets/sheet$id.xml";
			$links .= '<Relationship Id="rId' . $id . '" Type="' . self::REL . '/worksheet" Target="' . $file . '"/>';
			$book .= '<sheet name="' . htmlspecialchars($name, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '" sheetId="' . $id . '" r:id="rId' . $id . '"/>';
			$parts .= '<Override PartName="/xl/' . $file . '" ContentType="' . self::MIME . 'worksheet+xml"/>';
		}
		foreach ([
			'[Content_Types].xml' => $parts . '</Types>',
			'_rels/.rels' => $root . '<Relationship Id="rId1" Type="' . self::REL . '/officeDocument" Target="xl/workbook.xml"/></Relationships>',
			'xl/workbook.xml' => $book . '</sheets></workbook>',
			'xl/_rels/workbook.xml.rels' => $links . '</Relationships>',
			'xl/styles.xml' => self::STYLES
		] as $file => $xml) {
			if (!$zip->addFromString($file, $xml)) {
				throw new RuntimeException('Cannot add XLSX metadata');
			}
		}
	}

	private function worksheet(string $file, array $types, iterable $rows, array $header): void {
		$types = $types ?: array_fill(0, count($header), 'text');
		if (!$types || !array_is_list($types) || count($types) > 16384 || !array_is_list($header) || ($header && count($types) !== count($header))) {
			throw new InvalidArgumentException('Unexpected column count');
		}
		$xml = new XMLWriter();
		$xml->openMemory();
		$xml->startDocument('1.0', 'UTF-8');
		$xml->startElement('worksheet');
		$xml->writeAttribute('xmlns', self::MAIN);
		if ($header) {
			$xml->writeRaw('<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>');
		}
		$xml->startElement('cols');
		$letters = $styles = [];
		foreach ($types as $i => $type) {
			$number = $i + 1;
			$letter = '';
			for ($n = $number; $n; $n = intdiv($n - 1, 26)) {
				$letter = chr(65 + ($n - 1) % 26) . $letter;
			}
			$letters[] = $letter;
			$style = $styles[] = match ($type) {
				'text' => 2,
				'decimal' => 3,
				'integer', 'stock' => 4,
				default => throw new InvalidArgumentException('Unknown type')
			};
			$width = min(60, max([2 => 28, 3 => 19, 4 => 14][$style], mb_strwidth($header[$i] ?? '', 'UTF-8') + 5));
			$xml->writeRaw('<col min="' . $number . '" max="' . $number . '" width="' . $width . '" customWidth="1" style="' . $style . '"/>');
		}
		$xml->endElement();
		$xml->startElement('sheetData');
		$handle = fopen($file, 'wb');
		if (!$handle) {
			throw new RuntimeException('Cannot open XLSX worksheet');
		}
		try {
			$line = 0;
			if ($header) {
				$this->row($xml, ++$line, $header, $letters, []);
			}
			foreach (checkedRows($types, $rows) as $row) {
				if (++$line > 1048576) {
					throw new InvalidArgumentException('Too many XLSX rows');
				}
				$this->row($xml, $line, $row, $letters, $styles);
				$this->flush($xml, $handle);
			}
			$xml->endElement();
			if ($header) {
				$xml->writeRaw('<autoFilter ref="A1:' . $letter . $line . '"/>');
			}
			$xml->endElement();
			$xml->endDocument();
			$this->flush($xml, $handle);
			if (!fflush($handle)) {
				throw new RuntimeException('Cannot flush XLSX worksheet');
			}
		} finally {
			fclose($handle);
		}
	}

	private function row(XMLWriter $xml, int $line, array $row, array $letters, array $styles): void {
		$xml->startElement('row');
		$xml->writeAttribute('r', (string)$line);
		if (!$styles) {
			$xml->writeAttribute('ht', '22');
			$xml->writeAttribute('customHeight', '1');
		}
		foreach ($row as $i => $value) {
			$style = $styles[$i] ?? 1;
			$xml->startElement('c');
			$xml->writeAttribute('r', $letters[$i] . $line);
			$xml->writeAttribute('s', (string)$style);
			if ($style <= 2) {
				if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x{FFFE}\x{FFFF}]/u', $value) !== 0 || mb_strlen($value, 'UTF-8') > 32767) {
					throw new InvalidArgumentException('Invalid XLSX text');
				}
				$xml->writeAttribute('t', 'inlineStr');
				$xml->startElement('is');
				$xml->startElement('t');
				$xml->writeAttribute('xml:space', 'preserve');
				$xml->text($value);
				$xml->endElement();
				$xml->endElement();
			} elseif ($value !== '') {
				$xml->writeElement('v', $value);
			}
			$xml->endElement();
		}
		$xml->endElement();
	}

	private function flush(XMLWriter $xml, $handle): void {
		$chunk = $xml->outputMemory();
		if (fwrite($handle, $chunk) !== strlen($chunk)) {
			throw new RuntimeException('Incomplete XLSX worksheet');
		}
	}
}
