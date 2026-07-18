<?php

declare(strict_types=1);

namespace Crosseno\LexiconIndex\Internal;

/** @internal */
final class StringPoolBuilder
{
    /** @var array<string, true> */
    private array $values = [];

    /** @var array<string, int> */
    private array $offsets = [];

    public function add(string $value): void
    {
        $this->values[$value] = true;
    }

    public function build(): string
    {
        $values = array_keys($this->values);
        sort($values, SORT_STRING);
        $bytes = '';
        foreach ($values as $value) {
            $this->offsets[$value] = \strlen($bytes);
            $bytes .= Binary::u32(\strlen($value)) . $value;
        }

        return $bytes;
    }

    public function offset(string $value): int
    {
        return $this->offsets[$value] ?? throw new \LogicException('String pool must be built before retrieving offsets.');
    }
}
