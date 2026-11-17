<?php

declare(strict_types=1);

namespace Tests\Unit;

use InvalidArgumentException;
use models\corpus_browse;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CorpusBrowseTest extends TestCase
{
    private string $root;
    private string|false $previousRoot;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/meanma-browse-' . bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
        mkdir($this->root . '/nested', 0700);
        $this->previousRoot = getenv('MEANMA_CORPUS_XML_ROOT');
        putenv('MEANMA_CORPUS_XML_ROOT=' . $this->root);
    }

    protected function tearDown(): void
    {
        foreach (array_merge(glob($this->root . '/nested/*.xml'), glob($this->root . '/*.xml')) as $path) {
            unlink($path);
        }
        rmdir($this->root . '/nested');
        rmdir($this->root);
        putenv($this->previousRoot === false ? 'MEANMA_CORPUS_XML_ROOT' : 'MEANMA_CORPUS_XML_ROOT=' . $this->previousRoot);
    }

    public function testChildPathRendersExactWordTargetsAndEscapesXml(): void
    {
        file_put_contents($this->root . '/nested/268-1.xml', <<<'XML'
            <text xmlns="https://dasg.ac.uk/corpus/" ref="_268-1">
              <pb n="17"/><p><w wid="_268_d2" lemma="&quot; onclick=&quot;bad()">Gàidhlig</w><lb/>
                <w wid="_268_d20">&lt;script&gt;bad()&lt;/script&gt;</w><script>literal</script>
              </p>
            </text>
            XML);
        $browse = new corpus_browse('268-1', $this->database(['268-1' => 'nested/268-1.xml']));
        $html = $browse->getTransformedText();
        self::assertSame('nested/268-1.xml', $browse->getFilepath());
        self::assertStringContainsString('id="_268_d2"', $html);
        self::assertStringContainsString('id="_268_d20"', $html);
        self::assertStringContainsString('Gàidhlig', $html);
        self::assertStringContainsString('<p>', $html);
        self::assertStringContainsString('<br>', $html);
        self::assertStringContainsString('[17]', $html);
        self::assertStringContainsString('&lt;script&gt;bad()&lt;/script&gt;', $html);
        self::assertStringNotContainsString('<script>', $html);
        $document = new \DOMDocument();
        @$document->loadHTML($html);
        self::assertSame(0, (new \DOMXPath($document))->query('//*[@onclick]')->length);
    }

    public function testNumericFilepathAndParentChildNavigation(): void
    {
        file_put_contents($this->root . '/268.xml', '<text xmlns="https://dasg.ac.uk/corpus/" ref="_268"><p><w wid="_268_d1">Parent</w></p></text>');
        $database = $this->database(['268' => '268.xml', '268-2' => null, '268-1' => '']);
        $parent = new corpus_browse('268', $database);
        $child = new corpus_browse('268-2', $database);
        self::assertStringContainsString('id="_268_d1"', $parent->getTransformedText());
        self::assertSame(['268-1', '268-2'], array_keys($parent->getChildTextsInfo()));
        self::assertSame('268', $child->getParentText()->getId());
        self::assertNull($child->getTransformedText());
        self::assertNull((new corpus_browse('268-1', $database))->getTransformedText());
    }

    public function testMissingConfiguredFileIsReported(): void
    {
        $browse = new corpus_browse('268-2', $this->database(['268-2' => '268-2.xml']));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(404);
        $this->expectExceptionMessage('Corpus XML file not found.');
        $browse->getTransformedText();
    }

    public function testMetadataPathCannotPointToSibling(): void
    {
        file_put_contents($this->root . '/268-1.xml', '<text xmlns="https://dasg.ac.uk/corpus/" ref="_268-1"/>');
        $browse = new corpus_browse('268-2', $this->database(['268-2' => '268-1.xml']));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(409);
        $this->expectExceptionMessage('does not match this child text');
        $browse->getTransformedText();
    }

    public function testConfiguredTraversalIsRejected(): void
    {
        $browse = new corpus_browse('268-1', $this->database(['268-1' => '../268-1.xml']));
        $this->expectException(InvalidArgumentException::class);
        $browse->getTransformedText();
    }

    public function testStylesheetCannotFollowDocumentReferences(): void
    {
        file_put_contents($this->root . '/other.xml', '<text xmlns="https://dasg.ac.uk/corpus/" ref="_other"/>');
        file_put_contents($this->root . '/268-1.xml', '<text xmlns="https://dasg.ac.uk/corpus/" ref="_268-1"><include href="other.xml"/></text>');
        $browse = new corpus_browse('268-1', $this->database(['268-1' => '268-1.xml']));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(500);
        $this->expectExceptionMessage('could not be rendered');
        $browse->getTransformedText();
    }

    private function database(array $paths): object
    {
        $statement = $this->createStub(PDOStatement::class);
        $statement->method('fetchColumn')->willReturn(1);
        $pdo = $this->createStub(PDO::class);
        $pdo->method('getAttribute')->willReturn('mysql');
        $pdo->method('query')->willReturn($statement);
        return new class ($pdo, $paths + ['268' => null]) {
            public function __construct(private PDO $pdo, private array $paths) {}

            public function getDatabaseHandle(): PDO
            {
                return $this->pdo;
            }

            public function fetch(string $sql, array $params): array
            {
                $metadata = fn(string $id): array => [
                    'id' => $id, 'partOf' => $id === '268' ? null : '268', 'filepath' => $this->paths[$id],
                    'title' => 'Text ' . $id, 'short_title' => $id, 'date' => null, 'date_display' => null,
                    'date_publication' => null, 'level' => 0, 'notes' => null, 'type' => null,
                    'reference' => null, 'author' => null,
                ];
                if (str_contains($sql, 'FROM text WHERE partOf')) {
                    return array_map($metadata, array_filter(array_keys($this->paths), static fn($id) => $id !== 268));
                }
                if (str_contains($sql, 'FROM text') && str_contains($sql, 'WHERE id =')) {
                    return [$metadata($params[':id'])];
                }
                return [];
            }
        };
    }
}
