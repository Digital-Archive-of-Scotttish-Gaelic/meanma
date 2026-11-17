<?php

declare(strict_types=1);

namespace Tests\Integration;

use InvalidArgumentException;
use models\citation;
use models\collection;
use models\corpus_browse;
use models\corpus_slip;
use models\corpussearchscope;
use models\database;
use models\textidentifier;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\CorpusMetadataFixture;
use Tests\Support\TestDatabase;

final class ChildMetadataTest extends TestCase
{
    private TestDatabase $fixture;
    private database $db;

    protected function setUp(): void
    {
        $this->fixture = new TestDatabase();
        CorpusMetadataFixture::install($this->fixture->connection());
        $this->db = new database();
    }

    protected function tearDown(): void
    {
        unset($this->db);
        $this->fixture->drop();
    }

    public function testCompetingSaveCannotWritePastTheStoredLock(): void
    {
        $_SESSION = ['groupId' => 1, 'user' => 'active@example.test'];
        $slip = collection::getSlipBySlipId(3, $this->db);
        $this->db->getDatabaseHandle()->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $other = $this->fixture->connection();
        $other->beginTransaction();
        try {
            $other->exec('UPDATE slips SET locked = 1 WHERE auto_id = 3');
            $this->expectStatus(500, fn() => $slip->saveSlip(['locked' => 0, 'notes' => 'concurrent write']));
            self::assertFalse($this->db->getDatabaseHandle()->inTransaction());
            $other->commit();
        } finally {
            if ($other->inTransaction()) {
                $other->rollBack();
            }
        }
        $this->expectStatus(403, fn() => $slip->saveSlip(['locked' => 0, 'notes' => 'retry']));
        $row = $other->query('SELECT locked, notes FROM slips WHERE auto_id = 3')->fetch();
        self::assertSame(1, (int)$row['locked']);
        self::assertNull($row['notes']);
    }

    public function testLegacyNestedOccurrenceRequiresItsOwnMetadata(): void
    {
        $_SESSION = ['groupId' => 1, 'user' => 'active@example.test'];
        $connection = $this->fixture->connection();
        CorpusMetadataFixture::migrate($connection);
        $this->db = new database();
        $connection->exec("INSERT INTO text (id,title,filepath) VALUES ('192','Legacy parent','192.xml')");
        $root = sys_get_temp_dir() . '/meanma-legacy-' . bin2hex(random_bytes(6));
        mkdir($root, 0700);
        $previous = getenv('MEANMA_CORPUS_XML_ROOT');
        putenv('MEANMA_CORPUS_XML_ROOT=' . $root);
        $xml = str_replace(['ref="_268-2"', '</text>'], ['ref="_192"><text ref="_192-11a"', '</text></text>'], CorpusMetadataFixture::CHILD_XML);
        file_put_contents($root . '/192.xml', $xml);
        try {
            $before = $this->slipCounts();
            foreach (['192.xml', '192-11a.xml'] as $file) {
                try {
                    new corpus_slip($file, '_268_d2', null, 'ns', $this->db, 'childword', 'fixture');
                    self::fail('The legacy occurrence used parent metadata.');
                } catch (RuntimeException $error) {
                    self::assertSame(404, $error->getCode());
                    self::assertStringContainsString('metadata for this exact source', $error->getMessage());
                }
            }
            self::assertSame($before, $this->slipCounts());
            self::assertSame($xml, file_get_contents($root . '/192.xml'));
            $connection->exec("INSERT INTO text (id,partOf,title,filepath) VALUES ('192-11a','192','Legacy child','192.xml')");
            $slip = new corpus_slip('192.xml', '_268_d2', null, 'ns', $this->db, 'childword', 'childword');
            self::assertSame('192-11a', $slip->getTextId());
        } finally {
            unlink($root . '/192.xml');
            rmdir($root);
            putenv($previous === false ? 'MEANMA_CORPUS_XML_ROOT' : 'MEANMA_CORPUS_XML_ROOT=' . $previous);
        }
    }

    public function testBothSchemasPreserveExactIdsAndLegacyRelationships(): void
    {
        $parent = new corpus_browse('268', $this->db);
        self::assertFalse($parent->canCreateChild());
        $this->expectStatus(409, fn() => $parent->save(['subTextId' => '2', 'subTextTitle' => 'Child']));
        $this->expectStatus(409, fn() => new corpus_browse('268-2', $this->db));
        self::assertSame('Fixture parent', $parent->getTitle());

        CorpusMetadataFixture::migrate($this->fixture->connection());
        // A migrated schema is picked up on a new request/connection.
        $this->db = new database();
        self::assertTrue(textidentifier::supportsChildMetadata($this->db->getDatabaseHandle()));
        $parent = new corpus_browse('268', $this->db);
        self::assertTrue($parent->canCreateChild());
        $this->expectStatus(404, fn() => new corpus_browse('268-2', $this->db));
        self::assertSame('268-2', $parent->save([
            'subTextId' => '2', 'subTextTitle' => 'Own title', 'subTextShortTitle' => 'Own short title',
            'subTextAuthor' => 'Own author', 'subTextDate' => '', 'subTextDisplayDate' => 'Own display date',
            'subTextPublicationDate' => '1901', 'subTextNotes' => 'Own notes', 'subTextFilepath' => '268-2.xml',
            'subTextLevel' => '2', 'subTextReferenceTemplate' => 'Own template %p', 'subTextWriterId' => '2',
        ]));
        $parent->save(['subTextId' => '268-3', 'subTextTitle' => 'Sibling', 'subTextDate' => '1750.0']);
        $child = new corpus_browse('268-2', $this->db);
        self::assertSame('268', $child->getParentText()->getId());
        self::assertSame(['268-2', '268-3'], array_keys($parent->getChildTextsInfo()));
        self::assertSame(['Own title', 'Own short title', 'Own author', null, 'Own display date', '1901', 'Own notes', '268-2.xml', '2', 'Own template %p'], [
            $child->getTitle(), $child->getShortTitle(), $child->getAuthor(), $child->getDate(), $child->getDisplayDate(),
            $child->getPublicationDate(), $child->getNotes(), $child->getFilepath(), (string)$child->getLevel(), $child->getReferenceTemplate(),
        ]);
        self::assertSame(['2'], array_map('strval', $child->getWriterIds()));
        self::assertSame(['1'], array_map('strval', $parent->getWriterIds()));
        $legacy = new corpus_browse('80401', $this->db);
        self::assertSame('804', $legacy->getParentText()->getId());
        self::assertSame(['1'], array_map('strval', $legacy->getWriterIds()));
        self::assertSame('80401', $this->db->fetchAssoc('SELECT text_id FROM slips WHERE auto_id = 1')[0]['text_id']);

        $this->db->exec("UPDATE text SET publisher = 'Preserve this' WHERE id = '268-2'");
        $child->save(['textTitle' => 'Edited child', 'textDate' => '', 'writerId' => '2']);
        $fresh = new corpus_browse('268-2', $this->db);
        self::assertSame('Edited child', $fresh->getTitle());
        self::assertSame('Own author', $fresh->getAuthor());
        self::assertNull($fresh->getDate());
        self::assertSame(['2'], array_map('strval', $fresh->getWriterIds()));
        self::assertSame('Preserve this', $this->db->fetchAssoc("SELECT publisher FROM text WHERE id = '268-2'")[0]['publisher']);
        self::assertSame('Fixture parent', (new corpus_browse('268', $this->db))->getTitle());
        self::assertSame('Sibling', (new corpus_browse('268-3', $this->db))->getTitle());
        $scope = new corpussearchscope($this->db->getDatabaseHandle(), stringMetadataIds: true);
        self::assertSame(['_268', '_268-2', '_268-3'], $scope->resolve('268', null));
        self::assertSame(['_268-2'], $scope->resolve('268-2', null));
        self::assertSame([], $scope->resolve('268-2', '1700-1850'));
    }

    public function testRejectsInvalidRelationshipsAndRollsBackWriterFailures(): void
    {
        CorpusMetadataFixture::migrate($this->fixture->connection());
        $parent = new corpus_browse('268', $this->db);
        $childData = ['subTextId' => '2', 'subTextTitle' => 'Child', 'subTextWriterId' => '2'];
        $parent->save($childData);
        $child = new corpus_browse('268-2', $this->db);
        $this->expectStatus(409, fn() => $parent->save($childData));
        $this->expectStatus(404, fn() => new corpus_browse('999', $this->db));
        foreach ([
            fn() => $parent->save(['subTextId' => '999-2'] + $childData),
            fn() => $parent->save(['partOf' => '999'] + $childData),
            fn() => $parent->save(['subTextId' => "2' OR 1=1"] + $childData),
            fn() => $parent->save(['subTextId' => '02'] + $childData),
            fn() => $parent->save(['subTextId' => '268-2-1'] + $childData),
            fn() => (new corpus_browse('0', $this->db))->save(['subTextId' => '268-3'] + $childData),
            fn() => $child->save($childData),
            fn() => $child->save(['textId' => '268-3', 'textTitle' => 'Rename']),
            fn() => $child->save(['partOf' => '804', 'textTitle' => 'Wrong parent']),
            fn() => $child->save(['partOf' => '268-2', 'textTitle' => 'Cycle']),
            fn() => $child->save(['filepath' => '../268.xml']),
            fn() => (new corpus_browse('80401', $this->db))->save($childData),
            fn() => $parent->save(['subTextId' => '3', 'subTextWriterId' => '999'] + $childData),
        ] as $operation) {
            $this->expectStatus(400, $operation);
        }
        $this->expectStatus(404, fn() => new corpus_browse('268-3', $this->db));
        $this->fixture->connection()->exec(
            "ALTER TABLE text_writer ADD CONSTRAINT reject_writer
             CHECK (text_id <> '268-3' AND (text_id <> '268-2' OR writer_id <> 1))"
        );
        $this->expectStatus(500, fn() => $parent->save(['subTextId' => '3'] + $childData));
        $this->expectStatus(500, fn() => $child->save(['textTitle' => 'Rollback edit', 'writerId' => '1']));
        $this->expectStatus(404, fn() => new corpus_browse('268-3', $this->db));
        $fresh = new corpus_browse('268-2', $this->db);
        self::assertSame('Child', $fresh->getTitle());
        self::assertSame(['2'], array_map('strval', $fresh->getWriterIds()));
    }

    public function testChildSlipCitationAndRelatedWritesAreExactAndAtomic(): void
    {
        $previousSession = $_SESSION ?? [];
        $_SESSION = ['groupId' => 1, 'user' => 'active@example.test'];
        $root = sys_get_temp_dir() . '/meanma-test-corpus-' . bin2hex(random_bytes(6));
        mkdir($root, 0700);
        $previousRoot = getenv('MEANMA_CORPUS_XML_ROOT');
        putenv('MEANMA_CORPUS_XML_ROOT=' . $root);
        try {
            file_put_contents($root . '/268-2.xml', CorpusMetadataFixture::CHILD_XML);
            $newSlip = fn($file, $wid = '_268_d2', $headword = 'test child') =>
                new corpus_slip($file, $wid, null, 'ns', $this->db, 'childword', $headword);
            $this->expectStatus(409, fn() => $newSlip('268-2.xml'));
            CorpusMetadataFixture::migrate($this->fixture->connection());
            $this->db = new database();
            $this->expectStatus(404, fn() => $newSlip('268-2.xml'));
            (new corpus_browse('268', $this->db))->save([
                'subTextId' => '2', 'subTextTitle' => 'Child', 'subTextShortTitle' => 'Child short',
                'subTextReferenceTemplate' => '<em>Child reference</em> %p', 'subTextPublicationDate' => '1901',
            ]);
            $this->expectStatus(400, fn() => $newSlip('../268-2.xml'));
            $this->expectStatus(400, fn() => $newSlip('268-2.xml', "x' or @wid='"));
            $before = $this->slipCounts();
            $this->expectStatus(404, fn() => $newSlip('268-2.xml', '_268_missing'));
            self::assertSame($before, $this->slipCounts());

            $this->fixture->connection()->exec(
                'ALTER TABLE slips ADD CONSTRAINT reject_slip_page CHECK (pagenum IS NULL)'
            );
            $this->expectStatus(500, fn() => $newSlip('268-2.xml'));
            self::assertSame($before, $this->slipCounts());
            $this->fixture->connection()->exec('ALTER TABLE slips DROP CHECK reject_slip_page');

            $slip = $newSlip('268-2.xml');
            self::assertSame('268-2', $slip->getTextId());
            self::assertSame('17', $slip->getPage());
            self::assertSame('1901 <em>Child reference</em> p.17', $slip->getReferenceFromTemplate());
            self::assertSame($slip->getId(), $newSlip('268-2.xml')->getId());
            $metadata = collection::getSlipInfoBySlipId($slip->getId(), $this->db)[0];
            self::assertSame('268-2', $metadata['tid']);
            self::assertNull($metadata['date_internal']);
            $draftId = collection::getCitationIdsForSlip($slip->getId(), $this->db)['draft'];
            $draft = new citation($this->db, $draftId);
            $context = $draft->getContext()['html'];
            self::assertStringContainsString('before', $context);
            self::assertStringContainsString('childword', $context);
            self::assertStringContainsString('after', $context);
            self::assertSame('268-2', $draft->getSlip()->getTextId());
            self::assertSame('268-2', collection::getSlipBySlipId($slip->getId(), $this->db)->getTextId());
            $this->expectStatus(400, fn() => $slip->saveSlip(['text_id' => '268']));
            $this->expectStatus(404, fn() => collection::addTextIdToSlip(3, '268-3', $this->db));
            $this->expectStatus(404, fn() => collection::addTextIdToSlip(2, '268-2', $this->db));
            collection::addTextIdToSlip(3, '268-2', $this->db);
            self::assertSame('268-2', collection::getSlipBySlipId(3, $this->db)->getTextId());
            self::assertSame('80401', collection::getSlipBySlipId(1, $this->db)->getTextId());
        } finally {
            unlink($root . '/268-2.xml');
            rmdir($root);
            $_SESSION = $previousSession;
            putenv($previousRoot === false ? 'MEANMA_CORPUS_XML_ROOT' : 'MEANMA_CORPUS_XML_ROOT=' . $previousRoot);
        }
    }

    public function testIndependentChildBrowsePathsOnMigratedSchema(): void
    {
        $pdo = $this->fixture->connection();
        CorpusMetadataFixture::migrate($pdo);
        $this->db = new database();
        $parent = new corpus_browse('268', $this->db);
        $parent->save(['subTextId' => '1', 'subTextTitle' => 'First child', 'subTextDisplayDate' => '1800-1849']);
        $parent->save(['subTextId' => '2', 'subTextTitle' => 'Second child', 'subTextDisplayDate' => '<em>a</em>1844']);
        $root = sys_get_temp_dir() . '/meanma-browse-integration-' . bin2hex(random_bytes(6));
        mkdir($root, 0700);
        $previousRoot = getenv('MEANMA_CORPUS_XML_ROOT');
        putenv('MEANMA_CORPUS_XML_ROOT=' . $root);
        try {
            $firstXml = str_replace(['_268-2', 'childword'], ['_268-1', 'ceud'], CorpusMetadataFixture::CHILD_XML);
            file_put_contents("$root/268-1.xml", $firstXml);
            $first = new corpus_browse('268-1', $this->db);
            self::assertNull($first->getFilepath());
            self::assertNull($first->getTransformedText());
            self::assertSame('First child', $first->getTitle());
            self::assertSame('1800-1849', $first->getDisplayDate());
            self::assertSame(['268-1', '268-2'], array_keys($parent->getChildTextsInfo()));

            $update = $pdo->prepare("UPDATE text SET filepath = ? WHERE id = ? AND partOf = '268' AND (filepath IS NULL OR filepath = '')");
            $update->execute(['268-1.xml', '268-1']);
            self::assertSame(1, $update->rowCount());
            $update->execute(['268-2.xml', '268-2']);
            self::assertSame(1, $update->rowCount());

            $second = new corpus_browse('268-2', $this->db);
            self::assertSame('Second child', $second->getTitle());
            self::assertSame('<em>a</em>1844', $second->getDisplayDate());
            self::assertSame('268', $second->getParentText()->getId());
            $this->expectStatus(404, fn() => $second->getTransformedText());
            file_put_contents("$root/268-2.xml", CorpusMetadataFixture::CHILD_XML);

            $first = new corpus_browse('268-1', $this->db);
            self::assertStringContainsString('ceud', $first->getTransformedText());
            self::assertStringContainsString('id="_268_d2"', $first->getTransformedText());
            self::assertStringNotContainsString('childword', $first->getTransformedText());
            self::assertStringContainsString('childword', $second->getTransformedText());
            self::assertStringNotContainsString('ceud', $second->getTransformedText());
            self::assertSame('268-1', corpus_browse::getTextIdFromFilepath('268-1.xml', $this->db));
            self::assertSame('268-2', corpus_browse::getTextIdFromFilepath('268-2.xml', $this->db));
            self::assertSame('268.xml', (new corpus_browse('268', $this->db))->getFilepath());
        } finally {
            foreach (glob("$root/*.xml") as $path) {
                unlink($path);
            }
            rmdir($root);
            putenv($previousRoot === false ? 'MEANMA_CORPUS_XML_ROOT' : 'MEANMA_CORPUS_XML_ROOT=' . $previousRoot);
        }
    }

    private function expectStatus(int $status, callable $operation): void
    {
        try {
            $operation();
            self::fail("Expected an error with HTTP status {$status}");
        } catch (InvalidArgumentException | RuntimeException $error) {
            self::assertSame($status, $error instanceof InvalidArgumentException ? 400 : $error->getCode(), $error->getMessage());
        }
    }

    private function slipCounts(): array
    {
        $counts = [];
        foreach (['entry', 'slips', 'slipMorph', 'citation', 'slip_citation'] as $table) {
            $counts[$table] = $this->fixture->connection()->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
        }
        return $counts;
    }
}
