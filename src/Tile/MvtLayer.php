<?php

declare(strict_types=1);

namespace App\Tile;

/**
 * Jedna vrstva Mapbox Vector Tile (specifikace 2.1).
 *
 * Geometrie se zadává v souřadnicích dlaždice (0..extent, osa y dolů).
 * https://github.com/mapbox/vector-tile-spec/tree/master/2.1
 */
final class MvtLayer
{
    public const EXTENT = 4096;

    private const TYPE_POINT = 1;
    private const TYPE_POLYGON = 3;

    private const CMD_MOVE_TO = 1;
    private const CMD_LINE_TO = 2;
    private const CMD_CLOSE_PATH = 7;

    /** @var array<string, int> */
    private array $keys = [];
    /** @var array<string, int> */
    private array $values = [];
    private string $features = '';
    private int $count = 0;

    public function __construct(private readonly string $name)
    {
    }

    public function isEmpty(): bool
    {
        return $this->count === 0;
    }

    /**
     * @param list<list<int>> $rings prstence [x0, y0, x1, y1, ...] bez opakovaného posledního bodu;
     *                               první je vnější, ostatní díry (orientace se opraví automaticky)
     * @param array<string, string|int|float|bool|null> $properties
     */
    public function addPolygon(?int $id, array $rings, array $properties): void
    {
        $commands = [];
        $cursor = [0, 0];
        foreach ($rings as $index => $ring) {
            // MVT: vnější prstenec má kladnou plochu (ve směru hodinových ručiček při ose y dolů), díry zápornou.
            $area = self::signedArea($ring);
            if (($index === 0) === ($area < 0)) {
                $ring = self::reverse($ring);
            }
            self::appendRing($commands, $cursor, $ring);
        }
        $this->addFeature($id, self::TYPE_POLYGON, $commands, $properties);
    }

    /** @param array<string, string|int|float|bool|null> $properties */
    public function addPoint(?int $id, int $x, int $y, array $properties): void
    {
        $commands = [self::command(self::CMD_MOVE_TO, 1), Protobuf::zigzag($x), Protobuf::zigzag($y)];
        $this->addFeature($id, self::TYPE_POINT, $commands, $properties);
    }

    public function encode(): string
    {
        $layer = Protobuf::uint(15, 2) . Protobuf::bytes(1, $this->name) . $this->features;
        foreach (array_keys($this->keys) as $key) {
            $layer .= Protobuf::bytes(3, (string) $key);
        }
        foreach (array_keys($this->values) as $encoded) {
            $layer .= Protobuf::bytes(4, substr((string) $encoded, 1)); // první znak je jen typová značka
        }

        return $layer . Protobuf::uint(5, self::EXTENT);
    }

    /**
     * @param list<int> $commands
     * @param array<string, string|int|float|bool|null> $properties
     */
    private function addFeature(?int $id, int $type, array $commands, array $properties): void
    {
        $tags = [];
        foreach ($properties as $key => $value) {
            if ($value === null) {
                continue;
            }
            $tags[] = $this->keys[$key] ??= count($this->keys);
            $encoded = self::encodeValue($value);
            $tags[] = $this->values[$encoded] ??= count($this->values);
        }

        $feature = ($id === null ? '' : Protobuf::uint(1, $id))
            . ($tags === [] ? '' : Protobuf::packed(2, $tags))
            . Protobuf::uint(3, $type)
            . Protobuf::packed(4, $commands);
        $this->features .= Protobuf::bytes(2, $feature);
        $this->count++;
    }

    /**
     * Zapíše uzavřený prstenec jako MoveTo + LineTo… + ClosePath. Souřadnice jsou delta od kurzoru.
     *
     * @param list<int> $commands
     * @param array{int, int} $cursor
     * @param list<int> $ring
     */
    private static function appendRing(array &$commands, array &$cursor, array $ring): void
    {
        $n = count($ring);
        $commands[] = self::command(self::CMD_MOVE_TO, 1);
        $commands[] = Protobuf::zigzag($ring[0] - $cursor[0]);
        $commands[] = Protobuf::zigzag($ring[1] - $cursor[1]);
        $commands[] = self::command(self::CMD_LINE_TO, intdiv($n, 2) - 1);
        for ($i = 2; $i < $n; $i += 2) {
            $commands[] = Protobuf::zigzag($ring[$i] - $ring[$i - 2]);
            $commands[] = Protobuf::zigzag($ring[$i + 1] - $ring[$i - 1]);
        }
        $commands[] = self::command(self::CMD_CLOSE_PATH, 1);
        $cursor = [$ring[$n - 2], $ring[$n - 1]];
    }

    private static function command(int $id, int $count): int
    {
        return ($id & 0x7) | ($count << 3);
    }

    /**
     * Hodnota zakódovaná jako zpráva Value; prefix znaku zajistí, že "1" a 1 nesplynou v jeden klíč.
     */
    private static function encodeValue(string|int|float|bool $value): string
    {
        return match (true) {
            is_bool($value) => 'b' . Protobuf::uint(7, (int) $value),
            is_int($value) && $value >= 0 => 'u' . Protobuf::uint(5, $value),
            is_int($value) => 's' . Protobuf::uint(6, Protobuf::zigzag($value)),
            is_float($value) => 'd' . Protobuf::key(3, Protobuf::FIXED64) . pack('e', $value),
            default => 't' . Protobuf::bytes(1, $value),
        };
    }

    /** @param list<int> $ring */
    private static function signedArea(array $ring): int
    {
        $n = count($ring);
        $sum = 0;
        for ($i = 0; $i < $n; $i += 2) {
            $j = ($i + 2) % $n;
            $sum += $ring[$i] * $ring[$j + 1] - $ring[$j] * $ring[$i + 1];
        }

        return $sum;
    }

    /**
     * @param list<int> $ring
     * @return list<int>
     */
    private static function reverse(array $ring): array
    {
        $out = [];
        for ($i = count($ring) - 2; $i >= 0; $i -= 2) {
            $out[] = $ring[$i];
            $out[] = $ring[$i + 1];
        }

        return $out;
    }
}
