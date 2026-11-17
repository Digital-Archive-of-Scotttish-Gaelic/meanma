<?php

declare(strict_types=1);

namespace Tests\Unit;

use InvalidArgumentException;
use models\corpussearchscope;
use PDO;
use PHPUnit\Framework\TestCase;

final class CorpusSearchScopeTest extends TestCase
{
    public function testCurrentSchemaPreservesNumericRelationshipsAndRestrictsAnExactChild(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->exec('CREATE TABLE text (id INTEGER PRIMARY KEY, partOf TEXT, date NUMERIC)');
        $db->exec("INSERT INTO text VALUES (268, NULL, 1800), (804, NULL, NULL), (80401, '804', 1700.5), (80402, '804', NULL)");
        $scope = new corpussearchscope($db);

        self::assertNull($scope->resolve('0', null));
        self::assertSame(['_268'], $scope->resolve('268', null));
        self::assertSame(['_804', '_80401', '_80402'], $scope->resolve('804', null));
        self::assertSame(['_80402'], $scope->resolve('80402', null));
        self::assertSame(['_268-2'], $scope->resolve('268-2', null));
        self::assertSame(['_192-11a'], $scope->resolve('192-11a', null));
        self::assertSame(['_375'], $scope->resolve('375', null));
        self::assertSame([], $scope->resolve('268-2', '1790-1810'));
        self::assertSame([], $scope->resolve('375', '1790-1810'));
        self::assertSame([], $scope->resolve('0', '1000-1100'));
        self::assertSame(['_80401'], $scope->resolve('804', '1700.5-1700.5'));
        self::assertSame([], $scope->resolve('80401', '1800-1900'));
        self::assertSame(['_268', '_80401'], $scope->resolve('0', '1700-1800'));
    }

    public function testMetadataOnlyParentUsesExactChildrenAndTheirOwnDates(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->exec('CREATE TABLE text (id TEXT PRIMARY KEY, partOf TEXT, date NUMERIC, filepath TEXT)');
        $db->exec("INSERT INTO text VALUES ('268', NULL, 1800, '268.xml'), ('268-1', '268', 1700, '268-1.xml'),
            ('268-2', '268', NULL, '268-2.xml'), ('268-10', '268', 1900, '268-10.xml'), ('268-3', '999', 1800, NULL),
            ('804', NULL, NULL, NULL), ('80401', '804', 1700, NULL), ('80402', '804', NULL, NULL)");
        $scope = new corpussearchscope($db, stringMetadataIds: true);

        self::assertSame(['_268', '_268-1', '_268-2', '_268-10'], $scope->resolve('268', null));
        self::assertSame(['_268-1', '_268-2', '_268-10'], $scope->resolve('268', null, parentIsContainer: true));
        self::assertSame(['_268-2'], $scope->resolve('268-2', null, parentIsContainer: true));
        self::assertSame([], $scope->resolve('268-2', '1700-1900'));
        self::assertSame(['_268-1'], $scope->resolve('268', '1700-1850', parentIsContainer: true));
        self::assertSame(['_268-10'], $scope->resolve('268-10', '1900-1900'));

        $db->exec("UPDATE text SET filepath = NULL WHERE id = '268'");
        self::assertSame(['_268-1', '_268-2', '_268-10'], $scope->resolve('268', null));
        self::assertSame(['_268-1'], $scope->resolve('268', '1700-1850'));
        self::assertSame(['_268-2'], $scope->resolve('268-2', null));
        self::assertSame(['_804', '_80401', '_80402'], $scope->resolve('804', null));
    }

    public function testReversedDateRangeIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        corpussearchscope::parseDateRange('1800-1700');
    }

    public function testCandidateScopeKeepsLegacyAliasesAndRespectsAnExactChildDate(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->exec('CREATE TABLE text (id TEXT PRIMARY KEY, partOf TEXT, date NUMERIC, filepath TEXT)');
        $db->exec("INSERT INTO text VALUES ('192',NULL,1550,'192.xml'),('192-11a','192',NULL,NULL),('192-13',NULL,1800,NULL)");
        $scope = new corpussearchscope($db, stringMetadataIds: true);
        $refs = $scope->resolve('192', '1500-1600');
        self::assertContains('_192', $refs);
        self::assertContains('_192-1', $refs);
        self::assertNotContains('_192-11a', $refs);
        self::assertNotContains('_192-13', $refs);
        self::assertSame([], $scope->resolve('192-11a', '1500-1600'));
        self::assertSame(['_192-1'], $scope->resolve('192-1', '1500-1600'));
    }
}
