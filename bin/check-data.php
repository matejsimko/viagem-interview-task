<?php

declare(strict_types=1);

/**
 * Kontrola kvality importu: porovná plochu spočítanou z geometrie s výměrou zapsanou v katastru.
 *
 * Výměra v KN je „úřední“ (zaokrouhlená, u starších parcel i z jiných podkladů), takže drobné rozdíly
 * jsou normální. Velký rozdíl ale prozradí chybu v importu nebo převodu souřadnic
 * (takhle jsem odhalil hranice s kruhovými oblouky, které se zpočátku načítaly jen zčásti).
 *
 *   php bin/check-data.php
 */

use App\Config;
use App\Geo\GeometryCodec;
use App\Geo\WebMercator;
use App\Support\Database;

require dirname(__DIR__) . '/vendor/autoload.php';

$pdo = Database::connect(Config::fromEnvironment()->databasePath(), true);
$stmt = $pdo->query('SELECT id, vymera, label_y, geom FROM parcela');

$buckets = ['< 1 %' => 0, '1–5 %' => 0, '5–20 %' => 0, '> 20 %' => 0];
$worst = [];
$total = 0;
while ($row = $stmt->fetch()) {
    $total++;
    $polygons = GeometryCodec::decode($row['geom']);
    // plocha ve Web Mercatoru je zvětšená o 1/cos²(šířka) – přepočet na skutečné m²
    [, $lat] = WebMercator::toLonLat(0, (float) $row['label_y']);
    $area = GeometryCodec::area($polygons) / 10000 * cos(deg2rad($lat)) ** 2;
    $vymera = max(1, (int) $row['vymera']);
    $diff = abs($area - $vymera) / $vymera;

    $bucket = match (true) {
        $diff < 0.01 => '< 1 %',
        $diff < 0.05 => '1–5 %',
        $diff < 0.20 => '5–20 %',
        default => '> 20 %',
    };
    $buckets[$bucket]++;
    // u drobných parcel (pár m²) hraje roli zaokrouhlení, ty do „nejhorších“ nepočítáme
    if ($vymera >= 100) {
        $worst[$row['id']] = $diff;
    }
}
arsort($worst);

echo "Parcel: $total\nRozdíl plochy z geometrie oproti výměře v KN:\n";
foreach ($buckets as $label => $count) {
    printf("  %-7s %7d  (%.2f %%)\n", $label, $count, $count / $total * 100);
}
echo "Největší odchylky (parcely ≥ 100 m²):\n";
foreach (array_slice($worst, 0, 5, true) as $id => $diff) {
    printf("  %d  %.0f %%  https://nahlizenidokn.cuzk.gov.cz/ZobrazObjekt.aspx?typ=parcela&id=%d\n", $id, $diff * 100, $id);
}
