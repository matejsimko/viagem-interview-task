<?php

declare(strict_types=1);

namespace App\Geo;

/**
 * Převod kruhových oblouků z GML (gml:ArcString, gml:Circle) na lomenou čáru.
 *
 * Katastr některé hranice (zaoblené rohy, kruhové stavby) ukládá jako oblouk
 * zadaný třemi body: začátek, bod na oblouku, konec. Webová mapa umí jen úsečky,
 * proto oblouk rozdělíme na krátké úsečky s odchylkou nejvýš MAX_ERROR metrů.
 */
final class Arc
{
    private const MAX_ERROR = 0.02; // 2 cm

    /**
     * @param list<float> $points [x0, y0, x1, y1, ...] – 1 + 2n bodů (n navazujících oblouků)
     * @return list<float>
     */
    public static function densify(array $points): array
    {
        $count = intdiv(count($points), 2);
        if ($count < 3) {
            return $points;
        }
        $out = [$points[0], $points[1]];
        for ($i = 0; $i + 2 < $count; $i += 2) {
            $segment = self::arc(
                $points[$i * 2], $points[$i * 2 + 1],
                $points[$i * 2 + 2], $points[$i * 2 + 3],
                $points[$i * 2 + 4], $points[$i * 2 + 5],
                false,
            );
            // první bod segmentu už ve výstupu je
            array_push($out, ...array_slice($segment, 2));
        }

        return $out;
    }

    /**
     * Celá kružnice zadaná třemi body na obvodu.
     *
     * @param list<float> $points
     * @return list<float> uzavřený prstenec
     */
    public static function circle(array $points): array
    {
        if (count($points) < 6) {
            return $points;
        }

        return self::arc($points[0], $points[1], $points[2], $points[3], $points[4], $points[5], true);
    }

    /** @return list<float> */
    private static function arc(float $x1, float $y1, float $x2, float $y2, float $x3, float $y3, bool $full): array
    {
        // střed kružnice = průsečík os úseček
        $d = 2 * ($x1 * ($y2 - $y3) + $x2 * ($y3 - $y1) + $x3 * ($y1 - $y2));
        if (abs($d) < 1e-9) {
            return [$x1, $y1, $x3, $y3]; // body na přímce → úsečka
        }
        $s1 = $x1 ** 2 + $y1 ** 2;
        $s2 = $x2 ** 2 + $y2 ** 2;
        $s3 = $x3 ** 2 + $y3 ** 2;
        $cx = ($s1 * ($y2 - $y3) + $s2 * ($y3 - $y1) + $s3 * ($y1 - $y2)) / $d;
        $cy = ($s1 * ($x3 - $x2) + $s2 * ($x1 - $x3) + $s3 * ($x2 - $x1)) / $d;
        $r = hypot($x1 - $cx, $y1 - $cy);

        $a1 = atan2($y1 - $cy, $x1 - $cx);
        $a2 = atan2($y2 - $cy, $x2 - $cx);
        $a3 = atan2($y3 - $cy, $x3 - $cx);

        // směr: proti směru hodinových ručiček, pokud prostřední bod leží na cestě a1 → a3 v kladném směru
        $ccw = self::normalize($a2 - $a1) < self::normalize($a3 - $a1);
        if ($full) {
            $sweep = $ccw ? 2 * M_PI : -2 * M_PI;
        } else {
            $sweep = $ccw ? self::normalize($a3 - $a1) : -self::normalize($a1 - $a3);
        }

        // počet úseček z povolené odchylky tětivy od oblouku
        $maxStep = 2 * acos(max(-1.0, min(1.0, 1 - self::MAX_ERROR / max($r, self::MAX_ERROR))));
        $steps = max(2, min(180, (int) ceil(abs($sweep) / max($maxStep, 1e-3))));

        $out = [];
        for ($i = 0; $i <= $steps; $i++) {
            $angle = $a1 + $sweep * $i / $steps;
            $out[] = $cx + $r * cos($angle);
            $out[] = $cy + $r * sin($angle);
        }
        if (!$full) {
            // přesný koncový bod (navazuje na další segment)
            $out[count($out) - 2] = $x3;
            $out[count($out) - 1] = $y3;
        }

        return $out;
    }

    /** Úhel do intervalu [0, 2π). */
    private static function normalize(float $angle): float
    {
        $angle = fmod($angle, 2 * M_PI);

        return $angle < 0 ? $angle + 2 * M_PI : $angle;
    }
}
