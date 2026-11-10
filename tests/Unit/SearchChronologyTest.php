<?php

declare(strict_types=1);

namespace Tests\Unit;

use models\searchchronology;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SearchChronologyTest extends TestCase
{
    private PDO $database;

    protected function setUp(): void
    {
        $this->database = new PDO('sqlite::memory:');
        $this->database->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->database->exec(
            "CREATE TABLE text (id INTEGER PRIMARY KEY, date NUMERIC NULL, add_to_corpus TEXT NOT NULL DEFAULT 'y')"
        );
    }

    public function testOrdersFractionalDatesThenEqualDateIdsAndNullsLast(): void
    {
        $this->insertText(40, null);
        $this->insertText(30, '1870.5');
        $this->insertText(20, '1870.0');
        $this->insertText(10, '1870.5');
        $this->insertText(5, null);

        self::assertSame(
            ['_20', '_10', '_30', '_5', '_40'],
            (new searchchronology($this->database))->orderedTextIds()
        );
    }

    public function testRestrictionUsesParentIdForSplitCorpusDocuments(): void
    {
        $this->insertText(192, '1550.0');
        $this->insertText(200, '1500.0');

        self::assertSame(
            ['_192'],
            (new searchchronology($this->database))->orderedTextIds('_192-11a')
        );
    }

    public function testRestrictionRemovesDuplicateIds(): void
    {
        $this->insertText(1, '1900.0');

        self::assertSame(
            [1],
            searchchronology::databaseIdsFromTextFilter('_1,1,_1')
        );
    }

    public function testPaginationCanCrossFromDatedToUndatedTextsWithoutLoss(): void
    {
        $this->insertText(1, '1800.0');
        $this->insertText(2, '1900.0');
        $this->insertText(3, null);
        $this->insertText(4, null);

        $orderedIds = (new searchchronology($this->database))->orderedTextIds();

        self::assertSame(['_2', '_3'], array_slice($orderedIds, 1, 2));
        self::assertSame(['_1', '_2', '_3', '_4'], $orderedIds);
        self::assertCount(4, array_unique($orderedIds));
    }

    public function testRepeatedProjectionsAreDeterministic(): void
    {
        $this->insertText(3, null);
        $this->insertText(2, '1870.5');
        $this->insertText(1, '1870.5');

        $chronology = new searchchronology($this->database);

        self::assertSame($chronology->orderedTextIds(), $chronology->orderedTextIds());
    }

    public function testProjectionDoesNotExcludeRowsMarkedOutsideCorpus(): void
    {
        $this->insertText(1, '1800.0');
        $statement = $this->database->prepare(
            "INSERT INTO text (id, date, add_to_corpus) VALUES (?, ?, 'n')"
        );
        $statement->execute([2, '1700.0']);

        self::assertSame(
            ['_2', '_1'],
            (new searchchronology($this->database))->orderedTextIds()
        );
    }

    public function testMissingRestrictedMetadataIsTreatedAsUndated(): void
    {
        $this->insertText(10, '1800.0');

        self::assertSame(
            ['_10', '_999'],
            (new searchchronology($this->database))->orderedTextIds('_999,_10')
        );
    }

    public function testProjectionIdentifiesUndatedIdsForElementalMerging(): void
    {
        $this->insertText(3, null);
        $this->insertText(2, '1800.0');

        self::assertSame([
            'chronology' => ['_2', '_3', '_375'],
            'undated' => ['_3', '_375'],
        ], (new searchchronology($this->database))->projection('_375,_3,_2'));
    }

    public function testInvalidTextIdentifierFailsClosed(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid corpus text identifier');

        searchchronology::databaseIdsFromTextFilter('_1,not-an-id');
    }

    private function insertText(int $id, ?string $date): void
    {
        $statement = $this->database->prepare('INSERT INTO text (id, date) VALUES (?, ?)');
        $statement->execute([$id, $date]);
    }
}
