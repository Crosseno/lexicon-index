<?php

declare(strict_types=1);

namespace Crosseno\LexiconIndex;

final readonly class BucketLocation
{
    public function __construct(public int $cellCount, public int $localOrdinal) {}
}
