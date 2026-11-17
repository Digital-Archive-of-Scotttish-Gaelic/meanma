<?php

declare(strict_types=1);

namespace models;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use SimpleXMLElement;
use XMLReader;
use XMLWriter;

final class frequencybuilder
{
    private const CORPUS_NS = 'https://dasg.ac.uk/corpus/';
    private const EXIST_NS = 'http://exist.sourceforge.net/NS/exist';
    private const COUNTS = ['words' => 0, 'words-with-lemma' => 0, 'words-with-form' => 0];
    private const RESOURCE_QUERY = <<<'XQUERY'
        xquery version "3.1";
        declare namespace c = "https://dasg.ac.uk/corpus/";
        declare namespace util = "http://exist-db.org/xquery/util";
        declare namespace xmldb = "http://exist-db.org/xquery/xmldb";
        let $texts := collection("/db/apps/meanma")//c:text
        return <resources count="{count($texts)}">{
            for $text in $texts
            let $collection := util:collection-name($text)
            let $name := util:document-name($text)
            return <text ref="{$text/@ref}" collection="{$collection}" name="{$name}"
                document-id="{util:document-id(root($text))}"
                last-modified="{xmldb:last-modified($collection, $name)}"/>
        }</resources>
        XQUERY;

    /**
     * @param Closure(string, resource):int $get Stream one HTTP GET into the supplied file and return its status.
     * @param (Closure(int, int):void)|null $progress
     */
    public function __construct(private Closure $get, private ?Closure $progress = null)
    {
    }

    public function build(string $output): array
    {
        $output = $this->privateOutputPath($output);
        $directory = dirname($output);
        $lock = $output . '.lock';
        if (!@mkdir($lock, 0700)) {
            throw new RuntimeException("Cannot lock candidate destination: $output");
        }

        $previousErrors = libxml_use_internal_errors(true);
        $indexTemp = $manifestTemp = $installedManifest = null;
        try {
            $inventory = $this->inventory();
            $resources = [];
            foreach ($inventory as $ref => $source) {
                $resources[$source['resource']][$ref] = true;
            }
            ksort($resources, SORT_STRING);

            $lemmas = $forms = $manifest = [];
            $completed = 0;
            foreach ($resources as $path => $expected) {
                $encodedPath = implode('/', array_map('rawurlencode', explode('/', $path)));
                $file = $this->fetch('/webdav' . $encodedPath);
                try {
                    $filePath = stream_get_meta_data($file)['uri'];
                    $checksum = self::checksum($filePath);
                    $this->scanResource($filePath, $path, $expected, $manifest, $lemmas, $forms);
                    foreach ($expected as $ref => $_) {
                        ksort($manifest[$ref]['pos'], SORT_STRING);
                        $manifest[$ref]['pos'] = (object)$manifest[$ref]['pos'];
                        $manifest[$ref] += $inventory[$ref] + ['resource-sha256' => $checksum];
                    }
                } finally {
                    fclose($file);
                }
                $completed++;
                if ($this->progress !== null && ($completed % 25 === 0 || $completed === count($resources))) {
                    ($this->progress)($completed, count($resources));
                }
            }

            ksort($manifest, SORT_STRING);
            if (array_keys($manifest) !== array_keys($inventory)) {
                throw new RuntimeException('Processed references do not match the source inventory.');
            }

            $totals = ['texts' => count($manifest)];
            foreach (self::COUNTS as $group => $_) {
                $totals[$group] = array_sum(array_column($manifest, $group));
            }
            $totals += ['lemmas' => count($lemmas), 'word-forms' => count($forms)];
            $generated = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DATE_ATOM);
            $indexTemp = self::temporary($directory);
            $this->writeIndex($indexTemp, ['generated' => $generated] + $totals, $lemmas, $forms);
            $this->validateIndex($indexTemp, ['generated' => $generated] + $totals, $manifest, $lemmas, $forms);

            $indexHash = self::checksum($indexTemp);
            $manifestPath = $output . '.' . $indexHash . '.manifest.json';
            $manifestTemp = self::temporary($directory);
            $json = json_encode(['texts' => $manifest], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
            if (@file_put_contents($manifestTemp, $json) !== strlen($json)) {
                throw new RuntimeException('Could not write the complete source manifest.');
            }
            self::sync($manifestTemp);
            $manifestHash = self::checksum($manifestTemp);
            if (!hash_equals(hash('sha256', $json), $manifestHash)) {
                throw new RuntimeException('Written source manifest failed verification.');
            }
            if ($this->inventory() !== $inventory) {
                throw new RuntimeException('Elemental inventory or resource revisions changed during the build.');
            }

            // The index digest identifies its manifest. Keep an existing candidate and its manifest valid
            // until the final rename. A failed replacement only discards the new, unreferenced manifest.
            if (is_file($manifestPath) && !is_link($manifestPath) && self::checksum($manifestPath) === $manifestHash) {
                // The same candidate already has its matching manifest.
            } elseif (!file_exists($manifestPath) && !is_link($manifestPath) && @rename($manifestTemp, $manifestPath)) {
                $installedManifest = $manifestPath;
            } else {
                throw new RuntimeException("Cannot install candidate manifest: $manifestPath");
            }
            if (!@rename($indexTemp, $output)) {
                throw new RuntimeException("Cannot atomically replace candidate: $output");
            }
            $installedManifest = null;
            return $totals + [
                'resources' => count($resources),
                'candidate' => $output,
                'candidate-sha256' => $indexHash,
                'manifest' => $manifestPath,
                'manifest-sha256' => $manifestHash,
            ];
        } finally {
            foreach ([$indexTemp, $manifestTemp, $installedManifest] as $temp) {
                if ($temp !== null && is_file($temp)) {
                    unlink($temp);
                }
            }
            rmdir($lock);
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrors);
        }
    }

    private function privateOutputPath(string $output): string
    {
        $directory = realpath(dirname($output));
        $repository = dirname(__DIR__);
        if ($directory === false || !is_dir($directory) || $directory === $repository
            || str_starts_with($directory, $repository . DIRECTORY_SEPARATOR)
            || (fileperms($directory) & 0077) !== 0 || !str_ends_with(basename($output), '.xml')) {
            throw new RuntimeException('Choose a candidate .xml path in a private directory outside the repository.');
        }
        $path = $directory . DIRECTORY_SEPARATOR . basename($output);
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new RuntimeException("Candidate destination is not a regular file: $path");
        }
        return $path;
    }

    /** @return resource */
    private function fetch(string $path)
    {
        $file = tmpfile();
        if ($file === false) {
            throw new RuntimeException('Unable to open a temporary download file.');
        }
        try {
            $status = ($this->get)($path, $file);
            if ($status !== 200) {
                throw new RuntimeException("HTTP $status");
            }
            if (!fflush($file) || !rewind($file)) {
                throw new RuntimeException('Could not flush the response.');
            }
            return $file;
        } catch (\Throwable $error) {
            fclose($file);
            $endpoint = explode('?', $path, 2)[0];
            throw new RuntimeException("GET $endpoint failed: " . $error->getMessage(), 0, $error);
        }
    }

    private function inventoryXml(string $path): SimpleXMLElement
    {
        $file = $this->fetch($path);
        try {
            $xml = stream_get_contents($file, 16 * 1024 * 1024 + 1);
        } finally {
            fclose($file);
        }
        if ($xml === false || strlen($xml) > 16 * 1024 * 1024 || stripos($xml, '<!DOCTYPE') !== false) {
            throw new RuntimeException('Invalid inventory response size or document type.');
        }
        libxml_clear_errors();
        $document = simplexml_load_string($xml, options: LIBXML_NONET);
        if ($document === false || libxml_get_errors() !== []) {
            throw new RuntimeException('Malformed inventory XML.');
        }
        return $document;
    }

    private function inventory(): array
    {
        $listed = [];
        $list = $this->inventoryXml('/restxq/text');
        foreach ($this->inventoryEntries($list, 'texts') as $text) {
            $ref = $this->reference((string)$text['id']);
            if (isset($listed[$ref])) {
                throw new RuntimeException("Duplicate /text reference: $ref");
            }
            $listed[$ref] = true;
        }

        $response = $this->inventoryXml('/rest/db?_query=' . rawurlencode(self::RESOURCE_QUERY));
        $response->registerXPathNamespace('exist', self::EXIST_NS);
        $result = $response->xpath('/exist:result/resources');
        if (count($result) !== 1) {
            throw new RuntimeException('Missing Elemental resource inventory.');
        }

        $inventory = [];
        $revisions = [];
        foreach ($this->inventoryEntries($result[0], 'resources') as $text) {
            $ref = $this->reference((string)$text['ref']);
            $collection = (string)$text['collection'];
            $name = (string)$text['name'];
            $parts = [...explode('/', substr($collection, 1)), $name];
            $modified = (string)$text['last-modified'];
            $documentId = (string)$text['document-id'];
            if (isset($inventory[$ref]) || ($collection !== '/db/apps/meanma' && !str_starts_with($collection, '/db/apps/meanma/'))
                || str_contains($name, '/') || array_intersect($parts, ['', '.', '..'])
                || preg_match('/[\x00-\x1f\x7f\\\\]/', "$collection/$name")
                || $modified === '' || !ctype_digit($documentId)) {
                throw new RuntimeException("Invalid or duplicate resource mapping for $ref.");
            }
            $path = "$collection/$name";
            $revision = ['resource-last-modified' => $modified, 'resource-document-id' => $documentId];
            if (isset($revisions[$path]) && $revisions[$path] !== $revision) {
                throw new RuntimeException("Conflicting revisions for $path.");
            }
            $revisions[$path] = $revision;
            $inventory[$ref] = ['resource' => $path] + $revision;
        }

        ksort($listed, SORT_STRING);
        ksort($inventory, SORT_STRING);
        if (array_keys($listed) !== array_keys($inventory)) {
            throw new RuntimeException('/text references and Elemental resource inventory disagree.');
        }
        return $inventory;
    }

    private function inventoryEntries(SimpleXMLElement $xml, string $root): array
    {
        $entries = $xml->xpath('./text');
        if ($xml->getName() !== $root || $entries === [] || (string)$xml['count'] !== (string)count($entries)
            || count($xml->xpath('./*')) !== count($entries)) {
            throw new RuntimeException("Invalid or incomplete $root inventory.");
        }
        return $entries;
    }

    private function reference(string $ref): string
    {
        try {
            if (str_starts_with($ref, '_')) {
                textidentifier::fromCorpusRef($ref);
                return $ref;
            }
        } catch (\InvalidArgumentException) {
            // Report the invalid reference in its corpus representation.
        }
        throw new RuntimeException("Invalid corpus text reference: $ref");
    }

    private function scanResource(string $file, string $path, array $expected, array &$manifest, array &$lemmas, array &$forms): void
    {
        $reader = self::openXml($file);
        $texts = $found = [];
        try {
            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::DOC_TYPE) {
                    throw new RuntimeException("Unexpected document type in $path.");
                }
                if ($reader->localName === 'text' && $reader->namespaceURI === self::CORPUS_NS) {
                    if ($reader->nodeType === XMLReader::END_ELEMENT) {
                        array_pop($texts);
                    } elseif ($reader->nodeType === XMLReader::ELEMENT) {
                        $ref = (string)$reader->getAttribute('ref');
                        if (!isset($expected[$ref]) || isset($found[$ref])) {
                            throw new RuntimeException("Unexpected or duplicate text reference '$ref' in $path.");
                        }
                        $found[$ref] = true;
                        $manifest[$ref] = self::COUNTS + ['pos' => [], 'container-ref' => $texts === [] ? null : end($texts)];
                        if (!$reader->isEmptyElement) {
                            $texts[] = $ref;
                        }
                    }
                }
                if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'w') {
                    continue;
                }

                $owner = end($texts);
                if ($owner === false) {
                    throw new RuntimeException("Word outside a referenced text in $path.");
                }
                $lemma = $reader->getAttribute('lemma');
                $pos = $reader->getAttribute('pos') ?? '';
                $form = trim($reader->readString());
                $stats = &$manifest[$owner];
                $stats['pos'][$pos] ??= self::COUNTS;
                $stats['words']++;
                $stats['pos'][$pos]['words']++;
                if ($lemma !== null && $lemma !== '') {
                    $stats['words-with-lemma']++;
                    $stats['pos'][$pos]['words-with-lemma']++;
                    $lemmas[$lemma][$pos] = ($lemmas[$lemma][$pos] ?? 0) + 1;
                }
                if ($form !== '') {
                    $form = mb_strtolower($form, 'UTF-8');
                    $stats['words-with-form']++;
                    $stats['pos'][$pos]['words-with-form']++;
                    $forms[$form][$pos] = ($forms[$form][$pos] ?? 0) + 1;
                }
                unset($stats);
            }
            self::assertXmlRead($path);
            if ($texts !== [] || array_diff_key($expected, $found) !== []) {
                throw new RuntimeException("Missing expected text references in $path.");
            }
        } finally {
            $reader->close();
        }
    }

    private static function openXml(string $path): XMLReader
    {
        libxml_clear_errors();
        $reader = new XMLReader();
        if (!@$reader->open($path, null, LIBXML_NONET)) {
            throw new RuntimeException("Cannot open XML: $path");
        }
        return $reader;
    }

    private static function assertXmlRead(string $name): void
    {
        $error = libxml_get_last_error();
        if ($error !== false) {
            throw new RuntimeException("Malformed XML in $name at line {$error->line}: " . trim($error->message));
        }
    }

    private function writeIndex(string $path, array $attributes, array &$lemmas, array &$forms): void
    {
        $writer = new XMLWriter();
        if (!$writer->openUri($path)) {
            throw new RuntimeException('Could not open the candidate XML writer.');
        }
        $writer->setIndent(true);
        $writer->setIndentString('  ');
        $writer->startDocument('1.0', 'UTF-8');
        $writer->startElement('frequencies');
        foreach ($attributes as $key => $value) {
            $writer->writeAttribute($key, (string)$value);
        }
        $this->writeEntries($writer, 'lemma', $lemmas);
        $writer->startElement('word-forms');
        $this->writeEntries($writer, 'word-form', $forms);
        $writer->endElement();
        $writer->endElement();
        if (!$writer->endDocument() || $writer->flush() < 0) {
            throw new RuntimeException('Could not finish the candidate XML.');
        }
        unset($writer);
        self::sync($path);
    }

    private function writeEntries(XMLWriter $writer, string $tag, array &$entries): void
    {
        $compare = static fn($a, $b): int => strnatcasecmp((string)$a, (string)$b);
        uksort($entries, $compare);
        foreach ($entries as $value => $posCounts) {
            $writer->startElement($tag);
            $writer->writeAttribute('value', (string)$value);
            $writer->writeAttribute('total', (string)array_sum($posCounts));
            uksort($posCounts, $compare);
            foreach ($posCounts as $pos => $count) {
                $writer->startElement('pos');
                $writer->writeAttribute('value', (string)$pos);
                $writer->writeAttribute('count', (string)$count);
                $writer->endElement();
            }
            $writer->endElement();
        }
    }

    private function validateIndex(string $path, array $attributes, array $manifest, array &$lemmas, array &$forms): void
    {
        $reader = self::openXml($path);
        $root = $formSection = false;
        $entry = null;
        $posTotals = ['lemma' => [], 'word-form' => []];
        try {
            while ($reader->read()) {
                $tag = $reader->name;
                if ($reader->nodeType === XMLReader::END_ELEMENT && ($tag === 'lemma' || $tag === 'word-form')) {
                    if ($entry !== []) {
                        throw new RuntimeException('Candidate entry is missing POS counts.');
                    }
                    $entry = null;
                }
                if ($reader->nodeType !== XMLReader::ELEMENT) {
                    continue;
                }
                if ($reader->depth === 0 && $tag === 'frequencies' && !$root) {
                    $root = true;
                    foreach ($attributes as $key => $value) {
                        if ($reader->getAttribute($key) !== (string)$value) {
                            throw new RuntimeException("Incorrect candidate XML attribute: $key");
                        }
                    }
                } elseif ($reader->depth === 1 && $tag === 'word-forms' && !$formSection && $lemmas === []) {
                    $formSection = true;
                } elseif (($reader->depth === 1 && $tag === 'lemma' && !$formSection)
                    || ($reader->depth === 2 && $tag === 'word-form' && $formSection)) {
                    $entries = &$lemmas;
                    if ($tag === 'word-form') {
                        $entries = &$forms;
                    }
                    $value = $reader->getAttribute('value');
                    if ($value === null || !isset($entries[$value]) || $reader->isEmptyElement
                        || (string)array_sum($entries[$value]) !== $reader->getAttribute('total')) {
                        throw new RuntimeException("Invalid or duplicate candidate $tag entry: $value");
                    }
                    $entry = $entries[$value];
                    $entryType = $tag;
                    unset($entries[$value], $entries);
                } elseif ($entry !== null && $tag === 'pos' && $reader->depth === ($entryType === 'lemma' ? 2 : 3)) {
                    $pos = $reader->getAttribute('value');
                    if ($pos === null || !isset($entry[$pos]) || (string)$entry[$pos] !== $reader->getAttribute('count')) {
                        throw new RuntimeException('Incorrect or duplicate candidate POS count.');
                    }
                    $posTotals[$entryType][$pos] = ($posTotals[$entryType][$pos] ?? 0) + $entry[$pos];
                    unset($entry[$pos]);
                } else {
                    throw new RuntimeException("Unexpected element in candidate XML: $tag");
                }
            }
            self::assertXmlRead('candidate index');
        } finally {
            $reader->close();
        }
        if (!$root || !$formSection || $entry !== null || $lemmas !== [] || $forms !== []) {
            throw new RuntimeException('Candidate XML is missing expected entries.');
        }

        $expectedPos = ['lemma' => [], 'word-form' => []];
        foreach ($manifest as $text) {
            foreach ($text['pos'] as $pos => $count) {
                foreach (['lemma' => 'words-with-lemma', 'word-form' => 'words-with-form'] as $tag => $group) {
                    if ($count[$group] !== 0) {
                        $expectedPos[$tag][$pos] = ($expectedPos[$tag][$pos] ?? 0) + $count[$group];
                    }
                }
            }
        }
        if ($posTotals != $expectedPos || array_sum($posTotals['lemma']) !== $attributes['words-with-lemma']
            || array_sum($posTotals['word-form']) !== $attributes['words-with-form']) {
            throw new RuntimeException('Candidate totals do not reconcile with the source manifest.');
        }
    }

    private static function checksum(string $path): string
    {
        $hash = @hash_file('sha256', $path);
        if ($hash === false) {
            throw new RuntimeException("Could not checksum $path.");
        }
        return $hash;
    }

    private static function temporary(string $directory): string
    {
        $file = @tempnam($directory, '.meanma-frequency-');
        if ($file === false || dirname($file) !== $directory) {
            if ($file !== false) {
                unlink($file);
            }
            throw new RuntimeException('Could not create a temporary file on the destination filesystem.');
        }
        return $file;
    }

    private static function sync(string $path): void
    {
        $file = @fopen($path, 'r+b');
        if ($file === false) {
            throw new RuntimeException("Could not open $path for synchronization.");
        }
        $flushed = fflush($file) && fsync($file);
        if (!fclose($file) || !$flushed) {
            throw new RuntimeException("Could not flush and close $path.");
        }
    }
}
