<?php

declare(strict_types=1);

namespace Crosseno\LexiconIndex\Internal;

/** @internal */
final readonly class LoadedBucket
{
    /**
     * @param list<string> $symbols
     * @param list<BucketRecord> $records
     * @param array<int, array<string, BitSet>> $positionMasks
     * @param list<BitSet> $commonMasks
     * @param array<int, array<string, BitSet>> $postings
     */
    public function __construct(
        public int $cellCount,
        public array $symbols,
        public array $records,
        public array $positionMasks,
        public array $commonMasks,
        public array $postings,
    ) {}

    public function all(): BitSet
    {
        return BitSet::full(\count($this->records));
    }

    public function positionMask(int $position, string $symbol): BitSet
    {
        return $this->positionMasks[$position][$symbol] ?? BitSet::empty(\count($this->records));
    }

    public function posting(int $type, string $value): BitSet
    {
        return $this->postings[$type][$value] ?? BitSet::empty(\count($this->records));
    }
}
