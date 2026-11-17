<?php

declare(strict_types=1);

namespace Tests\Unit;

use InvalidArgumentException;
use models\textidentifier;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class TextIdentifierTest extends TestCase
{
    public function testCanonicalIdsAreStringsAndAllowFiftyCharacters(): void
    {
        self::assertSame('268', textidentifier::parse(268));
        self::assertSame('268-2', textidentifier::parse('268-2'));
        $longest = '1-' . str_repeat('9', 48);
        self::assertSame($longest, textidentifier::parse($longest));
    }

    /** @dataProvider invalidIds */
    public function testRejectsMalformedNewIds(mixed $id): void
    {
        $this->expectException(InvalidArgumentException::class);
        textidentifier::parse($id);
    }

    public function invalidIds(): array
    {
        return [
            [''], [null], [[]], [new \stdClass()], [2.0], [true], ['-268'], ['0268'],
            ['268-02'], ['268-0'], ['268-1-2'], ['268-11a'], ['../268'], ['268/2'],
            ['268\\2'], ['268%2F2'], ["268\n"], ['0'], [str_repeat('1', 51)],
        ];
    }

    public function testLegacyCompatibilityPreservesTheOriginalReference(): void
    {
        self::assertSame('192-11a', textidentifier::fromCorpusRef('_192-11a'));
        self::assertSame('192-0', textidentifier::fromCorpusRef('_192-0'));
        self::assertSame('192', textidentifier::legacyChronologyParent('192-11a'));
        self::assertSame('80401', textidentifier::requireNumericMetadataId('80401'));
        self::assertNull(textidentifier::legacyChronologyParent('268-2'));
        self::assertNull(textidentifier::legacyChronologyParent('192-13'));
    }

    public function testChildMetadataIsExplicitlyUnavailableOnIntegerSchema(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(409);
        textidentifier::requireNumericMetadataId('268-2');
    }

    public function testNaturalOrderingIsStableEvenForIdsBeyondPhpIntegerRange(): void
    {
        $ids = ['268-10', '268-2', '10', '268', '9', '268-1', '99999999999999999999', '100000000000000000000'];
        usort($ids, [textidentifier::class, 'compare']);
        self::assertSame(['9', '10', '268', '268-1', '268-2', '268-10', '99999999999999999999', '100000000000000000000'], $ids);
    }
}
