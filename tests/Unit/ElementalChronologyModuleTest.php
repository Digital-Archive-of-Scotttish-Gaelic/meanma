<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class ElementalChronologyModuleTest extends TestCase
{
    private const ORIGINAL_CHECKSUM = '97b19fdd52e2fbad69d771c16fb30961bb297a7354d3afb1f948ed6679c5c9e1';

    public function testNativeRollbackModuleIsPreservedExactly(): void
    {
        self::assertSame(
            self::ORIGINAL_CHECKSUM,
            hash_file('sha256', __DIR__ . '/../../elemental/meanma.xqm.native-1.2.0')
        );
    }

    public function testWordEndpointsExposeExplicitOrderingParameters(): void
    {
        $module = $this->module();

        self::assertSame(3, substr_count($module, '%rest:query-param("order", "{$order}", "native")'));
        self::assertSame(3, substr_count($module, '%rest:query-param("chronology", "{$chronology}")'));
        self::assertSame(3, substr_count($module, '%rest:query-param("undated", "{$undated}")'));
        self::assertStringContainsString('$order-value eq "chronological"', $module);
        self::assertStringContainsString('else ma:search-word($word-form, $head-form, $text)', $module);
    }

    public function testChronologicalTraversalPrecedesPaginationAndContext(): void
    {
        $module = $this->module();
        $searchStart = strpos($module, 'let $all-matching-words :=');
        $chronologicalSearch = strpos($module, 'ma:search-word-chronological(', $searchStart);
        $pagination = strpos($module, 'fn:subsequence(', $searchStart);
        $context = strpos($module, 'ma:add-word-context(', $searchStart);

        self::assertIsInt($searchStart);
        self::assertIsInt($chronologicalSearch);
        self::assertIsInt($pagination);
        self::assertIsInt($context);
        self::assertLessThan($pagination, $chronologicalSearch);
        self::assertLessThan($context, $pagination);
    }

    public function testDictionaryTextSummariesAreOptionalAndCollectEveryAttestation(): void
    {
        $module = $this->module();

        self::assertSame(2, substr_count($module, '%rest:query-param("include-texts", "{$include-texts}", "false")'));
        self::assertStringContainsString('if ($include-texts)', $module);
        self::assertStringContainsString('$match ! ma:source-text-ref(.)', $module);
        self::assertStringContainsString('<result text-ref="{ma:source-text-ref(.)}">', $module);
        self::assertStringContainsString('string($word/ancestor::c:text[@ref][1]/@ref)', $module);
    }

    public function testReleaseModuleMatchesValidatedCandidateWithoutExperimentalInstrumentation(): void
    {
        $module = $this->module();

        self::assertStringContainsString('$ma:api-version as xs:string := "1.4.0"', $module);
        self::assertStringNotContainsString('$started-matching', $module);
        self::assertStringNotContainsString('$finished-matching', $module);
        self::assertStringNotContainsString('X-Time-Matching', $module);
        self::assertStringNotContainsString('matching-time=', $module);
        self::assertStringNotContainsString('cache:put(', $module);
        self::assertStringNotContainsString('cache:get(', $module);
        self::assertStringNotContainsString('ordered-result-cache', $module);
    }

    public function testLargeRequestsUseTheSameSearchFunctions(): void
    {
        $module = $this->module();
        self::assertSame(2, substr_count($module, '%rest:POST("{$body}")'));
        self::assertMatchesRegularExpression('/function ma:search-word-post\b[\s\S]*?return ma:search-word-json\(/', $module);
        self::assertMatchesRegularExpression('/function ma:search-xforms-post\b[\s\S]*?return ma:search-xforms-json\(/', $module);
    }

    public function testPosFilteringPreservesOrderedSequenceBeforeCountAndPagination(): void
    {
        $module = $this->module();
        $filter = strpos($module, 'then filter($ordered-matches, function($word) { $word/@pos = $pos })');
        $count = strpos($module, 'then count($all-matching-words)');
        $pagination = strpos($module, 'fn:subsequence(', $count);

        self::assertIsInt($filter);
        self::assertIsInt($count);
        self::assertIsInt($pagination);
        self::assertLessThan($count, $filter);
        self::assertLessThan($pagination, $filter);
        self::assertStringNotContainsString('$ordered-matches[@pos = $pos]', $module);
    }

    public function testChronologicalPathSortsOnlyBoundedDocumentBatches(): void
    {
        $module = $this->module();
        $start = strpos($module, 'function ma:search-word-chronological(');
        $end = strpos($module, 'function ma:search-word-results(', $start);
        $chronologicalHelpers = substr($module, $start, $end - $start);

        self::assertStringContainsString('subsequence($chronology', $chronologicalHelpers);
        self::assertStringContainsString('div 50', $chronologicalHelpers);
        self::assertMatchesRegularExpression('/let \$batch-matches[^;]+\R\s+return\R\s+for \$word/s', $chronologicalHelpers);
        self::assertStringContainsString('stable order by', $chronologicalHelpers);
        self::assertStringContainsString('let $batch-matches := ma:search-word-in-text', $chronologicalHelpers);
    }

    private function module(): string
    {
        return (string)file_get_contents(__DIR__ . '/../../elemental/meanma.xqm');
    }
}
