<?php

declare(strict_types=1);

namespace App\Tile;

use App\Config;
use App\Geo\GeometryCodec;
use App\Geo\WebMercator;
use PDO;

/**
 * Sestaví jednu vektorovou dlaždici (MVT) z SQLite.
 *
 * Klíč k plynulosti při pohledu na celý okres: při malém zoomu se do dlaždice
 * vůbec nedostanou parcely menší než ~1 pixel (filtr přímo v R*Tree indexu přes plochu)
 * a obrysy se zjednoduší. Od zoomu FULL_DETAIL_ZOOM jsou v dlaždici všechny parcely.
 *
 * Vrstvy:
 *  - parcely          polygony parcel (d = druh pozemku, z = způsob využití, v = výměra, s = stavební parcela)
 *  - parcely_cisla    body s parcelním číslem pro popisky (jen nejvyšší zoom)
 *  - budovy           obrysy stavebních objektů RÚIAN
 *  - ku               hranice katastrálních území
 *  - ku_popisky       názvy katastrálních území
 */
final class TileBuilder
{
    /** Zvýšit při změně obsahu dlaždic – stará cache i URL v prohlížečích tím přestanou platit. */
    public const SCHEMA = 3;
    /**
     * Ladění podle zoomu: [minimální strana parcely v px, tolerance zjednodušení v jednotkách dlaždice].
     * Při zoomu FULL_DETAIL_ZOOM a výš se nevynechává nic.
     */
    private const DETAIL = [
        8 => [4.0, 8.0],
        9 => [3.0, 6.0],
        10 => [2.2, 5.0],
        11 => [2.0, 4.0],
        12 => [2.0, 3.0],
        13 => [1.5, 2.0],
        14 => [1.0, 1.5],
    ];
    private const TILE_PIXELS = 512;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** Verze dlaždic = verze dat + verze formátu dlaždic. */
    public static function version(string $dataVersion): string
    {
        return $dataVersion . '-' . self::SCHEMA;
    }

    public function build(int $z, int $x, int $y): string
    {
        $bounds = WebMercator::tileBounds($z, $x, $y);
        $size = $bounds[2] - $bounds[0];
        $buffer = $size * TileGeometry::BUFFER / MvtLayer::EXTENT;
        $query = [
            'min_x' => $bounds[0] - $buffer,
            'min_y' => $bounds[1] - $buffer,
            'max_x' => $bounds[2] + $buffer,
            'max_y' => $bounds[3] + $buffer,
        ];
        $pixel = $size / self::TILE_PIXELS;
        $fullDetail = $z >= Config::FULL_DETAIL_ZOOM;

        [$minPixels, $tolerance] = $fullDetail ? [0.0, 0.5] : (self::DETAIL[$z] ?? self::DETAIL[8]);
        $parcelGeometry = new TileGeometry($bounds, $tolerance);
        $layers = $this->parcels($parcelGeometry, $query, ($minPixels * $pixel) ** 2, $z);
        if ($z >= 14) {
            $layers[] = $this->buildings($parcelGeometry, $query);
        }
        $kuGeometry = new TileGeometry($bounds, $z >= 13 ? 1.0 : 3.0);
        array_push($layers, ...$this->cadastralAreas($kuGeometry, $query));

        $tile = '';
        foreach ($layers as $layer) {
            if (!$layer->isEmpty()) {
                $tile .= Protobuf::bytes(3, $layer->encode());
            }
        }

        return $tile;
    }

    /**
     * @param array<string, float> $query
     * @return list<MvtLayer>
     */
    private function parcels(TileGeometry $geometry, array $query, float $minArea, int $z): array
    {
        $layer = new MvtLayer('parcely');
        $labels = new MvtLayer('parcely_cisla');
        $withLabels = $z >= Config::MAX_TILE_ZOOM;

        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT p.id, p.druh_pozemku, p.zpusob_vyuziti, p.vymera, p.druh_cislovani,
                   p.kmenove_cislo, p.pododdeleni, p.label_x, p.label_y, p.geom
            FROM parcela_rtree r
            JOIN parcela p ON p.id = r.id
            WHERE r.max_x >= :min_x AND r.min_x <= :max_x
              AND r.max_y >= :min_y AND r.min_y <= :max_y
              AND r.max_area >= :min_area
            SQL);
        $stmt->execute($query + ['min_area' => $minArea]);

        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $rings = $this->rings($geometry, $row['geom']);
            if ($rings === []) {
                continue;
            }
            $stavebni = (int) $row['druh_cislovani'] === 1;
            $cislo = ($stavebni ? 'st. ' : '') . $row['kmenove_cislo']
                . ($row['pododdeleni'] === null ? '' : '/' . $row['pododdeleni']);
            $layer->addPolygon((int) $row['id'], $rings, [
                'd' => (int) $row['druh_pozemku'],
                'z' => $row['zpusob_vyuziti'] === null ? null : (int) $row['zpusob_vyuziti'],
                'v' => (int) $row['vymera'],
                's' => $stavebni ? 1 : 0,
                // číslo parcely pro tooltip – při malém zoomu by jen zvětšovalo dlaždice
                'c' => $z >= Config::FULL_DETAIL_ZOOM ? $cislo : null,
            ]);

            if ($withLabels) {
                $point = $geometry->point((float) $row['label_x'], (float) $row['label_y']);
                if ($point !== null) {
                    $labels->addPoint((int) $row['id'], $point[0], $point[1], ['c' => $cislo, 's' => $stavebni ? 1 : 0]);
                }
            }
        }

        return [$layer, $labels];
    }

    /** @param array<string, float> $query */
    private function buildings(TileGeometry $geometry, array $query): MvtLayer
    {
        $layer = new MvtLayer('budovy');
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT b.kod, b.typ, b.zpusob_vyuziti, b.geom
            FROM budova_rtree r
            JOIN budova b ON b.kod = r.id
            WHERE r.max_x >= :min_x AND r.min_x <= :max_x
              AND r.max_y >= :min_y AND r.min_y <= :max_y
            SQL);
        $stmt->execute($query);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $rings = $this->rings($geometry, $row['geom']);
            if ($rings !== []) {
                $layer->addPolygon((int) $row['kod'], $rings, [
                    't' => $row['typ'] === null ? null : (int) $row['typ'],
                    'u' => $row['zpusob_vyuziti'] === null ? null : (int) $row['zpusob_vyuziti'],
                ]);
            }
        }

        return $layer;
    }

    /**
     * @param array<string, float> $query
     * @return list<MvtLayer>
     */
    private function cadastralAreas(TileGeometry $geometry, array $query): array
    {
        $areas = new MvtLayer('ku');
        $labels = new MvtLayer('ku_popisky');
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT k.kod, k.nazev, k.label_x, k.label_y, k.geom, o.nazev AS obec
            FROM ku k JOIN obec o ON o.kod = k.obec_kod
            WHERE k.max_x >= :min_x AND k.min_x <= :max_x
              AND k.max_y >= :min_y AND k.min_y <= :max_y
            SQL);
        $stmt->execute($query);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $properties = ['kod' => (int) $row['kod'], 'n' => (string) $row['nazev']];
            foreach (GeometryCodec::decode($row['geom']) as $polygon) {
                $rings = $this->ringsOf($geometry, $polygon);
                if ($rings !== []) {
                    $areas->addPolygon((int) $row['kod'], $rings, $properties);
                }
            }
            $point = $geometry->point((float) $row['label_x'], (float) $row['label_y']);
            if ($point !== null) {
                $labels->addPoint((int) $row['kod'], $point[0], $point[1], $properties + ['o' => (string) $row['obec']]);
            }
        }

        return [$areas, $labels];
    }

    /** @return list<list<int>> prstence prvního polygonu (parcela je vždy jeden polygon) */
    private function rings(TileGeometry $geometry, string $blob): array
    {
        $polygons = GeometryCodec::decode($blob);

        return $polygons === [] ? [] : $this->ringsOf($geometry, $polygons[0]);
    }

    /**
     * @param list<list<int>> $polygon
     * @return list<list<int>>
     */
    private function ringsOf(TileGeometry $geometry, array $polygon): array
    {
        $rings = [];
        foreach ($polygon as $index => $ring) {
            $clipped = $geometry->ring($ring);
            if ($clipped === null) {
                if ($index === 0) {
                    return []; // bez vnějšího prstence nemá smysl pokračovat
                }
                continue;
            }
            $rings[] = $clipped;
        }

        return $rings;
    }
}
