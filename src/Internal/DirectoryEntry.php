<?php

declare(strict_types=1);

namespace Crosseno\LexiconIndex\Internal;

/** @internal */
final readonly class DirectoryEntry
{
    public function __construct(
        public int $cellCount,
        public int $recordCount,
        public int $offset,
        public int $length,
        public string $checksum,
    ) {}
}
