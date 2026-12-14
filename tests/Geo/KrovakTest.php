<?php

declare(strict_types=1);

namespace App\Tests\Geo;

use App\Geo\Krovak;
use PHPUnit\Framework\TestCase;

final class KrovakTest extends TestCase
{
    /**
     * Kontrolní příklad z EPSG Guidance Note 7-2 (metoda 9819):
     * jižník 1 050 538,643 m, západník 568 990,997 m → 50°12'32,442" s. š., 16°50'59,179" v. d. (Bessel).
     */
    public function testInverseProjectionMatchesEpsgExample(): void
    {
        [$lat, $lon] = (new Krovak())->toBessel(-568990.997, -1050538.643);

        self::assertEqualsWithDelta(50 + 12 / 60 + 32.442 / 3600, rad2deg($lat), 1e-6);
        self::assertEqualsWithDelta(16 + 50 / 60 + 59.179 / 3600, rad2deg($lon), 1e-6);
    }

    /**
     * Regresní test celého řetězce S-JTSK → WGS84 na definičním bodu parcely st. 1 v k. ú. Jičín (zámek).
     * Polohu jsem ověřil vizuálně proti oficiální katastrální mapě ČÚZK (WMS) a ortofotu – hranice sedí.
     */
    public function testJicinCastleLandsWhereItShould(): void
    {
        [$lon, $lat] = (new Krovak())->toWgs84(-671950.52, -1013181.52);

        self::assertEqualsWithDelta(50.43631, $lat, 0.00003);
        self::assertEqualsWithDelta(15.35215, $lon, 0.00004);
    }
}
