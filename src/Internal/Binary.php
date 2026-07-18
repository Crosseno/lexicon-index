<?php

declare(strict_types=1);

namespace Crosseno\LexiconIndex\Internal;

use Crosseno\LexiconIndex\Exception\InvalidIndex;

/** @internal */
final class Binary
{
    public static function u8(int $value): string
    {
        self::range($value, 0xff);

        return pack('C', $value);
    }

    public static function u16(int $value): string
    {
        self::range($value, 0xffff);

        return pack('v', $value);
    }

    public static function u32(int $value): string
    {
        self::range($value, 0xffffffff);

        return pack('V', $value);
    }

    public static function i32(int $value): string
    {
        if ($value < -2_147_483_648 || $value > 2_147_483_647) {
            throw new InvalidIndex('Signed 32-bit value is out of range.');
        }

        return pack('V', $value & 0xffffffff);
    }

    public static function readU8(string $bytes, int &$offset): int
    {
        return \ord(self::take($bytes, $offset, 1));
    }

    public static function readU16(string $bytes, int &$offset): int
    {
        /** @var array{1: int} $value */
        $value = unpack('v', self::take($bytes, $offset, 2));

        return $value[1];
    }

    public static function readU32(string $bytes, int &$offset): int
    {
        /** @var array{1: int} $value */
        $value = unpack('V', self::take($bytes, $offset, 4));

        return $value[1];
    }

    public static function readI32(string $bytes, int &$offset): int
    {
        $value = self::readU32($bytes, $offset);

        return $value >= 0x80000000 ? $value - 0x100000000 : $value;
    }

    public static function take(string $bytes, int &$offset, int $length): string
    {
        if ($offset < 0 || $length < 0 || $offset > \strlen($bytes) - $length) {
            throw new InvalidIndex('Binary section is truncated or has an out-of-range slice.');
        }
        $value = substr($bytes, $offset, $length);
        $offset += $length;

        return $value;
    }

    public static function checkedAdd(int $left, int $right, int $maximum): int
    {
        if ($left < 0 || $right < 0 || $left > $maximum - $right) {
            throw new InvalidIndex('Binary offset arithmetic overflowed its permitted range.');
        }

        return $left + $right;
    }

    private static function range(int $value, int $maximum): void
    {
        if ($value < 0 || $value > $maximum) {
            throw new InvalidIndex('Unsigned integer is out of range.');
        }
    }
}
