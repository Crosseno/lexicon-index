<?php

declare(strict_types=1);

namespace Crosseno\LexiconIndex\Tests\Unit;

use Crosseno\LexiconIndex\Exception\InvalidIndex;
use Crosseno\LexiconIndex\Internal\BitSet;
use PHPUnit\Framework\TestCase;

final class BitSetTest extends TestCase
{
    public function testSetOperationsPreserveDenseOrdinals(): void
    {
        $left = BitSet::fromOrdinals(11, [0, 2, 8, 10]);
        $right = BitSet::fromOrdinals(11, [1, 2, 8]);

        self::assertSame([2, 8], $left->intersect($right)->ordinals());
        self::assertSame([0, 1, 2, 8, 10], $left->union($right)->ordinals());
        self::assertSame([0, 10], $left->without($right)->ordinals());
    }

    public function testNonZeroPaddingBitsAreRejected(): void
    {
        $this->expectException(InvalidIndex::class);
        BitSet::fromBytes(1, "\x80");
    }
}
