<?php

namespace App\Imports\Customers\Readers;

use Closure;
use RuntimeException;
use XMLReader;
use ZipArchive;

/** Reads in memory only: no ZIP extraction, temporary workbook copies, or external XML resources. */
final class SafeXlsxArchive
{
    public const MAIN_NAMESPACES = [
        'http://schemas.openxmlformats.org/spreadsheetml/2006/main',
        'http://purl.oclc.org/ooxml/spreadsheetml/main',
    ];

    private const RELATIONSHIPS_NAMESPACE = 'http://schemas.openxmlformats.org/package/2006/relationships';

    private const MAX_XML_NODES_PER_PART = 2000000;

    private const MAX_XML_NODES_PER_PACKAGE = 4000000;

    private ZipArchive $zip;

    /** @var array<string, array{size: int, crc: int}> */
    private array $entries = [];

    /** @var array<string, array<string, array{type: string, target: string}>> */
    private array $relations = [];

    /** @var array<string, string> */
    private array $contentTypes = [];

    private int $relationshipCount = 0;

    private int $packageXmlNodes = 0;

    /** @var array<string, true> */
    private array $inspectedXmlParts = [];

    public function __construct(string $path, private readonly ReaderLimits $limits)
    {
        $this->zip = new ZipArchive;
        if (@$this->zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException('Invalid archive.');
        }

        try {
            $this->inspectEntries();
            foreach (array_keys($this->entries) as $name) {
                if (! str_ends_with(strtolower($name), '.xml') && ! str_ends_with(strtolower($name), '.rels')) {
                    $this->contents($name);

                    continue;
                }
                $this->xml($name, function (XMLReader $xml) use ($name): void {
                    if ($xml->nodeType !== XMLReader::ELEMENT) {
                        return;
                    }

                    if ($xml->localName === 'externalReferences' && in_array($xml->namespaceURI, self::MAIN_NAMESPACES, true)) {
                        throw new RuntimeException('External workbook references are not allowed.');
                    }
                    if ($name === '[Content_Types].xml') {
                        $this->inspectContentType($xml);
                    }

                });
                if (str_ends_with(strtolower($name), '.rels')) {
                    $this->relations[$name] = $this->readRelationships($name);
                }
            }
            if (! isset($this->entries['[Content_Types].xml'], $this->relations['_rels/.rels'])) {
                throw new RuntimeException('Missing package metadata.');
            }
        } catch (\Throwable $exception) {
            $this->zip->close();
            throw $exception;
        }
    }

    public function close(): void
    {
        $this->zip->close();
    }

    /** @return array<string, array{type: string, target: string}> */
    public function relationships(string $path): array
    {
        if (! isset($this->relations[$path])) {
            throw new RuntimeException('Missing relationships.');
        }

        return $this->relations[$path];
    }

    public function contentType(string $path): ?string
    {
        return $this->contentTypes[$path] ?? null;
    }

    public static function relationshipPath(string $part): string
    {
        $directory = dirname($part);

        return ($directory === '.' ? '' : $directory.'/').'_rels/'.basename($part).'.rels';
    }

    public static function column(string $reference): int
    {
        if (! preg_match('/^([A-Z]{1,3})([1-9][0-9]{0,6})$/D', $reference, $match)) {
            throw new RuntimeException('Invalid cell reference.');
        }
        $column = 0;
        foreach (str_split($match[1]) as $letter) {
            $column = $column * 26 + ord($letter) - 64;
        }

        return $column - 1;
    }

    /** @param Closure(XMLReader): void $visit */
    public function xml(string $name, Closure $visit): void
    {
        $source = $this->contents($name);
        if (! mb_check_encoding($source, 'UTF-8') || str_contains($source, "\0") || preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i', $source)) {
            throw new RuntimeException('Unsafe XML.');
        }
        if (preg_match('/^\x{FEFF}?\s*<\?xml[^?]*\bencoding\s*=\s*[\'"]([^\'"]+)[\'"]/iu', $source, $encoding) && strcasecmp($encoding[1], 'UTF-8') !== 0) {
            throw new RuntimeException('Unsupported XML encoding.');
        }

        $this->limits->memory->assertAvailable(strlen($source) + 2 * 1024 * 1024);
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $xml = new XMLReader;
        try {
            if (! $xml->XML($source, null, LIBXML_NONET | LIBXML_COMPACT)) {
                throw new RuntimeException('Invalid XML.');
            }
            $xml->setParserProperty(XMLReader::LOADDTD, false);
            $xml->setParserProperty(XMLReader::SUBST_ENTITIES, false);
            $xml->setParserProperty(XMLReader::VALIDATE, false);
            $nodes = 0;
            $countPackage = ! isset($this->inspectedXmlParts[$name]);
            while ($xml->read()) {
                // Customer dimensions belong to the selected-sheet reader, not unrelated history sheets.
                // Independent SAX budgets bound every XML part and the package's first inspection.
                if (++$nodes > self::MAX_XML_NODES_PER_PART) {
                    throw new RuntimeException('XML part node limit exceeded.');
                }
                if ($countPackage && ++$this->packageXmlNodes > self::MAX_XML_NODES_PER_PACKAGE) {
                    throw new RuntimeException('XML package node limit exceeded.');
                }
                if (($nodes % 64) === 1) {
                    $this->limits->memory->assertAvailable(1024 * 1024);
                }
                if ($xml->depth > 32 || $xml->attributeCount > 64 || in_array($xml->nodeType, [XMLReader::DOC_TYPE, XMLReader::ENTITY, XMLReader::ENTITY_REF], true)) {
                    throw new RuntimeException('Unsafe XML structure.');
                }
                $visit($xml);
            }
            if (libxml_get_errors() !== []) {
                throw new RuntimeException('Malformed XML.');
            }
            $this->inspectedXmlParts[$name] = true;
        } finally {
            $xml->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function inspectEntries(): void
    {
        if ($this->zip->numFiles < 1 || $this->zip->numFiles > $this->limits->zipEntries) {
            throw new RuntimeException('Archive entry limit exceeded.');
        }
        $total = 0;
        $names = [];
        for ($index = 0; $index < $this->zip->numFiles; $index++) {
            $this->limits->memory->assertAvailable(65536);
            $entry = $this->zip->statIndex($index);
            if ($entry === false) {
                throw new RuntimeException('Invalid archive entry.');
            }
            $name = $entry['name'];
            $key = strtolower($name);
            if ($name === '' || str_starts_with($name, '/') || preg_match('~[\\\\\x00-\x1F:]|(?:^|/)\.{1,2}(?:/|$)~', $name) || isset($names[$key])) {
                throw new RuntimeException('Unsafe archive path.');
            }
            $names[$key] = true;
            if (preg_match('~(?:^|/)(?:vba[^/]*|activeX|externalLinks|embeddings)(?:/|\.|$)~i', $name) || str_ends_with($key, '.bin')) {
                throw new RuntimeException('Active workbook content is not allowed.');
            }
            $size = $entry['size'];
            $compressed = $entry['comp_size'];
            $total += $size;
            if ($size < 0 || $total > $this->limits->uncompressedBytes || ($size > 0 && ($compressed === 0 || $size > $compressed * 200)) || $entry['encryption_method'] !== ZipArchive::EM_NONE || ! in_array($entry['comp_method'], [ZipArchive::CM_STORE, ZipArchive::CM_DEFLATE], true)) {
                throw new RuntimeException('Unsafe archive expansion or encryption.');
            }
            if (str_ends_with($name, '/')) {
                if ($size !== 0) {
                    throw new RuntimeException('Invalid archive directory.');
                }

                continue;
            }
            $this->entries[$name] = ['size' => $size, 'crc' => $entry['crc']];
        }
    }

    private function contents(string $name): string
    {
        $entry = $this->entries[$name] ?? throw new RuntimeException('Missing archive part.');
        $this->limits->memory->assertAvailable($entry['size'] * 2 + 8192);
        $stream = @$this->zip->getStream($name);
        if ($stream === false) {
            throw new RuntimeException('Unreadable archive part.');
        }
        $source = '';
        $hash = hash_init('crc32b');
        try {
            while (! feof($stream)) {
                $chunk = @fread($stream, 8192);
                if ($chunk === false || ($chunk === '' && ! feof($stream))) {
                    throw new RuntimeException('Invalid compressed stream.');
                }
                $source .= $chunk;
                hash_update($hash, $chunk);
                if (strlen($source) > $entry['size'] || strlen($source) > $this->limits->uncompressedBytes) {
                    throw new RuntimeException('Archive expansion limit exceeded.');
                }
            }
        } finally {
            fclose($stream);
        }
        if (strlen($source) !== $entry['size'] || hash_final($hash) !== sprintf('%08x', $entry['crc'])) {
            throw new RuntimeException('Corrupt archive part.');
        }

        return $source;
    }

    private function inspectContentType(XMLReader $xml): void
    {
        if ($xml->depth === 0 && ($xml->localName !== 'Types' || $xml->namespaceURI !== 'http://schemas.openxmlformats.org/package/2006/content-types')) {
            throw new RuntimeException('Invalid content types.');
        }
        $type = $xml->getAttribute('ContentType');
        if ($type !== null && preg_match('/macro|vba|activex|oleobject|externallink/i', $type)) {
            throw new RuntimeException('Active workbook content is not allowed.');
        }
        if ($xml->localName === 'Override') {
            $part = $xml->getAttribute('PartName') ?? '';
            $name = $this->resolve('', $part);
            if ($type === null || isset($this->contentTypes[$name])) {
                throw new RuntimeException('Invalid content type override.');
            }
            $this->contentTypes[$name] = $type;
        }
    }

    /** @return array<string, array{type: string, target: string}> */
    private function readRelationships(string $name): array
    {
        $base = $name === '_rels/.rels' ? '' : dirname(dirname($name));
        $relations = [];
        $this->xml($name, function (XMLReader $xml) use ($base, &$relations): void {
            if ($xml->nodeType !== XMLReader::ELEMENT) {
                return;
            }
            if ($xml->depth === 0 && ($xml->localName !== 'Relationships' || $xml->namespaceURI !== self::RELATIONSHIPS_NAMESPACE)) {
                throw new RuntimeException('Invalid relationships.');
            }
            if ($xml->localName !== 'Relationship' || $xml->namespaceURI !== self::RELATIONSHIPS_NAMESPACE) {
                return;
            }
            // Repeated references can amplify a small ZIP into hundreds of thousands of PHP arrays.
            if (++$this->relationshipCount > $this->limits->zipEntries * 4) {
                throw new RuntimeException('Relationship count limit exceeded.');
            }
            $this->limits->memory->assertAvailable(65536);
            $id = $xml->getAttribute('Id') ?? '';
            $type = $xml->getAttribute('Type') ?? '';
            $targetValue = $xml->getAttribute('Target') ?? '';
            foreach ([$id, $type, $targetValue] as $value) {
                $this->limits->checkText($value);
            }
            $mode = $xml->getAttribute('TargetMode');
            if ($id === '' || $type === '' || isset($relations[$id]) || ($mode !== null && $mode !== 'Internal') || preg_match('/externallink|vba|activex|oleobject|attachedtemplate/i', $type)) {
                throw new RuntimeException('Unsafe relationship.');
            }
            $target = $this->resolve($base, $targetValue);
            $relations[$id] = ['type' => $type, 'target' => $target];
        });

        return $relations;
    }

    private function resolve(string $base, string $target): string
    {
        if ($target === '' || preg_match('~[\\\\\x00-\x20:%?#]|^//~', $target)) {
            throw new RuntimeException('Unsafe relationship target.');
        }
        $path = str_starts_with($target, '/') ? substr($target, 1) : ($base === '' || $base === '.' ? '' : $base.'/').$target;
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '..') {
                if ($parts === []) {
                    throw new RuntimeException('Relationship escapes the archive.');
                }
                array_pop($parts);
            } elseif ($part !== '.' && $part !== '') {
                $parts[] = $part;
            }
        }
        $resolved = implode('/', $parts);
        if (! isset($this->entries[$resolved])) {
            throw new RuntimeException('Missing relationship target.');
        }

        return $resolved;
    }
}
