<?php

declare(strict_types=1);

namespace Tests\Integration;

use models\corpus_browse;
use models\corpussearchscope;
use models\database;
use models\searchchronology;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\TestDatabase;

final class CorpusIdentifierTest extends TestCase
{
    public function testIntegerColumnCanMatchAChildParameterButApplicationGuardsIt(): void
    {
        $fixture = new TestDatabase();
        try {
            $pdo = $fixture->connection();
            $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
            $pdo->exec('CREATE TABLE text (id INT UNSIGNED PRIMARY KEY, partOf VARCHAR(255), date DECIMAL(5,1))');
            $pdo->exec("INSERT INTO text VALUES (268, NULL, 1800.5), (804, NULL, NULL), (80401, '804', 1700.0)");
            $unsafe = $pdo->prepare('SELECT id FROM text WHERE id = ?');
            $unsafe->bindValue(1, '268-2', PDO::PARAM_STR);
            $unsafe->execute();
            self::assertSame('268', (string)$unsafe->fetchColumn());
            $unsafe->closeCursor();

            $scope = new corpussearchscope($pdo);
            self::assertSame(['_268-2'], $scope->resolve('268-2', null));
            self::assertSame([], $scope->resolve('268-2', '1800-1810'));
            self::assertSame(['_804', '_80401'], $scope->resolve('804', null));
            self::assertSame(['_80401'], $scope->resolve('804', '1699-1701'));
            self::assertSame([
                'chronology' => ['_268-2'], 'undated' => ['_268-2'],
            ], (new searchchronology($pdo, stringMetadataIds: true))->projection('_268-2'));
            self::assertSame([], (new corpussearchscope($pdo, stringMetadataIds: true))->resolve('268-2', '1800-1810'));

            $this->expectException(RuntimeException::class);
            $this->expectExceptionCode(409);
            new corpus_browse('268-2', new database());
        } finally {
            $fixture->drop();
        }
    }
}
