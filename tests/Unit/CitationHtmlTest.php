<?php

declare(strict_types=1);

namespace Tests\Unit;

use models\citationhtml;
use PHPUnit\Framework\TestCase;

final class CitationHtmlTest extends TestCase
{
    /** @dataProvider fragments */
    public function testFormatsOnlySafeMarkup(string $source, string $expected): void
    {
        self::assertSame($expected, citationhtml::format($source));
        self::assertSame($expected, citationhtml::format($expected));
    }

    public static function fragments(): array
    {
        return [
            ['<p onclick="danger()">Gàidhlig <em>italic</em><br><strong>bold</strong></p>',
                '<p>Gàidhlig <em>italic</em><br><strong>bold</strong></p>'],
            ['<script>danger()</script><svg><a>hidden</a></svg><a href="javascript:danger()">link</a>', 'link'],
            ['&lt;img src=x onerror=danger()&gt; &amp; &quot;', '&lt;img src=x onerror=danger()&gt; &amp; &quot;'],
            ['<EM x=y>preserved<STRONG>balanced</em><img src=x onerror=danger()>',
                '<em>preserved<strong>balanced</strong></em>'],
            ['</body><iframe srcdoc="x">unsafe</iframe><mark title="&quot; bad">text</mark>', '<mark>text</mark>'],
            ['<p>word<sup>2</sup> and H<sub>2</sub>O</p>', '<p>word<sup>2</sup> and H<sub>2</sub>O</p>'],
        ];
    }
}
