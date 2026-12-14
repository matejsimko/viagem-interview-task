<?php

declare(strict_types=1);

namespace App\Tile;

/**
 * Úprava geometrie pro jednu dlaždici: převod do souřadnic dlaždice, ořez, zjednodušení, zaokrouhlení.
 */
final class TileGeometry
{
    /** Okraj kolem dlaždice v jednotkách dlaždice, aby obrysy na hranách dlaždic nebyly vidět. */
    public const BUFFER = 64;

    private float $scale;

    /**
     * @param array{float, float, float, float} $bounds hranice dlaždice ve Web Mercatoru [minX, minY, maxX, maxY]
     * @param float $tolerance tolerance Douglas-Peuckerova zjednodušení v jednotkách dlaždice
     */
    public function __construct(
        private readonly array $bounds,
        private readonly float $tolerance,
    ) {
        $this->scale = MvtLayer::EXTENT / ($bounds[2] - $bounds[0]);
    }

    /**
     * @param list<int> $ring prstenec v centimetrech Web Mercatoru (viz GeometryCodec)
     * @return list<int>|null prstenec v souřadnicích dlaždice, nebo null, pokud po úpravě zanikl
     */
    public function ring(array $ring): ?array
    {
        $n = count($ring);
        $minX = $this->bounds[0];
        $maxY = $this->bounds[3];
        // centimetry → metry → jednotky dlaždice
        $points = [];
        for ($i = 0; $i < $n; $i += 2) {
            $points[] = ($ring[$i] / 100 - $minX) * $this->scale;
            $points[] = ($maxY - $ring[$i + 1] / 100) * $this->scale;
        }

        $points = self::clip($points, -self::BUFFER, MvtLayer::EXTENT + self::BUFFER);
        if (count($points) < 6) {
            return null;
        }
        if ($this->tolerance > 0 && count($points) > 8) {
            $points = self::simplify($points, $this->tolerance);
        }

        // zaokrouhlení na celé jednotky + odstranění opakovaných bodů
        $out = [];
        $lastX = $lastY = null;
        $m = count($points);
        for ($i = 0; $i < $m; $i += 2) {
            $x = (int) round($points[$i]);
            $y = (int) round($points[$i + 1]);
            if ($x !== $lastX || $y !== $lastY) {
                $out[] = $x;
                $out[] = $y;
                $lastX = $x;
                $lastY = $y;
            }
        }
        // uzavírací bod nepotřebujeme (MVT používá ClosePath)
        $c = count($out);
        if ($c >= 4 && $out[0] === $out[$c - 2] && $out[1] === $out[$c - 1]) {
            array_splice($out, -2);
        }

        return count($out) >= 6 ? $out : null;
    }

    /** @return array{int, int}|null bod v souřadnicích dlaždice, pokud leží uvnitř */
    public function point(float $x, float $y): ?array
    {
        $tx = (int) round(($x - $this->bounds[0]) * $this->scale);
        $ty = (int) round(($this->bounds[3] - $y) * $this->scale);
        if ($tx < 0 || $ty < 0 || $tx >= MvtLayer::EXTENT || $ty >= MvtLayer::EXTENT) {
            return null; // body na okraji patří jen jedné dlaždici, jinak by se popisky zdvojily
        }

        return [$tx, $ty];
    }

    /**
     * Sutherland–Hodgmanův ořez polygonu čtvercem [min, max] × [min, max].
     *
     * @param list<float> $points
     * @return list<float>
     */
    public static function clip(array $points, float $min, float $max): array
    {
        // rychlá cesta: celý prstenec uvnitř
        $inside = true;
        $n = count($points);
        for ($i = 0; $i < $n; $i++) {
            if ($points[$i] < $min || $points[$i] > $max) {
                $inside = false;
                break;
            }
        }
        if ($inside) {
            return $points;
        }

        // 4 hrany: (osa, hranice, zachovat stranu „menší než“?)
        foreach ([[0, $min, false], [0, $max, true], [1, $min, false], [1, $max, true]] as [$axis, $edge, $keepBelow]) {
            $n = count($points);
            if ($n < 6) {
                return [];
            }
            $out = [];
            $px = $points[$n - 2];
            $py = $points[$n - 1];
            $pIn = $keepBelow ? ($axis === 0 ? $px : $py) <= $edge : ($axis === 0 ? $px : $py) >= $edge;
            for ($i = 0; $i < $n; $i += 2) {
                $cx = $points[$i];
                $cy = $points[$i + 1];
                $cv = $axis === 0 ? $cx : $cy;
                $cIn = $keepBelow ? $cv <= $edge : $cv >= $edge;
                if ($cIn !== $pIn) {
                    // průsečík hrany s přímkou ořezu
                    $pv = $axis === 0 ? $px : $py;
                    $t = ($edge - $pv) / ($cv - $pv);
                    if ($axis === 0) {
                        $out[] = $edge;
                        $out[] = $py + $t * ($cy - $py);
                    } else {
                        $out[] = $px + $t * ($cx - $px);
                        $out[] = $edge;
                    }
                }
                if ($cIn) {
                    $out[] = $cx;
                    $out[] = $cy;
                }
                $px = $cx;
                $py = $cy;
                $pIn = $cIn;
            }
            $points = $out;
        }

        return $points;
    }

    /**
     * Douglas–Peucker (iterativně, bez rekurze).
     *
     * @param list<float> $points
     * @return list<float>
     */
    public static function simplify(array $points, float $tolerance): array
    {
        $count = intdiv(count($points), 2);
        $keep = array_fill(0, $count, false);
        $keep[0] = $keep[$count - 1] = true;
        $sqTolerance = $tolerance * $tolerance;
        $stack = [[0, $count - 1]];

        while ($stack !== []) {
            [$first, $last] = array_pop($stack);
            $maxDist = 0.0;
            $index = 0;
            $ax = $points[$first * 2];
            $ay = $points[$first * 2 + 1];
            $dx = $points[$last * 2] - $ax;
            $dy = $points[$last * 2 + 1] - $ay;
            $len = $dx * $dx + $dy * $dy;
            for ($i = $first + 1; $i < $last; $i++) {
                $px = $points[$i * 2] - $ax;
                $py = $points[$i * 2 + 1] - $ay;
                if ($len > 0) {
                    $t = max(0, min(1, ($px * $dx + $py * $dy) / $len));
                    $px -= $t * $dx;
                    $py -= $t * $dy;
                }
                $dist = $px * $px + $py * $py;
                if ($dist > $maxDist) {
                    $maxDist = $dist;
                    $index = $i;
                }
            }
            if ($maxDist > $sqTolerance) {
                $keep[$index] = true;
                $stack[] = [$first, $index];
                $stack[] = [$index, $last];
            }
        }

        $out = [];
        foreach ($keep as $i => $kept) {
            if ($kept) {
                $out[] = $points[$i * 2];
                $out[] = $points[$i * 2 + 1];
            }
        }

        return $out;
    }
}
