<?php

namespace App\Imports\Customers\Readers;

use OpenSpout\Common\Helper\Escaper\XLSX;
use RuntimeException;
use XMLReader;

final readonly class XlsxCustomerReader
{
    private const MAX_SHARED_STRINGS = 100000;

    private const MAX_STYLE_ENTRIES = 10000;

    private const OFFICE_RELATIONSHIP_NAMESPACES = [
        'http://schemas.openxmlformats.org/officeDocument/2006/relationships',
        'http://purl.oclc.org/ooxml/officeDocument/relationships',
    ];

    public function __construct(private ReaderLimits $limits) {}

    /** @return array{sheet: string, header_row: int, rows: list<array{row_number: int, values: array<string, ?string>, types: array<string, string>}>} */
    public function read(string $path): array
    {
        $archive = new SafeXlsxArchive($path, $this->limits);
        try {
            $workbook = $this->part($archive->relationships('_rels/.rels'), 'officeDocument', required: true);
            if ($archive->contentType($workbook) !== 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml') {
                throw new RuntimeException('Unsupported workbook content type.');
            }
            $relations = $archive->relationships(SafeXlsxArchive::relationshipPath($workbook));
            [$sheet, $dates1904] = $this->customersSheet($archive, $workbook, $relations);
            $strings = $this->sharedStrings($archive, $this->part($relations, 'sharedStrings'));
            $styles = $this->dateStyles($archive, $this->part($relations, 'styles'));
            $decoder = new XlsxCellDecoder($this->limits, $strings, $styles, $dates1904);

            return $this->rows($archive, $sheet, $decoder);
        } finally {
            $archive->close();
        }
    }

    /**
     * @param  array<string, array{type: string, target: string}>  $relations
     * @return array{string, bool}
     */
    private function customersSheet(SafeXlsxArchive $archive, string $workbook, array $relations): array
    {
        $sheet = null;
        $names = $ids = [];
        $dates1904 = false;
        $archive->xml($workbook, function (XMLReader $xml) use ($relations, &$sheet, &$names, &$ids, &$dates1904): void {
            if ($xml->nodeType !== XMLReader::ELEMENT) {
                return;
            }
            if ($xml->depth === 0 && ($xml->localName !== 'workbook' || ! in_array($xml->namespaceURI, SafeXlsxArchive::MAIN_NAMESPACES, true))) {
                throw new RuntimeException('Invalid workbook.');
            }
            if (! in_array($xml->namespaceURI, SafeXlsxArchive::MAIN_NAMESPACES, true)) {
                return;
            }
            if ($xml->localName === 'workbookPr') {
                $calendar = $xml->getAttribute('date1904') ?? '0';
                if (! in_array($calendar, ['0', '1', 'false', 'true'], true)) {
                    throw new RuntimeException('Invalid workbook calendar.');
                }
                $dates1904 = in_array($calendar, ['1', 'true'], true);
            }
            if ($xml->localName !== 'sheet') {
                return;
            }
            $name = $xml->getAttribute('name') ?? '';
            $id = null;
            foreach (self::OFFICE_RELATIONSHIP_NAMESPACES as $namespace) {
                $id ??= $xml->getAttributeNs('id', $namespace);
            }
            if ($name === '' || $id === null || mb_strlen($name, 'UTF-8') > 31 || count($names) >= $this->limits->zipEntries) {
                throw new RuntimeException('Invalid sheet metadata.');
            }
            if (isset($names[strtolower($name)]) || isset($ids[$id])) {
                throw new RuntimeException('Duplicate sheet metadata.');
            }
            $this->limits->memory->assertAvailable(65536);
            $this->limits->checkText($id);
            $names[strtolower($name)] = $ids[$id] = true;
            if ($name === 'Customers') {
                $relation = $relations[$id] ?? throw new RuntimeException('Missing Customers relationship.');
                if (! $this->relationshipType($relation['type'], 'worksheet')) {
                    throw new RuntimeException('Customers is not a worksheet.');
                }
                $sheet = $relation['target'];
            }
        });

        return [$sheet ?? throw new RuntimeException('Missing Customers sheet.'), $dates1904];
    }

    /** @return list<string> */
    private function sharedStrings(SafeXlsxArchive $archive, ?string $part): array
    {
        if ($part === null) {
            return [];
        }
        $strings = [];
        $value = '';
        $inside = false;
        $textDepth = $phoneticDepth = null;
        $escaper = new XLSX;
        $archive->xml($part, function (XMLReader $xml) use (&$strings, &$value, &$inside, &$textDepth, &$phoneticDepth, $escaper): void {
            if ($xml->nodeType === XMLReader::ELEMENT && ! in_array($xml->namespaceURI, SafeXlsxArchive::MAIN_NAMESPACES, true)) {
                throw new RuntimeException('Unsupported shared string namespace.');
            }
            if ($xml->nodeType === XMLReader::ELEMENT) {
                if ($xml->depth === 0 && ($xml->localName !== 'sst' || ! in_array($xml->namespaceURI, SafeXlsxArchive::MAIN_NAMESPACES, true))) {
                    throw new RuntimeException('Invalid shared strings.');
                }
                if ($xml->localName === 'si') {
                    if ($inside || $xml->depth !== 1 || count($strings) >= self::MAX_SHARED_STRINGS) {
                        throw new RuntimeException('Shared string limit exceeded.');
                    }
                    $inside = ! $xml->isEmptyElement;
                    $value = '';
                    if ($xml->isEmptyElement) {
                        $this->limits->memory->assertAvailable(65536);
                        $strings[] = '';
                    }
                } elseif ($inside && $xml->localName === 'rPh' && ! $xml->isEmptyElement) {
                    $phoneticDepth = $xml->depth;
                } elseif ($inside && $xml->localName === 't' && $phoneticDepth === null && ! $xml->isEmptyElement) {
                    $textDepth = $xml->depth;
                }
            } elseif ($xml->nodeType === XMLReader::END_ELEMENT) {
                if ($xml->localName === 't' && $xml->depth === $textDepth) {
                    $textDepth = null;
                } elseif ($xml->localName === 'rPh' && $xml->depth === $phoneticDepth) {
                    $phoneticDepth = null;
                } elseif ($xml->localName === 'si') {
                    $value = $escaper->unescape($value);
                    $this->limits->checkText($value);
                    $this->limits->memory->assertAvailable(strlen($value) + 65536);
                    $strings[] = $value;
                    $inside = false;
                }
            } elseif ($textDepth !== null && $this->isText($xml)) {
                $value .= $xml->value;
                if (strlen($value) > $this->limits->cellChars * 4) {
                    throw new RuntimeException('Shared string cell limit exceeded.');
                }
            }
        });

        return $strings;
    }

    /** @return list<bool|string> */
    private function dateStyles(SafeXlsxArchive $archive, ?string $part): array
    {
        if ($part === null) {
            return [false];
        }
        $formats = [];
        $styleIds = [];
        $xfDepth = null;
        $archive->xml($part, function (XMLReader $xml) use (&$formats, &$styleIds, &$xfDepth): void {
            if (in_array($xml->nodeType, [XMLReader::ELEMENT, XMLReader::END_ELEMENT], true) && ! in_array($xml->namespaceURI, SafeXlsxArchive::MAIN_NAMESPACES, true)) {
                throw new RuntimeException('Unsupported style namespace.');
            }
            if ($xml->nodeType === XMLReader::END_ELEMENT && $xml->localName === 'cellXfs') {
                $xfDepth = null;
            }
            if ($xml->nodeType !== XMLReader::ELEMENT) {
                return;
            }
            if ($xml->depth === 0 && ($xml->localName !== 'styleSheet' || ! in_array($xml->namespaceURI, SafeXlsxArchive::MAIN_NAMESPACES, true))) {
                throw new RuntimeException('Invalid styles.');
            }
            if ($xml->localName === 'numFmt') {
                $id = $this->unsigned($xml->getAttribute('numFmtId'));
                $format = $xml->getAttribute('formatCode') ?? '';
                $this->limits->checkText($format);
                if (isset($formats[$id]) || count($formats) >= self::MAX_STYLE_ENTRIES) {
                    throw new RuntimeException('Invalid custom formats.');
                }
                $formats[$id] = $format;
            } elseif ($xml->localName === 'cellXfs' && ! $xml->isEmptyElement) {
                $xfDepth = $xml->depth;
            } elseif ($xml->localName === 'xf' && $xfDepth !== null && $xml->depth === $xfDepth + 1) {
                if (count($styleIds) >= self::MAX_STYLE_ENTRIES) {
                    throw new RuntimeException('Style limit exceeded.');
                }
                $styleIds[] = $this->unsigned($xml->getAttribute('numFmtId') ?? '0');
            }
        });
        $dates = [];
        foreach ($styleIds as $id) {
            if (isset($formats[$id])) {
                $dates[] = $formats[$id];
            } else {
                $dates[] = in_array($id, [...range(14, 22), ...range(27, 36), 45, 47, ...range(50, 58)], true);
            }
        }

        return $dates === [] ? [false] : $dates;
    }

    /** @return array{sheet: string, header_row: int, rows: list<array{row_number: int, values: array<string, ?string>, types: array<string, string>}>} */
    private function rows(SafeXlsxArchive $archive, string $part, XlsxCellDecoder $decoder): array
    {
        $rows = new CustomerRows($this->limits);
        $rowNumber = null;
        $previousRow = 0;
        $previousColumn = -1;
        $cells = [];
        $cell = null;
        $capture = null;
        $captureDepth = $phoneticDepth = $inlineDepth = null;

        $archive->xml($part, function (XMLReader $xml) use ($rows, $decoder, &$rowNumber, &$previousRow, &$previousColumn, &$cells, &$cell, &$capture, &$captureDepth, &$phoneticDepth, &$inlineDepth): void {
            if ($xml->nodeType === XMLReader::ELEMENT) {
                if ($capture !== null) {
                    throw new RuntimeException('Nested cell value content.');
                }
                if ($xml->depth === 0 && ($xml->localName !== 'worksheet' || ! in_array($xml->namespaceURI, SafeXlsxArchive::MAIN_NAMESPACES, true))) {
                    throw new RuntimeException('Invalid worksheet.');
                }
                if (! in_array($xml->namespaceURI, SafeXlsxArchive::MAIN_NAMESPACES, true)) {
                    if ($rowNumber !== null) {
                        throw new RuntimeException('Unsupported row content namespace.');
                    }

                    return;
                }
                if ($xml->localName === 'row') {
                    if ($rowNumber !== null || $xml->depth !== 2) {
                        throw new RuntimeException('Invalid row structure.');
                    }
                    $number = $this->unsigned($xml->getAttribute('r') ?? (string) ($previousRow + 1));
                    if ($number <= $previousRow || $number > $this->limits->scannedRows) {
                        throw new RuntimeException('Invalid row order or limit.');
                    }
                    $previousRow = $number;
                    $previousColumn = -1;
                    $cells = [];
                    if ($xml->isEmptyElement) {
                        $rows->accept($number, []);
                    } else {
                        $rowNumber = $number;
                    }
                } elseif ($xml->localName === 'c') {
                    if ($rowNumber === null || $cell !== null || $xml->depth !== 3) {
                        throw new RuntimeException('Cell outside a row.');
                    }
                    $reference = $xml->getAttribute('r');
                    $column = $reference === null ? $previousColumn + 1 : SafeXlsxArchive::column($reference);
                    if ($column <= $previousColumn || $column >= $this->limits->columns || ($reference !== null && (int) substr($reference, strspn($reference, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ')) !== $rowNumber)) {
                        throw new RuntimeException('Invalid cell order or reference.');
                    }
                    $previousColumn = $column;
                    $cell = [
                        'column' => $column,
                        'type' => $xml->getAttribute('t') ?? '',
                        'style' => $this->unsigned($xml->getAttribute('s') ?? '0'),
                        'value' => null, 'formula' => null, 'inline' => '',
                    ];
                    if (! in_array($cell['type'], ['', 'n', 's', 'str', 'inlineStr', 'd', 'e', 'b'], true)) {
                        throw new RuntimeException('Invalid cell type.');
                    }
                    if ($xml->isEmptyElement) {
                        $cells[$column] = $decoder->decode($cell['type'], $cell['style'], null, null, '');
                        $cell = null;
                    }
                } elseif ($cell !== null) {
                    if ($xml->localName === 'is') {
                        if ($cell['type'] !== 'inlineStr' || $xml->depth !== 4 || $inlineDepth !== null) {
                            throw new RuntimeException('Invalid inline string structure.');
                        }
                        if (! $xml->isEmptyElement) {
                            $inlineDepth = $xml->depth;
                        }
                    }
                    if ($xml->localName === 'rPh' && ! $xml->isEmptyElement) {
                        $phoneticDepth = $xml->depth;
                    }
                    $field = match ($xml->localName) {
                        'v' => 'value', 'f' => 'formula',
                        't' => $cell['type'] === 'inlineStr' && $inlineDepth !== null && $phoneticDepth === null ? 'inline' : null,
                        default => null,
                    };
                    if ($field !== null) {
                        if (($field !== 'inline' && $xml->depth !== 4) || ($field === 'inline' && ! in_array($xml->depth, [5, 6], true))) {
                            throw new RuntimeException('Invalid cell value structure.');
                        }
                        if ($field !== 'inline' && $cell[$field] !== null) {
                            throw new RuntimeException('Ambiguous cell content.');
                        }
                        $cell[$field] ??= '';
                        if (! $xml->isEmptyElement) {
                            $capture = $field;
                            $captureDepth = $xml->depth;
                        }
                    }
                }
            } elseif ($xml->nodeType === XMLReader::END_ELEMENT) {
                if (! in_array($xml->namespaceURI, SafeXlsxArchive::MAIN_NAMESPACES, true)) {
                    return;
                }
                if ($xml->depth === $captureDepth) {
                    $capture = $captureDepth = null;
                }
                if ($xml->depth === $phoneticDepth) {
                    $phoneticDepth = null;
                }
                if ($xml->depth === $inlineDepth) {
                    $inlineDepth = null;
                }
                if ($xml->localName === 'c' && $cell !== null) {
                    $cells[$cell['column']] = $decoder->decode($cell['type'], $cell['style'], $cell['value'], $cell['formula'], $cell['inline']);
                    $cell = null;
                } elseif ($xml->localName === 'row' && $rowNumber !== null) {
                    $rows->accept($rowNumber, $cells);
                    $rowNumber = null;
                }
            } elseif ($cell !== null && $this->isText($xml)) {
                if ($capture === null) {
                    if ($phoneticDepth === null && trim($xml->value) !== '') {
                        throw new RuntimeException('Text outside a cell value.');
                    }
                } else {
                    $cell[$capture] .= $xml->value;
                    if (strlen($cell[$capture]) > $this->limits->cellChars * 4) {
                        throw new RuntimeException('Cell limit exceeded.');
                    }
                }
            }
        });

        return $rows->result();
    }

    /** @param array<string, array{type: string, target: string}> $relations */
    private function part(array $relations, string $type, bool $required = false): ?string
    {
        $part = null;
        foreach ($relations as $relation) {
            if ($this->relationshipType($relation['type'], $type)) {
                if ($part !== null) {
                    throw new RuntimeException('Ambiguous workbook part.');
                }
                $part = $relation['target'];
            }
        }
        if ($required && $part === null) {
            throw new RuntimeException('Missing workbook part.');
        }

        return $part;
    }

    private function relationshipType(string $value, string $type): bool
    {
        foreach (self::OFFICE_RELATIONSHIP_NAMESPACES as $namespace) {
            if ($value === $namespace.'/'.$type) {
                return true;
            }
        }

        return false;
    }

    private function unsigned(?string $value): int
    {
        if ($value === null || ! preg_match('/^[0-9]{1,9}$/D', $value)) {
            throw new RuntimeException('Invalid unsigned value.');
        }

        return (int) $value;
    }

    private function isText(XMLReader $xml): bool
    {
        return in_array($xml->nodeType, [XMLReader::TEXT, XMLReader::CDATA, XMLReader::WHITESPACE, XMLReader::SIGNIFICANT_WHITESPACE], true);
    }
}
