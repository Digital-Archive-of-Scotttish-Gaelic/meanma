<?php

declare(strict_types=1);

namespace Tests\Integration;

use models\database;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\CorpusMetadataFixture;
use Tests\Support\TestDatabase;

use function migrations\migrateParentChildTextIdentifiers;

require_once __DIR__ . '/../../migrations/20261117_parent_child_text_identifiers.php';

final class TextIdentifierMigrationTest extends TestCase
{
    private TestDatabase $fixture;
    private PDO $db;

    protected function setUp(): void
    {
        $this->fixture = new TestDatabase();
        $this->db = $this->fixture->connection();
        CorpusMetadataFixture::install($this->db);
    }

    protected function tearDown(): void
    {
        $this->fixture->drop();
    }

    public function testOriginalSchemaPreservesDatesIdentifiersAndRelationships(): void
    {
        $this->db->exec('ALTER TABLE slips ADD INDEX fixture_filename (filename)');
        $expected = $this->records();
        $report = migrateParentChildTextIdentifiers($this->db);
        self::assertSame(['text', 'text_writer', 'slips'], $report['changed']);
        self::assertSame(['text' => 4, 'text_writer' => 2, 'slips' => 3], $report['rows']);
        self::assertSame($expected, $this->records());
        self::assertSame(['1800.5', '1500.0', '1700.5', null], array_column($expected[0], 2));
        self::assertSame([], migrateParentChildTextIdentifiers($this->db)['changed']);
        self::assertSame($expected, $this->records());
    }

    public function testPartiallyMigratedSchemaPreservesIndependentChildIds(): void
    {
        CorpusMetadataFixture::migrate($this->db);
        $this->db->exec("INSERT INTO text (id,partOf,date,title) VALUES ('268-2','268',1901.5,'Child')");
        $this->db->exec("UPDATE text_writer SET text_id = '268-2' WHERE id = 1");
        $this->db->exec("UPDATE slips SET text_id = '268-2' WHERE auto_id = 1");
        $expected = $this->records();
        self::assertSame(['text_writer', 'slips'], migrateParentChildTextIdentifiers($this->db)['changed']);
        self::assertSame($expected, $this->records());
    }

    public function testPreflightRejectsIncompatibleLaterTableBeforeChangingText(): void
    {
        $this->db->exec('ALTER TABLE slips MODIFY text_id VARCHAR(100) NOT NULL');
        try {
            migrateParentChildTextIdentifiers($this->db);
            self::fail('The incompatible schema was accepted.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('slips.text_id', $error->getMessage());
        }
        self::assertSame('int unsigned', $this->idType());
    }

    public function testPreflightRejectsIncomingForeignKeyBeforeDdl(): void
    {
        $this->db->exec('CREATE TABLE text_dependency (id INT UNSIGNED NOT NULL, FOREIGN KEY (id) REFERENCES text(id)) ENGINE=InnoDB');
        try {
            migrateParentChildTextIdentifiers($this->db);
            self::fail('The foreign key was overlooked.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('foreign key', $error->getMessage());
        }
        self::assertSame('int unsigned', $this->idType());
    }

    public function testRetryCompletesAfterLaterAlterTimesOut(): void
    {
        $blocker = (new database())->getDatabaseHandle();
        $blocker->beginTransaction();
        $blocker->query('SELECT auto_id FROM slips WHERE auto_id = 1')->fetchAll();
        $expected = $this->records();
        try {
            migrateParentChildTextIdentifiers($this->db, 1);
            self::fail('The ALTER unexpectedly obtained its metadata lock.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Completed ALTERs: text, text_writer', $error->getMessage());
        } finally {
            $blocker->rollBack();
        }
        self::assertSame('varchar(50)', $this->idType());
        self::assertSame(['slips'], migrateParentChildTextIdentifiers($this->db)['changed']);
        self::assertSame($expected, $this->records());
    }

    /** @dataProvider invalidPrimaryKeys */
    public function testPreflightRequiresTheExpectedPrimaryKeys(string $alter, string $target): void
    {
        $this->db->exec($alter);
        try {
            migrateParentChildTextIdentifiers($this->db);
            self::fail('The unexpected primary key was accepted.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString($target, $error->getMessage());
        }
        self::assertSame('int unsigned', $this->idType());
    }

    public static function invalidPrimaryKeys(): array
    {
        return [
            ['ALTER TABLE text DROP PRIMARY KEY', 'text.id'],
            ['ALTER TABLE text_writer DROP PRIMARY KEY, MODIFY id INT UNSIGNED NOT NULL', 'text_writer.id'],
            ['ALTER TABLE slips DROP PRIMARY KEY, ADD PRIMARY KEY(auto_id, entry_id)', 'slips.auto_id'],
        ];
    }

    public function testAlreadyAtTargetStillVerifiesRowsAndDependencies(): void
    {
        $first = migrateParentChildTextIdentifiers($this->db);
        self::assertSame(['changed' => [], 'rows' => $first['rows']], migrateParentChildTextIdentifiers($this->db));
        $this->db->exec('CREATE TABLE text_dependency (
            id VARCHAR(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL,
            FOREIGN KEY (id) REFERENCES text(id)
        ) ENGINE=InnoDB');
        $this->expectExceptionMessage('foreign key');
        migrateParentChildTextIdentifiers($this->db);
    }

    private function records(): array
    {
        return [
            $this->db->query('SELECT CAST(id AS CHAR), partOf, date FROM text ORDER BY BINARY CAST(id AS CHAR)')->fetchAll(PDO::FETCH_NUM),
            $this->db->query('SELECT text_id, writer_id FROM text_writer ORDER BY id')->fetchAll(PDO::FETCH_NUM),
            $this->db->query('SELECT text_id, entry_id FROM slips ORDER BY auto_id')->fetchAll(PDO::FETCH_NUM),
        ];
    }

    private function idType(): string
    {
        return $this->db->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'text' AND COLUMN_NAME = 'id'")->fetchColumn();
    }
}
