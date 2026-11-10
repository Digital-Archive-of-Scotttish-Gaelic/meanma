<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class XSearchFormOrderTest extends TestCase
{
    public function testNewSearchDefaultsToChronological(): void
    {
        $html = $this->renderForm([]);

        self::assertMatchesRegularExpression('/id="chronologicalOrderRadio" value="chronological"\s+checked/', $html);
        self::assertDoesNotMatchRegularExpression('/id="nativeOrderRadio" value="native"\s+checked/', $html);
    }

    public function testExplicitNativeSelectionSurvivesReturnToForm(): void
    {
        $html = $this->renderForm(['order' => 'native']);

        self::assertMatchesRegularExpression('/id="nativeOrderRadio" value="native"\s+checked/', $html);
        self::assertDoesNotMatchRegularExpression('/id="chronologicalOrderRadio" value="chronological"\s+checked/', $html);
    }

    public function testDictionaryFrequencyDefaultIsIndependentOfCorpusChronology(): void
    {
        self::assertStringContainsString('name="dictionary-order" value="desc"', $this->renderForm([]));
        self::assertStringContainsString('name="dictionary-order" value="chronological"', $this->renderForm(['dictionary-order' => 'chronological']));
        self::assertStringContainsString('name="dictionary-order" value="asc"', $this->renderForm(['dictionary-order' => 'asc']));
    }

    public function testResultPaginationStartsAtFirstPageAndCarriesOrder(): void
    {
        $view = file_get_contents(__DIR__ . '/../../views/xsearch-results.php');

        self::assertStringContainsString('loadPage(1, true)', $view);
        self::assertStringContainsString("'&order=' + encodeURIComponent(order)", $view);
        self::assertStringContainsString("json_encode((\$params['order'] ?? 'chronological') === 'native' ? 'native' : 'chronological')", $view);
        self::assertStringContainsString("'&order=' + encodeURIComponent(dictionaryOccurrenceOrder)", $view);
        self::assertStringContainsString("'order' => \$params['order']", $view);
    }

    public function testDictionaryOccurrenceJavascriptUsesTheSelectedOrder(): void
    {
        foreach (['' => 'chronological', 'chronological' => 'chronological', 'native' => 'native', 'invalid' => 'chronological'] as $selected => $expected) {
            $previousGet = $_GET;
            $_GET = ['view' => 'corpus', 'id' => '0'];
            $params = ['q' => 'craobh', 'mode' => 'head-form', 'text' => '_1,_2'];
            if ($selected !== '') {
                $params['order'] = $selected;
            }
            try {
                ob_start();
                require __DIR__ . '/../../views/xsearch-results.php';
                $html = (string)ob_get_clean();
            } finally {
                $_GET = $previousGet;
            }

            self::assertStringContainsString('const dictionaryOccurrenceOrder = "' . $expected . '";', $html);
        }
    }

    private function renderForm(array $parameters): string
    {
        $previousGet = $_GET;
        $_GET = array_merge(['id' => '0'], $parameters);
        $minMaxDates = ['min' => 1100, 'max' => 2023];
        $districts = [];
        $distinctPOS = [];

        try {
            ob_start();
            require __DIR__ . '/../../views/xsearch-form.php';

            return (string)ob_get_clean();
        } finally {
            $_GET = $previousGet;
        }
    }
}
