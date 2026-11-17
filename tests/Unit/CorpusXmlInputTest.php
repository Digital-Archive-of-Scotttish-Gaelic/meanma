<?php

declare(strict_types=1);

namespace Tests\Unit;

use InvalidArgumentException;
use models\xmlfilehandler;
use PHPUnit\Framework\TestCase;

final class CorpusXmlInputTest extends TestCase
{
    /** @dataProvider unsafePaths */
    public function testRejectsUnsafePaths(mixed $path): void
    {
        $this->expectException(InvalidArgumentException::class);
        xmlfilehandler::validateRelativePath($path);
    }

    public function unsafePaths(): array
    {
        return [[[]], ['../268.xml'], ['/268.xml'], ['child/../268.xml'], ['child\\268.xml'], ['file:///268.xml'], ["268\0.xml"]];
    }

    public function testWordIdRulesAreSeparateFromTextIdRules(): void
    {
        self::assertSame('_268-2_d123', xmlfilehandler::validateWordId('_268-2_d123'));
        self::assertSame('manuscripts/268-2.xml', xmlfilehandler::validateRelativePath('manuscripts/268-2.xml'));
        $this->expectException(InvalidArgumentException::class);
        xmlfilehandler::validateWordId("_268-2_d123' or @wid='");
    }

    public function testSymlinkOutsideCorpusRootIsRejected(): void
    {
        $root = sys_get_temp_dir() . '/meanma-xml-' . bin2hex(random_bytes(8));
        $outside = $root . '-outside';
        mkdir($root);
        mkdir($outside);
        file_put_contents($outside . '/268.xml', '<text/>');
        symlink($outside, $root . '/nested');
        try {
            $this->expectException(InvalidArgumentException::class);
            new xmlfilehandler('nested/268.xml', $root);
        } finally {
            unlink($root . '/nested');
            unlink($outside . '/268.xml');
            rmdir($outside);
            rmdir($root);
        }
    }
}
