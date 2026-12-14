<?php

declare(strict_types=1);

namespace App\Tests\Geo;

use App\Geo\Arc;
use App\Geo\GeometryCodec;
use PHPUnit\Framework\TestCase;

final class ArcTest extends TestCase
{
    public function testHalfCircleKeepsEndpointsAndRadius(): void
    {
        // půlkružnice o poloměru 10 kolem počátku: (10,0) → (0,10) → (-10,0)
        $points = Arc::densify([10.0, 0.0, 0.0, 10.0, -10.0, 0.0]);

        self::assertSame([10.0, 0.0], array_slice($points, 0, 2));
        self::assertSame([-10.0, 0.0], array_slice($points, -2));
        for ($i = 0; $i < count($points); $i += 2) {
            self::assertEqualsWithDelta(10.0, hypot($points[$i], $points[$i + 1]), 1e-9);
            self::assertGreaterThanOrEqual(-1e-9, $points[$i + 1], 'oblouk vede přes kladnou osu y');
        }
    }

    public function testArcDirectionFollowsMiddlePoint(): void
    {
        // stejné krajní body, prostřední bod dole → oblouk musí vést přes zápornou osu y
        $points = Arc::densify([10.0, 0.0, 0.0, -10.0, -10.0, 0.0]);
        for ($i = 2; $i < count($points) - 2; $i += 2) {
            self::assertLessThan(0, $points[$i + 1]);
        }
    }

    public function testFullCircleHasCorrectArea(): void
    {
        $ring = Arc::circle([5.0, 0.0, 0.0, 5.0, -5.0, 0.0]);

        // vepsaný mnohoúhelník je o něco menší než kruh; odchylka tětivy max. 2 cm → chyba plochy pod 1 %
        self::assertEqualsWithDelta(M_PI * 25, abs(GeometryCodec::signedArea($ring)), M_PI * 25 * 0.01);
    }

    public function testCollinearPointsBecomeLine(): void
    {
        self::assertSame([0.0, 0.0, 2.0, 2.0], Arc::densify([0.0, 0.0, 1.0, 1.0, 2.0, 2.0]));
    }
}
