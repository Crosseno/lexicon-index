<?php

declare(strict_types=1);

namespace Crosseno\LexiconIndex;

use Crosseno\LexiconIndex\Exception\InvalidIndex;

final readonly class ReaderLimits
{
    public function __construct(
        public int $maximumFileBytes = 4_000_000_000,
        public int $maximumAnswers = 10_000_000,
        public int $maximumBuckets = 65_535,
        public int $maximumCellCount = 1_024,
        public int $maximumSymbolsPerBucket = 65_535,
        public int $maximumBucketBytes = 1_000_000_000,
        public int $maximumStringBytes = 1_048_576,
    ) {
        foreach (get_object_vars($this) as $value) {
            if ($value < 1) {
                throw new InvalidIndex('Reader limits must be positive.');
            }
        }
    }
}
