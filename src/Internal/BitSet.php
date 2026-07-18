<?php

declare(strict_types=1);

namespace Crosseno\LexiconIndex\Internal;

use Crosseno\LexiconIndex\Exception\InvalidIndex;

/** @internal String-backed little-bit-endian set; binary operations never cross the package API. */
final readonly class BitSet
{
    private string $bytes;

    private function __construct(public int $size, string $bytes)
    {
        if ($size < 0 || \strlen($bytes) !== self::byteLength($size)) {
            throw new InvalidIndex('Bitset size and storage length disagree.');
        }
        if ($size % 8 !== 0 && $bytes !== '') {
            $unusedMask = (0xff << ($size % 8)) & 0xff;
            if ((\ord($bytes[\strlen($bytes) - 1]) & $unusedMask) !== 0) {
                throw new InvalidIndex('Bitset has non-zero padding bits.');
            }
        }
        $this->bytes = $bytes;
    }

    public static function empty(int $size): self
    {
        return new self($size, str_repeat("\0", self::byteLength($size)));
    }

    public static function full(int $size): self
    {
        $bytes = str_repeat("\xff", self::byteLength($size));
        if ($size % 8 !== 0 && $bytes !== '') {
            $bytes[\strlen($bytes) - 1] = \chr(((1 << ($size % 8)) - 1) & 0xff);
        }

        return new self($size, $bytes);
    }

    /** @param iterable<int> $ordinals */
    public static function fromOrdinals(int $size, iterable $ordinals): self
    {
        $bytes = str_repeat("\0", self::byteLength($size));
        foreach ($ordinals as $ordinal) {
            if ($ordinal < 0 || $ordinal >= $size) {
                throw new InvalidIndex('Bitset ordinal is out of range.');
            }
            $index = intdiv($ordinal, 8);
            $bytes[$index] = \chr((\ord($bytes[$index]) | (1 << ($ordinal % 8))) & 0xff);
        }

        return new self($size, $bytes);
    }

    public static function fromBytes(int $size, string $bytes): self
    {
        return new self($size, $bytes);
    }

    public function intersect(self $other): self
    {
        $this->sameSize($other);

        return new self($this->size, $this->bytes & $other->bytes);
    }

    public function union(self $other): self
    {
        $this->sameSize($other);

        return new self($this->size, $this->bytes | $other->bytes);
    }

    public function without(self $other): self
    {
        $this->sameSize($other);

        return new self($this->size, $this->bytes & ~$other->bytes);
    }

    public function contains(int $ordinal): bool
    {
        if ($ordinal < 0 || $ordinal >= $this->size) {
            return false;
        }

        return (\ord($this->bytes[intdiv($ordinal, 8)]) & (1 << ($ordinal % 8))) !== 0;
    }

    /** @return list<int> */
    public function ordinals(): array
    {
        $result = [];
        for ($ordinal = 0; $ordinal < $this->size; ++$ordinal) {
            if ($this->contains($ordinal)) {
                $result[] = $ordinal;
            }
        }

        return $result;
    }

    public function bytes(): string
    {
        return $this->bytes;
    }

    public static function byteLength(int $size): int
    {
        if ($size < 0) {
            throw new InvalidIndex('Bitset size cannot be negative.');
        }

        return intdiv($size + 7, 8);
    }

    private function sameSize(self $other): void
    {
        if ($this->size !== $other->size) {
            throw new InvalidIndex('Bitset operands have different sizes.');
        }
    }
}
