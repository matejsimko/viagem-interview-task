<?php

declare(strict_types=1);

namespace App\Geo;

/**
 * Web Mercator (EPSG:3857) – zobrazení, ve kterém pracují webové mapy a dlaždice.
 */
final class WebMercator
{
    public const RADIUS = 6378137.0;
    /** Polovina obvodu světa v metrech Web Mercatoru. */
    public const HALF_WORLD = M_PI * self::RADIUS;

    /** @return array{float, float} */
    public static function fromLonLat(float $lon, float $lat): array
    {
        return [
            deg2rad($lon) * self::RADIUS,
            log(tan(M_PI / 4 + deg2rad($lat) / 2)) * self::RADIUS,
        ];
    }

    /** @return array{float, float} */
    public static function toLonLat(float $x, float $y): array
    {
        return [
            rad2deg($x / self::RADIUS),
            rad2deg(2 * atan(exp($y / self::RADIUS)) - M_PI / 2),
        ];
    }

    /**
     * Hranice dlaždice z/x/y v metrech Web Mercatoru.
     *
     * @return array{float, float, float, float} [minX, minY, maxX, maxY]
     */
    public static function tileBounds(int $z, int $x, int $y): array
    {
        $size = 2 * self::HALF_WORLD / (1 << $z);
        $minX = -self::HALF_WORLD + $x * $size;
        $maxY = self::HALF_WORLD - $y * $size;

        return [$minX, $maxY - $size, $minX + $size, $maxY];
    }

    /** @return array{int, int} dlaždice, ve které leží bod */
    public static function tileFor(float $x, float $y, int $z): array
    {
        $n = 1 << $z;
        $size = 2 * self::HALF_WORLD / $n;

        return [
            (int) max(0, min($n - 1, floor(($x + self::HALF_WORLD) / $size))),
            (int) max(0, min($n - 1, floor((self::HALF_WORLD - $y) / $size))),
        ];
    }
}
