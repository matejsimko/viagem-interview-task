<?php

declare(strict_types=1);

namespace App\Geo;

/**
 * Kompaktní binární uložení (multi)polygonů do SQLite.
 *
 * Souřadnice jsou ve Web Mercatoru zaokrouhlené na centimetry a uložené jako int32:
 *   [počet polygonů, (počet prstenců, (počet bodů, x0, y0, x1, y1, ...)...)...]
 * Oproti WKT/GeoJSON je to zhruba 4× menší a unpack() je velmi rychlé,
 * což se projeví při generování dlaždic.
 */
final class GeometryCodec
{
    public const SCALE = 100;

    /**
     * @param list<list<list<float>>> $polygons polygony → prstence → [x0, y0, x1, y1, ...] v metrech
     */
    public static function encode(array $polygons): string
    {
        $ints = [count($polygons)];
        foreach ($polygons as $rings) {
            $ints[] = count($rings);
            foreach ($rings as $ring) {
                $ints[] = intdiv(count($ring), 2);
                foreach ($ring as $value) {
                    $ints[] = (int) round($value * self::SCALE);
                }
            }
        }

        return pack('l*', ...$ints);
    }

    /**
     * @return list<list<list<int>>> polygony → prstence → [x0, y0, ...] v centimetrech
     */
    public static function decode(string $blob): array
    {
        $ints = array_values(unpack('l*', $blob) ?: []);
        $i = 0;
        $polygons = [];
        $polygonCount = $ints[$i++];
        for ($p = 0; $p < $polygonCount; $p++) {
            $rings = [];
            $ringCount = $ints[$i++];
            for ($r = 0; $r < $ringCount; $r++) {
                $points = $ints[$i++];
                $rings[] = array_slice($ints, $i, $points * 2);
                $i += $points * 2;
            }
            $polygons[] = $rings;
        }

        return $polygons;
    }

    /**
     * Plocha (vnější prstenec mínus díry) v jednotkách souřadnic na druhou.
     *
     * @param list<list<list<float|int>>> $polygons
     */
    public static function area(array $polygons): float
    {
        $total = 0.0;
        foreach ($polygons as $rings) {
            foreach ($rings as $index => $ring) {
                $a = abs(self::signedArea($ring));
                $total += $index === 0 ? $a : -$a;
            }
        }

        return $total;
    }

    /**
     * Shoelace (surveyor's) formula.
     *
     * @param list<float|int> $ring
     */
    public static function signedArea(array $ring): float
    {
        $n = count($ring);
        $sum = 0.0;
        for ($i = 0; $i < $n - 2; $i += 2) {
            $sum += $ring[$i] * $ring[$i + 3] - $ring[$i + 2] * $ring[$i + 1];
        }
        // uzavření prstence (pokud poslední bod není totožný s prvním)
        $sum += $ring[$n - 2] * $ring[1] - $ring[0] * $ring[$n - 1];

        return $sum / 2;
    }

    /**
     * @param list<list<list<float|int>>> $polygons
     * @return array{float, float, float, float} [minX, minY, maxX, maxY]
     */
    public static function bbox(array $polygons): array
    {
        $minX = $minY = INF;
        $maxX = $maxY = -INF;
        foreach ($polygons as $rings) {
            $ring = $rings[0]; // díry leží uvnitř vnějšího prstence
            $n = count($ring);
            for ($i = 0; $i < $n; $i += 2) {
                $minX = min($minX, $ring[$i]);
                $maxX = max($maxX, $ring[$i]);
                $minY = min($minY, $ring[$i + 1]);
                $maxY = max($maxY, $ring[$i + 1]);
            }
        }

        return [(float) $minX, (float) $minY, (float) $maxX, (float) $maxY];
    }
}
