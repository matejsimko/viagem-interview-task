<?php

declare(strict_types=1);

namespace App\Tests\Geo;

use App\Geo\GeometryCodec;
use PHPUnit\Framework\TestCase;

final class GeometryCodecTest extends TestCase
{
    public function testRoundTripKeepsCentimetres(): void
    {
        $polygons = [
            [[0.0, 0.0, 10.0, 0.0, 10.0, 10.0, 0.0, 10.0, 0.0, 0.0], [2.0, 2.0, 3.0, 2.0, 3.0, 3.0, 2.0, 2.0]],
            [[1708993.63, 6522183.13, 1708994.12, 6522183.13, 1708994.12, 6522184.01, 1708993.63, 6522183.13]],
        ];
        $decoded = GeometryCodec::decode(GeometryCodec::encode($polygons));

        self::assertCount(2, $decoded);
        self::assertCount(2, $decoded[0]);
        self::assertSame([170899363, 652218313], array_slice($decoded[1][0], 0, 2));
    }

    public function testAreaSubtractsHoles(): void
    {
        $square = [0, 0, 10, 0, 10, 10, 0, 10, 0, 0];
        $hole = [2, 2, 4, 2, 4, 4, 2, 4, 2, 2];

        self::assertEqualsWithDelta(96.0, GeometryCodec::area([[$square, $hole]]), 1e-9);
    }

    public function testBboxUsesOuterRing(): void
    {
        self::assertSame([-1.0, -2.0, 3.0, 4.0], GeometryCodec::bbox([[[-1, -2, 3, -2, 3, 4, -1, -2]]]));
    }
}
