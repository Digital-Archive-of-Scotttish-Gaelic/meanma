<?php

declare(strict_types=1);

namespace Tests\Integration;

use models\citationmutation;
use models\database;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Tests\Support\CorpusMetadataFixture;
use Tests\Support\TestDatabase;

final class CitationMutationTest extends TestCase
{
    private TestDatabase $fixture;
    private PDO $pdo;
    private database $db;
    private citationmutation $mutations;
    private string $xml;

    protected function setUp(): void
    {
        $this->fixture = new TestDatabase();
        $this->pdo = $this->fixture->connection();
        CorpusMetadataFixture::install($this->pdo);
        CorpusMetadataFixture::migrate($this->pdo);
        CorpusMetadataFixture::seedCitationSecurity($this->pdo);
        $_SESSION = ['user' => 'admin@example.test', 'groupId' => 1];
        $this->db = new database();
        $this->mutations = new citationmutation($this->db);
        $this->xml = sys_get_temp_dir() . '/meanma-citation-test-' . bin2hex(random_bytes(6));
        mkdir($this->xml, 0700);
        file_put_contents($this->xml . '/citation-nested.xml', CorpusMetadataFixture::CITATION_XML);
        putenv('MEANMA_CORPUS_XML_ROOT=' . $this->xml);
    }

    protected function tearDown(): void
    {
        putenv('MEANMA_CORPUS_XML_ROOT');
        $_SESSION = [];
        unlink($this->xml . '/citation-nested.xml');
        rmdir($this->xml);
        $this->fixture->drop();
    }

    /** @dataProvider rollbackOperations */
    public function testDependentFailureRollsBack(string $table, string $event, string $operation, array $arguments): void
    {
        $before = $this->state();
        $this->pdo->exec("CREATE TRIGGER reject_fixture_write BEFORE $event ON $table
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'isolated failure'");
        ob_start();
        try {
            $this->mutations->$operation(...$arguments);
            self::fail('The dependent failure was ignored.');
        } catch (PDOException $error) {
            self::assertSame('45000', (string)$error->getCode());
        } finally {
            self::assertStringNotContainsString('isolated failure', ob_get_clean());
        }
        self::assertSame($before, $this->state());
    }

    public static function rollbackOperations(): array
    {
        return [
            'citation delete after dependent rows' => ['citation', 'DELETE', 'deleteCitation', [40]],
            'translation delete after unlink' => ['translation', 'DELETE', 'translation', ['deleteTranslation', ['id' => 40]]],
            'translation creation after insert' => ['citation_translation', 'INSERT', 'translation', ['createTranslation', ['citationId' => 40]]],
            'citation creation after insert' => ['slip_citation', 'INSERT', 'saveCitation',
                [['slipId' => 40, 'type' => 'draft', 'preScope' => 0, 'postScope' => 0], true]],
            'emendation after holding insert' => ['emendation', 'UPDATE', 'annotation',
                ['createEmendation', ['cid' => 43, 'tid' => 'pre_1', 'type' => 'sic', 'pos' => 'before']]],
            'ellipsis after holding insert' => ['deletion', 'UPDATE', 'annotation', ['createDeletion', ['cid' => 43, 'tid' => 'pre_1']]],
            'bulk slip delete after dependent writes' => ['slips', 'DELETE', 'deleteBatch', [[40, 41]]],
            'bulk entry delete after dependent writes' => ['entry', 'DELETE', 'deleteBatch', [[40, 41], true]],
        ];
    }

    public function testCompetingAttachmentWaitsForTheEntryLockAndDoesNotCreateDuplicateLinks(): void
    {
        $first = $this->pdo;
        $first->beginTransaction();
        $first->query('SELECT id FROM entry WHERE id = 43 FOR UPDATE')->fetchAll();
        $this->db->getDatabaseHandle()->exec('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            $this->mutations->attach(43, 43, 44);
            self::fail('The other editor bypassed the lock.');
        } catch (PDOException $error) {
            self::assertSame(1205, $error->errorInfo[1]);
        } finally {
            $first->rollBack();
        }
        self::assertSame(['id' => 43], $this->mutations->attach(43, 43, 44));
        self::assertSame(['id' => 43], $this->mutations->attach(43, 43, 44));
        self::assertSame(1, (int)$first->query('SELECT COUNT(*) FROM slip_citation WHERE slip_id=44 AND citation_id=43')->fetchColumn());
    }

    public function testBulkDeletePreservesSharedRecordsAndDeletesEveryUnsharedDependent(): void
    {
        $this->mutations->attach(43, 43, 44);
        $this->pdo->exec('INSERT INTO citation_translation (citation_id, translation_id) VALUES (41,40)');
        self::assertSame([40, 43], $this->mutations->deleteBatch([43, 40]));
        self::assertSame(0, (int)$this->pdo->query('SELECT COUNT(*) FROM citation WHERE id=40')->fetchColumn());
        self::assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM citation WHERE id=43')->fetchColumn());
        self::assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM translation WHERE id=40')->fetchColumn());
        self::assertSame([44], $this->mutations->deleteBatch([43], true));
        self::assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM emendation')->fetchColumn());
        self::assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM deletion')->fetchColumn());
    }

    public function testTranslationCreationCanRetryAfterTheAssociationFails(): void
    {
        $request = ['citationId' => 40, 'creationToken' => str_repeat('a', 32)];
        $before = $this->state();
        $this->pdo->exec("CREATE TRIGGER reject_link BEFORE INSERT ON citation_translation
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'isolated link failure'");
        try {
            $this->mutations->translation('createTranslation', $request);
            self::fail('The failed association was accepted.');
        } catch (PDOException $error) {
            self::assertSame('45000', (string)$error->getCode());
        }
        self::assertSame($before, $this->state());
        self::assertArrayNotHasKey('translationCreations', $_SESSION);
        $this->pdo->exec('DROP TRIGGER reject_link');

        $created = $this->mutations->translation('createTranslation', $request);
        self::assertSame('', $created['content']);
        $saved = $this->mutations->translation('saveTranslation', [
            'citationId' => 40, 'translationId' => $created['id'], 'type' => 'working',
            'content' => '<em onclick="fixture()">formatted</em>',
        ]);
        $after = $this->state();
        self::assertSame('<em>formatted</em>', $saved['content']);
        self::assertSame($saved, $this->mutations->translation('createTranslation', $request));
        self::assertSame($after, $this->state());
    }

    private function state(): array
    {
        $state = [];
        foreach (['entry', 'slips', 'slip_citation', 'citation', 'translation', 'citation_translation', 'emendation', 'deletion'] as $table) {
            $state[$table] = $this->pdo->query("SELECT * FROM $table ORDER BY 1,2")->fetchAll(PDO::FETCH_ASSOC);
        }
        return $state;
    }
}
