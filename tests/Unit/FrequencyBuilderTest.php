<?php

declare(strict_types=1);

use models\frequencybuilder;
use PHPUnit\Framework\TestCase;

final class FrequencyBuilderTest extends TestCase
{
    private const CORPUS = 'https://dasg.ac.uk/corpus/';
    private const RESOURCE = '/webdav/db/apps/meanma/1.xml';
    private const NESTED = '/webdav/db/apps/meanma/nested%20%23.xml';

    private string $directory;
    private string $output;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/meanma-frequency-test-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        $this->output = $this->directory . '/candidate.xml';
    }

    protected function tearDown(): void
    {
        foreach (new FilesystemIterator($this->directory) as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->directory);
    }

    public function testCountsEachWordUnderItsNearestTextAndFetchesEachResourceOnce(): void
    {
        $root = self::CORPUS;
        $resources = [
            '_1' => '1.xml',
            '_268' => 'nested #.xml',
            '_268-1' => 'nested #.xml',
            '_268-2' => 'nested #.xml',
            '_192-11a' => 'nested #.xml',
            '_5' => 'nested #.xml',
        ];
        $documents = [
            self::RESOURCE => <<<XML
                <text xmlns="$root" ref="_1">
                    <w lemma="Facal" pos="n"> ÀIRD </w>
                    <w lemma="facal" pos="v">Àird</w>
                    <w lemma="0" pos="0">0</w>
                    <w pos="n">   </w>
                </text>
                XML,
            self::NESTED => <<<XML
                <corpus xmlns="$root">
                    <text ref="_268">
                        <w lemma="facal" pos="n">ÀIRD</w>
                        <text ref="_268-1">
                            <w lemma="mac">Mac</w>
                            <text ref="_268-2"><w pos="v">MAC</w></text>
                            <w lemma="mac" pos="n">Mac</w>
                        </text>
                        <text ref="_5"/>
                        <w lemma="facal" pos="n">Àird</w>
                    </text>
                    <text ref="_192-11a"><w lemma="facal" pos="v">ÀIRD</w></text>
                </corpus>
                XML,
        ];
        $fetched = [];
        $inventoryCalls = 0;
        $builder = $this->builder($resources, $documents, static function ($path, $file) use (&$fetched, &$inventoryCalls, $resources) {
            $fetched[] = $path;
            if ($path === '/restxq/text' && ++$inventoryCalls === 2) {
                fwrite($file, self::textList(array_reverse(array_keys($resources))));
                return 200;
            }
            return null;
        });
        $result = $builder->build($this->output);
        self::assertSame(6, $result['texts']);
        self::assertSame(2, $result['resources']);
        self::assertSame(10, $result['words']);
        self::assertSame(8, $result['words-with-lemma']);
        self::assertSame(9, $result['words-with-form']);
        self::assertSame(4, $result['lemmas']);
        self::assertSame(3, $result['word-forms']);
        self::assertSame(1, array_count_values($fetched)[self::RESOURCE]);
        self::assertSame(1, array_count_values($fetched)[self::NESTED]);

        $xml = simplexml_load_file($result['candidate']);
        self::assertSame('1', (string)$xml->xpath('lemma[@value="Facal"]/@total')[0]);
        self::assertSame('4', (string)$xml->xpath('lemma[@value="facal"]/@total')[0]);
        self::assertSame('2', (string)$xml->xpath('lemma[@value="facal"]/pos[@value="n"]/@count')[0]);
        self::assertSame('5', (string)$xml->xpath('word-forms/word-form[@value="àird"]/@total')[0]);
        self::assertSame('3', (string)$xml->xpath('word-forms/word-form[@value="mac"]/@total')[0]);
        self::assertSame('1', (string)$xml->xpath('lemma[@value="mac"]/pos[@value=""]/@count')[0]);
        self::assertSame('1', (string)$xml->xpath('lemma[@value="0"]/pos[@value="0"]/@count')[0]);

        $manifest = json_decode(file_get_contents($result['manifest']), true, flags: JSON_THROW_ON_ERROR)['texts'];
        self::assertSame(['_1', '_192-11a', '_268', '_268-1', '_268-2', '_5'], array_keys($manifest));
        self::assertSame([4, 1, 2, 2, 1, 0], array_column($manifest, 'words'));
        self::assertSame('_268-1', $manifest['_268-2']['container-ref']);
        self::assertSame('_268', $manifest['_5']['container-ref']);
        self::assertSame(['words' => 2, 'words-with-lemma' => 1, 'words-with-form' => 1], $manifest['_1']['pos']['n']);
        self::assertSame('/db/apps/meanma/nested #.xml', $manifest['_268-2']['resource']);
        self::assertSame(hash('sha256', $documents[self::NESTED]), $manifest['_268-2']['resource-sha256']);
        self::assertSame(hash_file('sha256', $this->output), $result['candidate-sha256']);
        self::assertSame(hash_file('sha256', $result['manifest']), $result['manifest-sha256']);
        self::assertStringContainsString($result['candidate-sha256'], $result['manifest']);
        $again = $this->builder(array_reverse($resources, true), $documents)->build($this->output);
        self::assertSame($result['manifest-sha256'], $again['manifest-sha256']);
    }

    public function testEmptyTextProducesACompleteZeroEntryIndex(): void
    {
        $result = $this->builder(['_1' => '1.xml'], [self::RESOURCE => '<text xmlns="' . self::CORPUS . '" ref="_1"/>'])
            ->build($this->output);

        self::assertSame(1, $result['texts']);
        self::assertSame(0, $result['words']);
        self::assertSame(0, $result['lemmas']);
        self::assertSame(0, $result['word-forms']);
        self::assertCount(1, simplexml_load_file($this->output)->xpath('word-forms'));
    }

    /** @dataProvider invalidInputs */
    public function testInvalidInputPreservesTheExistingDestination(
        string $pathPrefix,
        int $status,
        string $response,
        string $message
    ): void {
        file_put_contents($this->output, 'previous index');
        $builder = $this->builder(['_1' => '1.xml'], [self::RESOURCE => self::validText()], static function ($path, $file) use ($pathPrefix, $status, $response) {
            if (str_starts_with($path, $pathPrefix)) {
                fwrite($file, $response);
                return $status;
            }
            return null;
        });

        try {
            $builder->build($this->output);
            self::fail('Invalid source was accepted.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString($message, $error->getMessage());
        }
        $this->assertPriorCandidateAndNoStagingFiles();
    }

    public function invalidInputs(): array
    {
        $root = self::CORPUS;
        return [
            'duplicate inventory' => ['/restxq/text', 200, self::textList(['_1', '_1']), 'Duplicate /text reference'],
            'malformed identifier' => ['/restxq/text', 200, self::textList(['_268-01']), 'Invalid corpus text reference'],
            'missing identifier' => ['/restxq/text', 200, '<texts count="1"><text/></texts>', 'Invalid corpus text reference'],
            'inventory count mismatch' => ['/restxq/text', 200, '<texts count="2"><text id="_1"/></texts>', 'incomplete texts'],
            'truncated inventory' => ['/restxq/text', 200, '<texts count="1"><text id="_1"/>', 'Malformed inventory XML'],
            'missing resource mapping' => ['/rest/db', 200, self::resourceList(['_2' => '1.xml']), 'resource inventory disagree'],
            'invalid resource path' => ['/rest/db', 200, self::resourceList(['_1' => '../1.xml']), 'Invalid or duplicate resource mapping'],
            'failed HTTP request' => [self::RESOURCE, 503, self::validText(), 'HTTP 503'],
            'missing resource' => [self::RESOURCE, 404, '', 'HTTP 404'],
            'malformed resource XML' => [self::RESOURCE, 200, "<text xmlns=\"$root\" ref=\"_1\"><w></text>", 'Malformed XML'],
            'truncated resource XML' => [self::RESOURCE, 200, "<text xmlns=\"$root\" ref=\"_1\"><w>A</w>", 'Malformed XML'],
            'missing expected reference' => [self::RESOURCE, 200, "<corpus xmlns=\"$root\"/>", 'Missing expected text references'],
            'wrong reference' => [self::RESOURCE, 200, "<text xmlns=\"$root\" ref=\"_2\"/>", 'Unexpected or duplicate text reference'],
            'unexpected nested reference' => [self::RESOURCE, 200, "<text xmlns=\"$root\" ref=\"_1\"><text ref=\"_1-1\"/></text>", 'Unexpected or duplicate text reference'],
            'duplicate nested reference' => [self::RESOURCE, 200, "<text xmlns=\"$root\" ref=\"_1\"><text ref=\"_1\"/></text>", 'Unexpected or duplicate text reference'],
            'word outside text' => [self::RESOURCE, 200, "<corpus xmlns=\"$root\"><w>A</w><text ref=\"_1\"/></corpus>", 'Word outside'],
        ];
    }

    public function testResourceRevisionChangeAbortsInstallation(): void
    {
        file_put_contents($this->output, 'previous index');
        $calls = 0;
        $builder = $this->builder(['_1' => '1.xml'], [self::RESOURCE => self::validText()], static function ($path, $file) use (&$calls) {
            if (str_starts_with($path, '/rest/db?') && ++$calls === 2) {
                fwrite($file, self::resourceList(['_1' => '1.xml'], '2026-11-18T00:00:00Z'));
                return 200;
            }
            return null;
        });
        try {
            $builder->build($this->output);
            self::fail('Changed resource revision was accepted.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('resource revisions changed', $error->getMessage());
        }
        $this->assertPriorCandidateAndNoStagingFiles();
    }

    public function testAtomicRenameFailureRemovesTheNewManifestAndStagingFiles(): void
    {
        $calls = 0;
        $output = $this->output;
        $builder = $this->builder(['_1' => '1.xml'], [self::RESOURCE => self::validText()], static function ($path) use (&$calls, $output) {
            if (str_starts_with($path, '/rest/db?') && ++$calls === 2) {
                mkdir($output);
            }
            return null;
        });
        try {
            $builder->build($this->output);
            self::fail('A directory was replaced with an index.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Cannot atomically replace candidate', $error->getMessage());
        }
        self::assertDirectoryExists($this->output);
        self::assertSame(['candidate.xml'], array_values(array_diff(scandir($this->directory), ['.', '..'])));
    }

    public function testRepositoryDestinationIsRejectedBeforeFetching(): void
    {
        $builder = new frequencybuilder(static function () {
            self::fail('Invalid destination triggered a network request.');
        });
        $this->expectExceptionMessage('outside the repository');
        $builder->build(dirname(__DIR__, 2) . '/frequencies.xml');
    }

    private function assertPriorCandidateAndNoStagingFiles(): void
    {
        self::assertSame('previous index', file_get_contents($this->output));
        self::assertSame(['candidate.xml'], array_values(array_diff(scandir($this->directory), ['.', '..'])));
    }

    private function builder(array $resources, array $documents, ?Closure $override = null): frequencybuilder
    {
        return new frequencybuilder(static function ($path, $file) use ($resources, $documents, $override): int {
            $status = $override !== null ? $override($path, $file) : null;
            if ($status !== null) {
                return $status;
            }
            if ($path === '/restxq/text') {
                fwrite($file, self::textList(array_keys($resources)));
            } elseif (str_starts_with($path, '/rest/db?_query=')) {
                fwrite($file, self::resourceList($resources));
            } else {
                self::assertArrayHasKey($path, $documents);
                fwrite($file, $documents[$path]);
            }
            return 200;
        });
    }

    private static function textList(array $refs): string
    {
        $texts = implode('', array_map(static fn(string $ref) => '<text id="' . $ref . '"/>', $refs));
        return '<texts count="' . count($refs) . '">' . $texts . '</texts>';
    }

    private static function resourceList(array $files, string $revision = '2026-11-17T00:00:00Z'): string
    {
        $texts = '';
        foreach ($files as $ref => $name) {
            $id = $name === '1.xml' ? 1 : 2;
            $texts .= '<text ref="' . $ref . '" collection="/db/apps/meanma" name="' . $name
                . '" document-id="' . $id . '" last-modified="' . $revision . '"/>';
        }
        return '<exist:result xmlns:exist="http://exist.sourceforge.net/NS/exist"><resources count="'
            . count($files) . '">' . $texts . '</resources></exist:result>';
    }

    private static function validText(): string
    {
        return '<text xmlns="' . self::CORPUS . '" ref="_1"><w lemma="facal" pos="n">Facal</w></text>';
    }
}
