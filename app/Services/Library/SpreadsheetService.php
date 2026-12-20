<?php

namespace App\Services\Library;

use Illuminate\Http\UploadedFile;
use InvalidArgumentException;
use RuntimeException;
use ZipArchive;

class SpreadsheetService
{
    /**
     * Read CSV or XLSX upload into normalized headers + rows.
     *
     * @return array{headers: array<int, string>, rows: array<int, array{row: int, data: array<string, mixed>}>}
     */
    public function read(UploadedFile $file): array
    {
        $extension = strtolower($file->getClientOriginalExtension());

        return match ($extension) {
            'xlsx' => $this->readXlsx($file->getRealPath()),
            'csv', 'txt' => $this->readCsv($file->getRealPath()),
            default => throw new InvalidArgumentException('Unsupported file type. Please upload .xlsx or .csv file.'),
        };
    }

    /**
     * Write a CSV string (UTF-8 BOM for Excel compatibility).
     */
    public function csvBytes(array $headers, array $rows = []): string
    {
        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, $headers, ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($stream, array_map(fn ($v) => is_array($v) ? implode(' | ', $v) : $v, $row), ',', '"', '');
        }
        rewind($stream);
        $content = stream_get_contents($stream);
        fclose($stream);

        return "\xEF\xBB\xBF".$content;
    }

    /**
     * Build a minimal valid XLSX file on a temp path and return it.
     */
    public function buildXlsx(array $headers, array $rows = []): string
    {
        $path = tempnam(sys_get_temp_dir(), 'libxlsx_');
        if ($path === false) {
            throw new RuntimeException('Unable to create temporary file.');
        }

        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Unable to create XLSX archive.');
        }

        $sheetRows = [];
        $allRows = array_merge([$headers], $rows);
        foreach ($allRows as $rowIndex => $rowValues) {
            $rowNumber = $rowIndex + 1;
            $cells = '';
            foreach (array_values($rowValues) as $colIndex => $value) {
                $ref = $this->columnLetter($colIndex).$rowNumber;
                $text = htmlspecialchars((string) ($value ?? ''), ENT_XML1 | ENT_QUOTES, 'UTF-8');
                $cells .= '<c r="'.$ref.'" t="inlineStr"><is><t xml:space="preserve">'.$text.'</t></is></c>';
            }
            $sheetRows[] = '<row r="'.$rowNumber.'">'.$cells.'</row>';
        }

        $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<sheetData>'.implode('', $sheetRows).'</sheetData></worksheet>';

        $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'</Types>';

        $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>';

        $workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="Books" sheetId="1" r:id="rId1"/></sheets></workbook>';

        $workbookRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'</Relationships>';

        $zip->addFromString('[Content_Types].xml', $contentTypes);
        $zip->addFromString('_rels/.rels', $rels);
        $zip->addFromString('xl/workbook.xml', $workbook);
        $zip->addFromString('xl/_rels/workbook.xml.rels', $workbookRels);
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
        $zip->close();

        return $path;
    }

    private function readCsv(string $path): array
    {
        $content = file_get_contents($path);
        if ($content === false) {
            throw new InvalidArgumentException('Unable to read CSV file.');
        }

        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
        if (! mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }

        $firstLine = strtok($content, "\r\n") ?: '';
        $delimiter = ',';
        $counts = [
            ',' => substr_count($firstLine, ','),
            ';' => substr_count($firstLine, ';'),
            "\t" => substr_count($firstLine, "\t"),
        ];
        arsort($counts);
        $delimiter = array_key_first($counts) ?: ',';

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $content);
        rewind($stream);

        $headers = null;
        $rows = [];
        $lineNo = 0;

        while (($cells = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            $lineNo++;
            if ($lineNo === 1) {
                $headers = $this->normalizeHeaders($cells);
                continue;
            }

            if ($this->rowIsEmpty($cells)) {
                continue;
            }

            $rows[] = [
                'row' => $lineNo,
                'data' => $this->combineRow($headers, $cells),
            ];
        }
        fclose($stream);

        if (! $headers || count(array_filter($headers)) === 0) {
            throw new InvalidArgumentException('CSV file is empty or missing a header row.');
        }

        return ['headers' => $headers, 'rows' => $rows];
    }

    private function readXlsx(string $path): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new InvalidArgumentException('Unable to open XLSX file.');
        }

        $sharedStrings = [];
        $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
        if ($sharedXml !== false) {
            $xml = $this->loadXml($sharedXml);
            if ($xml !== null) {
                foreach ($xml->si as $si) {
                    $text = '';
                    if (isset($si->t)) {
                        $text .= (string) $si->t;
                    }
                    foreach ($si->r as $run) {
                        $text .= (string) $run->t;
                    }
                    $sharedStrings[] = $text;
                }
            }
        }

        $sheetNames = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if ($name && preg_match('#^xl/worksheets/sheet\d+\.xml$#i', $name)) {
                $sheetNames[] = $name;
            }
        }
        natsort($sheetNames);
        $sheetPath = reset($sheetNames) ?: null;
        $sheetXml = $sheetPath ? $zip->getFromName($sheetPath) : false;
        $zip->close();

        if ($sheetXml === false) {
            throw new InvalidArgumentException('XLSX file does not contain a readable worksheet.');
        }

        $xml = $this->loadXml($sheetXml);
        if ($xml === null) {
            throw new InvalidArgumentException('Unable to parse XLSX worksheet XML.');
        }

        $headers = null;
        $rows = [];
        $fallbackRowNo = 0;
        $sheetData = $xml->sheetData ?? null;
        if ($sheetData === null) {
            throw new InvalidArgumentException('XLSX worksheet has no data.');
        }

        foreach ($sheetData->row as $rowNode) {
            $fallbackRowNo++;
            $rowNumber = isset($rowNode['r']) && (int) $rowNode['r'] > 0 ? (int) $rowNode['r'] : $fallbackRowNo;
            $cells = [];
            $autoCol = 0;

            foreach ($rowNode->c as $cell) {
                $ref = (string) ($cell['r'] ?? '');
                $colIndex = $ref !== '' ? $this->columnIndex($ref) : $autoCol;
                $autoCol = $colIndex + 1;

                $type = (string) ($cell['t'] ?? '');
                $value = '';
                if ($type === 's') {
                    $idx = (int) $cell->v;
                    $value = $sharedStrings[$idx] ?? '';
                } elseif ($type === 'inlineStr') {
                    if (isset($cell->is->t)) {
                        $value .= (string) $cell->is->t;
                    }
                    foreach ($cell->is->r as $run) {
                        $value .= (string) $run->t;
                    }
                } elseif ($type === 'b') {
                    $value = ((string) $cell->v) === '1' ? '1' : '0';
                } else {
                    $value = (string) ($cell->v ?? '');
                }

                $cells[$colIndex] = $value;
            }

            if ($cells !== []) {
                $maxCol = max(array_keys($cells));
                $ordered = [];
                for ($c = 0; $c <= $maxCol; $c++) {
                    $ordered[] = $cells[$c] ?? '';
                }
            } else {
                $ordered = [];
            }

            if ($headers === null) {
                if (count(array_filter(array_map('trim', $ordered))) === 0) {
                    continue;
                }
                $headers = $this->normalizeHeaders($ordered);
                continue;
            }

            if ($this->rowIsEmpty($ordered)) {
                continue;
            }

            $rows[] = [
                'row' => $rowNumber,
                'data' => $this->combineRow($headers, $ordered),
            ];
        }

        if (! $headers || count(array_filter($headers)) === 0) {
            throw new InvalidArgumentException('XLSX file is empty or missing a header row.');
        }

        return ['headers' => $headers, 'rows' => $rows];
    }

    private function loadXml(string $xmlString): ?\SimpleXMLElement
    {
        // Strip default namespace so property access works consistently across sheet/sharedStrings XML.
        $xmlString = preg_replace('/\sxmlns="[^"]*"/', '', $xmlString, 1);

        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($xmlString, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $xml === false ? null : $xml;
    }

    private function normalizeHeaders(array $cells): array
    {
        return array_map(function ($header) {
            $header = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header);
            $header = strtolower(trim($header));
            $header = preg_replace('/[\s\-]+/', '_', $header);

            return trim((string) $header, '_');
        }, $cells);
    }

    private function rowIsEmpty(array $cells): bool
    {
        foreach ($cells as $cell) {
            if (trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }

    private function combineRow(array $headers, array $cells): array
    {
        $data = [];
        foreach ($headers as $index => $header) {
            if ($header === '' || $header === null) {
                continue;
            }
            $value = $cells[$index] ?? '';
            $value = is_string($value) ? trim($value) : $value;
            $data[$header] = $value === '' ? null : $value;
        }

        return $data;
    }

    private function columnIndex(string $cellRef): int
    {
        if (! preg_match('/^([A-Za-z]+)/', $cellRef, $m)) {
            return 0;
        }

        $letters = strtoupper($m[1]);
        $index = 0;
        for ($i = 0; $i < strlen($letters); $i++) {
            $index = $index * 26 + (ord($letters[$i]) - 64);
        }

        return $index - 1;
    }

    private function columnLetter(int $index): string
    {
        $letter = '';
        $index++;
        while ($index > 0) {
            $mod = ($index - 1) % 26;
            $letter = chr(65 + $mod).$letter;
            $index = intdiv($index - 1, 26);
        }

        return $letter;
    }
}
