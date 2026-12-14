<?php

declare(strict_types=1);

namespace App\Tests\Tile;

use App\Tile\MvtLayer;
use App\Tile\Protobuf;
use App\Tile\TileGeometry;
use PHPUnit\Framework\TestCase;

final class MvtLayerTest extends TestCase
{
    public function testVarintAndZigzagFollowProtobufSpec(): void
    {
        self::assertSame("\x01", Protobuf::varint(1));
        self::assertSame("\xAC\x02", Protobuf::varint(300));
        self::assertSame("\x80\x80\x80\x80\x10", Protobuf::varint(1 << 32));
        self::assertSame(1, Protobuf::zigzag(-1));
        self::assertSame(2, Protobuf::zigzag(1));
        self::assertSame(3, Protobuf::zigzag(-2));
    }

    /**
     * Ukázka přímo ze specifikace MVT 2.1 (kap. 4.3.5.1): polygon (3,6) (8,12) (20,34)
     * má geometrii [9, 6, 12, 18, 10, 12, 24, 44, 15].
     */
    public function testPolygonEncodingMatchesSpecExample(): void
    {
        $layer = new MvtLayer('test');
        $layer->addPolygon(1, [[3, 6, 8, 12, 20, 34]], []);
        $encoded = $layer->encode();

        $expected = Protobuf::packed(4, [9, 6, 12, 18, 10, 12, 24, 44, 15]);
        self::assertStringContainsString($expected, $encoded);
    }

    public function testExteriorRingIsReorientedClockwise(): void
    {
        // stejný trojúhelník v opačném pořadí bodů musí dát stejnou orientaci jako příklad ze specifikace
        $layer = new MvtLayer('test');
        $layer->addPolygon(1, [[20, 34, 8, 12, 3, 6]], []);
        $encoded = $layer->encode();

        // po otočení začíná prstenec bodem (3,6)
        self::assertStringContainsString(Protobuf::packed(4, [9, 6, 12, 18, 10, 12, 24, 44, 15]), $encoded);
    }

    public function testClipKeepsInsidePartOfPolygon(): void
    {
        // čtverec 0..20 ořezaný na 0..10 → čtverec 0..10
        $clipped = TileGeometry::clip([0.0, 0.0, 20.0, 0.0, 20.0, 20.0, 0.0, 20.0], 0.0, 10.0);
        $xs = array_filter($clipped, static fn (int $i): bool => $i % 2 === 0, ARRAY_FILTER_USE_KEY);

        self::assertSame(10.0, max($xs));
        self::assertSame(10.0, max(array_values(array_diff_key($clipped, $xs))));
    }

    public function testSimplifyDropsNearlyCollinearPoints(): void
    {
        $line = [0.0, 0.0, 5.0, 0.1, 10.0, 0.0];

        self::assertSame([0.0, 0.0, 10.0, 0.0], TileGeometry::simplify($line, 0.5));
        self::assertCount(6, TileGeometry::simplify($line, 0.05));
    }
}
