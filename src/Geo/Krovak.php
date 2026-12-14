<?php

declare(strict_types=1);

namespace App\Geo;

/**
 * Převod souřadnic S-JTSK (EPSG:5514, Křovákovo zobrazení) na WGS84 (EPSG:4326).
 *
 * Postup:
 *  1. inverzní Křovákovo zobrazení → zeměpisné souřadnice na Besselově elipsoidu
 *     (vzorce podle EPSG Guidance Note 7-2, metoda 9819),
 *  2. Bessel → kartézské XYZ → 7prvková Helmertova transformace → XYZ WGS84,
 *  3. XYZ → zeměpisné souřadnice na elipsoidu WGS84.
 *
 * Přesnost s globálními parametry Helmertovy transformace je cca 1 m, což pro
 * zobrazení parcel na webové mapě stačí (podkladová mapa sama má podobnou přesnost).
 * Bez externí závislosti (GDAL/PROJ) – aplikaci tak jde spustit jen s PHP.
 */
final class Krovak
{
    // Besselův elipsoid
    private const BESSEL_A = 6377397.155;
    private const BESSEL_E2 = 0.006674372230614;

    // WGS84
    private const WGS_A = 6378137.0;
    private const WGS_E2 = 0.00669437999014;

    // Parametry Křovákova zobrazení
    private const PHI_C = 49.5;                    // 49°30' – zeměpisná šířka středu zobrazení
    private const LAMBDA_0 = 24.833333333333332;   // 24°50' v. d. od Greenwiche (42°30' od Ferra)
    private const ALPHA_C = 30.288139752777777;    // 30°17'17.30311" – azimut osy kužele
    private const PHI_P = 78.5;                    // 78°30' – šířka základní rovnoběžky
    private const K_P = 0.9999;

    // Helmertova transformace S-JTSK → WGS84 (position vector, stejné jako +towgs84 v PROJ)
    private const TX = 570.8;
    private const TY = 85.7;
    private const TZ = 462.8;
    private const RX = 4.998;   // úhlové vteřiny
    private const RY = 1.587;
    private const RZ = 5.261;
    private const DS = 3.56;    // ppm

    private float $e;
    private float $b;
    private float $t0;
    private float $n;
    private float $r0;
    private float $sinAlpha;
    private float $cosAlpha;
    private float $rx;
    private float $ry;
    private float $rz;
    private float $scale;

    public function __construct()
    {
        $e2 = self::BESSEL_E2;
        $this->e = sqrt($e2);
        $phiC = deg2rad(self::PHI_C);
        $phiP = deg2rad(self::PHI_P);
        $alphaC = deg2rad(self::ALPHA_C);

        $sinPhiC = sin($phiC);
        $a = self::BESSEL_A * sqrt(1 - $e2) / (1 - $e2 * $sinPhiC ** 2);
        $this->b = sqrt(1 + $e2 * cos($phiC) ** 4 / (1 - $e2));
        $gamma0 = asin($sinPhiC / $this->b);
        $this->t0 = tan(M_PI / 4 + $gamma0 / 2)
            * (((1 + $this->e * $sinPhiC) / (1 - $this->e * $sinPhiC)) ** ($this->e * $this->b / 2))
            / (tan(M_PI / 4 + $phiC / 2) ** $this->b);
        $this->n = sin($phiP);
        $this->r0 = self::K_P * $a / tan($phiP);
        $this->sinAlpha = sin($alphaC);
        $this->cosAlpha = cos($alphaC);

        $arcsec = M_PI / (180 * 3600);
        $this->rx = self::RX * $arcsec;
        $this->ry = self::RY * $arcsec;
        $this->rz = self::RZ * $arcsec;
        $this->scale = 1 + self::DS * 1e-6;
    }

    /**
     * EPSG:5514 (východ, sever – obě záporné, jak jsou ve VFR) → [zeměpisná délka, šířka] WGS84 ve stupních.
     *
     * @return array{float, float}
     */
    public function toWgs84(float $east, float $north): array
    {
        [$lat, $lon] = $this->toBessel($east, $north);

        return $this->besselToWgs84($lat, $lon);
    }

    /**
     * Inverzní Křovákovo zobrazení → [šířka, délka] v radiánech na Besselově elipsoidu.
     *
     * @return array{float, float}
     */
    public function toBessel(float $east, float $north): array
    {
        // EPSG:5514 je „Křovák East North“: X_krovak (jižník) = -north, Y_krovak (západník) = -east
        $southing = -$north;
        $westing = -$east;

        $r = sqrt($southing ** 2 + $westing ** 2);
        $theta = atan2($westing, $southing);
        $d = $theta / $this->n;
        $t = 2 * (atan((($this->r0 / $r) ** (1 / $this->n)) * tan(M_PI / 4 + deg2rad(self::PHI_P) / 2)) - M_PI / 4);
        $u = asin($this->cosAlpha * sin($t) - $this->sinAlpha * cos($t) * cos($d));
        $v = asin(cos($t) * sin($d) / cos($u));

        // Zeměpisná šířka iteračně (konverguje za 3–4 kroky)
        $phi = $u;
        $k = $this->t0 ** (-1 / $this->b) * tan($u / 2 + M_PI / 4) ** (1 / $this->b);
        for ($i = 0; $i < 10; $i++) {
            $sinPhi = $this->e * sin($phi);
            $next = 2 * (atan($k * ((1 + $sinPhi) / (1 - $sinPhi)) ** ($this->e / 2)) - M_PI / 4);
            if (abs($next - $phi) < 1e-12) {
                $phi = $next;
                break;
            }
            $phi = $next;
        }
        $lambda = deg2rad(self::LAMBDA_0) - $v / $this->b;

        return [$phi, $lambda];
    }

    /** @return array{float, float} [délka, šířka] ve stupních */
    private function besselToWgs84(float $lat, float $lon): array
    {
        // Bessel → XYZ (výšku zanedbáváme, na polohu má vliv v řádu cm)
        $sinLat = sin($lat);
        $nRad = self::BESSEL_A / sqrt(1 - self::BESSEL_E2 * $sinLat ** 2);
        $x = $nRad * cos($lat) * cos($lon);
        $y = $nRad * cos($lat) * sin($lon);
        $z = $nRad * (1 - self::BESSEL_E2) * $sinLat;

        // Helmert (position vector)
        $x2 = self::TX + $this->scale * ($x - $this->rz * $y + $this->ry * $z);
        $y2 = self::TY + $this->scale * ($this->rz * $x + $y - $this->rx * $z);
        $z2 = self::TZ + $this->scale * (-$this->ry * $x + $this->rx * $y + $z);

        // XYZ → WGS84 (iterace přes šířku)
        $p = sqrt($x2 ** 2 + $y2 ** 2);
        $lon2 = atan2($y2, $x2);
        $lat2 = atan2($z2, $p * (1 - self::WGS_E2));
        for ($i = 0; $i < 5; $i++) {
            $nW = self::WGS_A / sqrt(1 - self::WGS_E2 * sin($lat2) ** 2);
            $h = $p / cos($lat2) - $nW;
            $lat2 = atan2($z2, $p * (1 - self::WGS_E2 * $nW / ($nW + $h)));
        }

        return [rad2deg($lon2), rad2deg($lat2)];
    }
}
