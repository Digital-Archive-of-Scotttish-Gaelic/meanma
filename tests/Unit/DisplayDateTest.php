<?php

declare(strict_types=1);

namespace Tests\Unit;

use DOMDocument;
use models\displaydate;
use models\security;
use PHPUnit\Framework\TestCase;

final class DisplayDateTest extends TestCase
{
    /** @dataProvider dates */
    public function testDisplayDateHtml(?string $date, string $expected): void
    {
        self::assertSame($expected, displaydate::html($date));
    }

    public function testSafeDateSurvivesAnHtmlTooltipAttribute(): void
    {
        $date = displaydate::html('<em>a</em>1844 &amp; <img src=x onerror=alert(1)>');
        $view = new DOMDocument();
        $view->loadHTML('<a title="' . security::escape($date) . '">date</a>', LIBXML_NONET);
        $title = $view->getElementsByTagName('a')->item(0)->getAttribute('title');
        self::assertSame($date, $title);

        $tooltip = new DOMDocument();
        $tooltip->loadHTML('<div>' . $title . '</div>', LIBXML_NONET);
        self::assertSame('a', $tooltip->getElementsByTagName('em')->item(0)->textContent);
        self::assertSame(0, $tooltip->getElementsByTagName('img')->length);
        self::assertSame('a1844 & <img src=x onerror=alert(1)>', $tooltip->getElementsByTagName('div')->item(0)->textContent);
    }

    public static function dates(): array
    {
        return [
            'after' => ['<em>a</em>1844', '<em>a</em>1844'],
            'circa' => ['<em>c.</em>1850', '<em>c.</em>1850'],
            'ordinary date' => ['1850–1852', '1850–1852'],
            'Unicode and punctuation' => ['mu 1850 — Dà bhliadhna', 'mu 1850 — Dà bhliadhna'],
            'zero' => ['0', '0'],
            'missing date' => [null, ''],
            'empty date' => ['', ''],
            'existing entities' => ['&nbsp;&amp;&#x2013;1850', '&nbsp;&amp;&#x2013;1850'],
            'ampersand and existing entity' => ['<em>a &amp; c.</em> A & B', '<em>a &amp; c.</em> A &amp; B'],
            'encoded markup remains text' => ['&lt;em&gt;a&lt;/em&gt;1844', '&lt;em&gt;a&lt;/em&gt;1844'],
            'unknown entity' => ['a&noSuchEntity;1844', 'a&amp;noSuchEntity;1844'],
            'unclosed emphasis' => ['<em>c.1850', '&lt;em&gt;c.1850'],
            'unmatched closing emphasis' => ['a</em>1844', 'a&lt;/em&gt;1844'],
            'broken opener' => ['<em a</em>1844', '&lt;em a&lt;/em&gt;1844'],
            'self-closing emphasis' => ['<em/>1844', '&lt;em/&gt;1844'],
            'space inside a tag' => ['<em >a</em>1844', '&lt;em &gt;a&lt;/em&gt;1844'],
            'uppercase is outside the allowlist' => ['<EM>a</EM>1844', '&lt;EM&gt;a&lt;/EM&gt;1844'],
            'script' => ['<script>alert(1)</script>1844', '&lt;script&gt;alert(1)&lt;/script&gt;1844'],
            'event handler on emphasis' => ['<em onclick="alert(1)">a</em>1844', '&lt;em onclick=&quot;alert(1)&quot;&gt;a&lt;/em&gt;1844'],
            'emphasis inside an attribute' => ['<img onerror="<em>a</em>">1844', '&lt;img onerror=&quot;&lt;em&gt;a&lt;/em&gt;&quot;&gt;1844'],
            'emphasis inside a comment' => ['<!--<em>a</em>-->1844', '&lt;!--&lt;em&gt;a&lt;/em&gt;--&gt;1844'],
            'nested emphasis' => ['<em><em>a</em></em>1844', '<em><em>a</em></em>1844'],
            'unexpected tag inside emphasis' => ['<em><strong>a</strong></em>1844', '<em>&lt;strong&gt;a&lt;/strong&gt;</em>1844'],
            'attribute breakout' => ['"><svg onload=x>1850', '&quot;&gt;&lt;svg onload=x&gt;1850'],
        ];
    }
}
