<?php

declare(strict_types=1);

namespace App\Tile;

/**
 * Nejnutnější kus Protocol Buffers pro zápis Mapbox Vector Tile.
 * (Celá knihovna protobuf by byla zbytečná – potřebujeme jen varinty a délkou prefixované zprávy.)
 */
final class Protobuf
{
    public const VARINT = 0;
    public const FIXED64 = 1;
    public const LENGTH_DELIMITED = 2;

    public static function varint(int $value): string
    {
        $out = '';
        // PHP int je 64bitový se znaménkem; záporné hodnoty sem nepouštíme (zigzag je převede)
        while ($value > 0x7F || $value < 0) {
            $out .= chr(($value & 0x7F) | 0x80);
            $value = ($value >> 7) & 0x01FFFFFFFFFFFFFF;
        }

        return $out . chr($value);
    }

    public static function zigzag(int $value): int
    {
        return ($value << 1) ^ ($value >> 63);
    }

    public static function key(int $field, int $wireType): string
    {
        return self::varint(($field << 3) | $wireType);
    }

    public static function bytes(int $field, string $payload): string
    {
        return self::key($field, self::LENGTH_DELIMITED) . self::varint(strlen($payload)) . $payload;
    }

    public static function uint(int $field, int $value): string
    {
        return self::key($field, self::VARINT) . self::varint($value);
    }

    /** @param list<int> $values */
    public static function packed(int $field, array $values): string
    {
        $payload = '';
        foreach ($values as $value) {
            $payload .= self::varint($value);
        }

        return self::bytes($field, $payload);
    }
}
