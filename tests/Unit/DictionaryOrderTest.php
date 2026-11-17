<?php

declare(strict_types=1);

namespace Tests\Unit;

use models\dictionaryorder;
use models\searchchronology;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DictionaryOrderTest extends TestCase
{
    private array $forms;
    private array $projection;

    protected function setUp(): void
    {
        $database = new PDO('sqlite::memory:');
        $database->exec('CREATE TABLE text (id INTEGER PRIMARY KEY, date NUMERIC NULL)');
        $database->exec('INSERT INTO text (id, date) VALUES (1, 1870.5), (2, 1870.0), (3, 1870.5), (4, NULL), (5, NULL), (192, 1800.0)');
        $this->projection = (new searchchronology($database))->projection();
        $this->forms = [
            ['word-form' => 'a', 'pos' => 'noun', 'count' => 7, 'text-ids' => '_3,_5'],
            ['word-form' => 'b', 'pos' => 'noun', 'count' => 7, 'text-ids' => '_1'],
            ['word-form' => 'c', 'pos' => 'verb', 'count' => 2, 'text-ids' => '_2,_1,_4'],
            ['word-form' => 'd', 'pos' => 'noun', 'count' => 1, 'text-ids' => '_4,_5'],
            ['word-form' => 'e', 'pos' => 'noun', 'count' => 3, 'text-ids' => '_5'],
            ['word-form' => 'f', 'pos' => 'verb', 'count' => 4, 'text-ids' => '_1'],
        ];
    }

    public function testChronologyUsesEarliestDatedOccurrenceAndFractionalPrecision(): void
    {
        $sorted = dictionaryorder::sort($this->forms, 'chronological', $this->projection);

        self::assertSame(['c', 'b', 'f', 'a', 'd', 'e'], array_column($sorted, 'word-form'));
        self::assertCount(count($this->forms), $sorted);
        self::assertSame(24, array_sum(array_column($sorted, 'count')));
    }

    public function testFrequencyOptionsPreserveCountsAndExistingStableTies(): void
    {
        self::assertSame(['a', 'b', 'f', 'e', 'c', 'd'], array_column(dictionaryorder::sort($this->forms, 'desc'), 'word-form'));
        self::assertSame(['d', 'c', 'e', 'f', 'a', 'b'], array_column(dictionaryorder::sort($this->forms, 'asc'), 'word-form'));
        self::assertSame('desc', dictionaryorder::normalize(null));
        self::assertSame('desc', dictionaryorder::normalize('invalid'));
    }

    public function testRepeatedRequestsAndSwitchingModesAreDeterministic(): void
    {
        $expected = dictionaryorder::sort($this->forms, 'chronological', $this->projection);
        dictionaryorder::sort($this->forms, 'asc');
        dictionaryorder::sort($this->forms, 'desc');

        self::assertSame($expected, dictionaryorder::sort($this->forms, 'chronological', $this->projection));
        $pages = array_chunk($expected, 2);
        self::assertSame($expected, array_merge(...$pages));
        self::assertSame(['f', 'a'], array_column($pages[1], 'word-form'));
    }

    public function testSplitDocumentsReuseParentDateAndMissingMetadataIsUndated(): void
    {
        $forms = [
            ['word-form' => 'missing', 'text-ids' => '_375'],
            ['word-form' => 'split', 'text-ids' => '_192-11a,_5'],
            ['word-form' => 'undated', 'text-ids' => '_4'],
        ];

        self::assertSame(['split', 'undated', 'missing'], array_column(
            dictionaryorder::sort($forms, 'chronological', $this->projection), 'word-form'
        ));
    }

    public function testMissingTextSummaryIsReportedInsteadOfSilentlyMisordering(): void
    {
        $this->expectException(RuntimeException::class);
        dictionaryorder::sort([['word-form' => 'missing']], 'chronological', $this->projection);
    }

    public function testMixedUndatedAttestationsUseNaturalOrderAndKeepTheirOwnIdentity(): void
    {
        $forms = [
            ['word-form' => 'tenth', 'text-ids' => '_268-10'],
            ['word-form' => 'second', 'text-ids' => '_268-2'],
            ['word-form' => 'first', 'text-ids' => '_268-1'],
            ['word-form' => 'parent', 'text-ids' => '_268'],
        ];
        $projection = ['chronology' => ['_268', '_268-2'], 'undated' => ['_268-2']];
        self::assertSame(['parent', 'first', 'second', 'tenth'], array_column(
            dictionaryorder::sort($forms, 'chronological', $projection), 'word-form'
        ));
    }

    public function testEmptyAndEntirelyUndatedEntriesRemainPresent(): void
    {
        $forms = [['word-form' => 'empty', 'text-ids' => ''], ['word-form' => 'undated', 'text-ids' => '_4']];

        self::assertSame(['undated', 'empty'], array_column(
            dictionaryorder::sort($forms, 'chronological', $this->projection), 'word-form'
        ));
    }

    public function testDictionaryNavigationPreservesModeAndResetsPaging(): void
    {
        $view = file_get_contents(__DIR__ . '/../../views/xsearch-results.php');
        self::assertStringContainsString("'chronological' => 'Chronological (earliest first)'", $view);
        self::assertStringContainsString("url.searchParams.set('dictionary-order', selectedOrder)", $view);
        self::assertStringContainsString("url.searchParams.delete('page')", $view);
        self::assertStringContainsString("url.searchParams.delete('start')", $view);
        self::assertStringContainsString("'dictionary-order' => models\\dictionaryorder::normalize", $view);
        self::assertStringContainsString('loadDictionaryPage(formNum, 1)', $view);
        self::assertStringContainsString('loadDictionaryPage(formNum, pagination.pageNumber)', $view);
        self::assertStringContainsString("window.history.replaceState(null, '', url.toString())", $view);
        self::assertStringContainsString("$(document).on('dictionary-order-changed'", $view);
        self::assertStringContainsString('const requestVersion = state.requestVersion = (state.requestVersion || 0) + 1', $view);
        self::assertSame(4, substr_count($view, 'if (state.requestVersion !== requestVersion) return;'));
    }

    public function testOccurrenceOrderingIsChronologicalIndependentlyOfLexicalGrouping(): void
    {
        $view = file_get_contents(__DIR__ . '/../../views/xsearch-results.php');
        $start = strpos($view, 'const dictionaryStates = {}');
        $occurrences = substr($view, $start);

        self::assertStringContainsString('const dictionaryOccurrenceOrder = "chronological";', $view);
        self::assertStringContainsString("'&order=' + encodeURIComponent(dictionaryOccurrenceOrder)", $occurrences);
        self::assertStringNotContainsString("\$_GET['dictionary-order']", $occurrences);
        self::assertStringContainsString("'&head-form=' + encodeURIComponent(state.headForm)", $occurrences);
        self::assertStringContainsString("'&pos=' + encodeURIComponent(state.pos)", $occurrences);
        self::assertStringContainsString("'&text=' + encodeURIComponent(dictionaryTextFilter)", $occurrences);
        self::assertStringContainsString("'&start=' + start", $occurrences);
        self::assertStringContainsString("'&include-total=false'", $occurrences);
        self::assertStringContainsString('if (dictionaryStates[formNum])', $occurrences);
        self::assertStringContainsString('target="_blank"', $view);
    }
}
