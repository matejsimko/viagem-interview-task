<?php

declare(strict_types=1);

namespace App\Repository;

use App\Geo\GeometryCodec;
use App\Geo\WebMercator;
use PDO;

/**
 * Čtení parcel a jejich detailu.
 */
final class ParcelRepository
{
    private const NAHLIZENI_URL = 'https://nahlizenidokn.cuzk.gov.cz/ZobrazObjekt.aspx?typ=parcela&id=';

    public function __construct(
        private readonly PDO $pdo,
        private readonly Codebooks $codebooks,
    ) {
    }

    /** @return array<string, mixed>|null kompletní detail parcely pro boční panel */
    public function detail(int $id): ?array
    {
        $row = $this->row($id);
        if ($row === null) {
            return null;
        }
        $polygons = GeometryCodec::decode($row['geom']);
        [$lon, $lat] = WebMercator::toLonLat((float) $row['label_x'], (float) $row['label_y']);

        return $this->summary($row) + [
            'zemedelska_puda' => $this->codebooks->isAgricultural((int) $row['druh_pozemku']),
            'plati_od' => $row['plati_od'],
            'ochrana' => $this->protections($row['ochrana']),
            'bpej' => $this->bpej($row['bpej']),
            'budovy' => $this->buildings($id),
            'sousede' => $this->neighbours($id, $polygons),
            'bod' => ['lon' => round($lon, 7), 'lat' => round($lat, 7)],
            'bbox' => $this->bboxLonLat($polygons),
            'geometrie' => self::toGeoJson($polygons),
            'odkazy' => [
                'nahlizeni' => self::NAHLIZENI_URL . $id,
                'mapy_cz' => sprintf('https://mapy.com/letecka?x=%.6f&y=%.6f&z=19&source=coor&id=%.6f%%2C%.6f', $lon, $lat, $lon, $lat),
                'google' => sprintf('https://www.google.com/maps/search/?api=1&query=%.6f,%.6f', $lat, $lon),
            ],
        ];
    }

    /**
     * Krátké informace o více parcelách najednou (výkupní seznam, export).
     *
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    public function summaries(array $ids): array
    {
        $rows = $this->rowsByIds($ids);

        return array_map(fn (array $row): array => $this->enrichedSummary($row), $rows);
    }

    /**
     * Geometrie parcel jako GeoJSON FeatureCollection (export výkupního seznamu).
     * Jeden SQL dotaz místo N+1 dotazů.
     *
     * @param list<int> $ids
     * @return array<string, mixed>
     */
    public function featureCollection(array $ids): array
    {
        $features = [];
        foreach ($this->rowsByIds($ids) as $row) {
            $summary = $this->enrichedSummary($row);
            $features[] = [
                'type' => 'Feature',
                'id' => $summary['id'],
                'properties' => [
                    'parcela' => $summary['oznaceni'],
                    'katastralni_uzemi' => $summary['ku']['nazev'],
                    'ku_kod' => $summary['ku']['kod'],
                    'obec' => $summary['obec'],
                    'druh_pozemku' => $summary['druh_pozemku']['nazev'] ?? null,
                    'zpusob_vyuziti' => $summary['zpusob_vyuziti']['nazev'] ?? null,
                    'zemedelska_puda' => $summary['zemedelska_puda'],
                    'vymera_m2' => $summary['vymera'],
                    'vymera_ha' => round($summary['vymera'] / 10000, 4),
                    'bpej' => $summary['bpej_kody'],
                    'ochrana' => $summary['ochrana'],
                    'nahlizeni_do_kn' => $summary['odkazy']['nahlizeni'],
                ],
                'geometry' => self::toGeoJson(GeometryCodec::decode($row['geom'])),
            ];
        }

        return ['type' => 'FeatureCollection', 'features' => $features];
    }

    /**
     * Vyhledání podle parcelního čísla, volitelně omezené na katastrální území.
     *
     * @param list<int>|null $kuKody
     * @return list<array<string, mixed>>
     */
    public function findByNumber(int $kmenove, ?int $pododdeleni, ?bool $stavebni, ?array $kuKody, int $limit = 12): array
    {
        $sql = self::SELECT . ' WHERE p.kmenove_cislo = ?';
        $params = [$kmenove];
        if ($pododdeleni !== null) {
            $sql .= ' AND p.pododdeleni = ?';
            $params[] = $pododdeleni;
        }
        if ($stavebni !== null) {
            $sql .= ' AND p.druh_cislovani = ?';
            $params[] = $stavebni ? 1 : 2;
        }
        if ($kuKody !== null) {
            if ($kuKody === []) {
                return [];
            }
            $sql .= ' AND p.ku_kod IN (' . implode(',', array_map('intval', $kuKody)) . ')';
        }
        // nejdřív přesné shody bez pododdělení, pozemkové před stavebními, větší území dřív
        $sql .= ' ORDER BY (p.pododdeleni IS NOT NULL), p.druh_cislovani DESC, p.pododdeleni, k.nazev LIMIT ' . $limit;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return array_map(function (array $row): array {
            $summary = $this->summary($row);
            [$lon, $lat] = WebMercator::toLonLat((float) $row['label_x'], (float) $row['label_y']);
            $summary['bod'] = ['lon' => round($lon, 7), 'lat' => round($lat, 7)];

            return $summary;
        }, $stmt->fetchAll());
    }

    private const SELECT = <<<'SQL'
        SELECT p.*, k.nazev AS ku_nazev, o.nazev AS obec_nazev
        FROM parcela p
        JOIN ku k ON k.kod = p.ku_kod
        JOIN obec o ON o.kod = k.obec_kod
        SQL;

    /**
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    private function rowsByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(self::SELECT . " WHERE p.id IN ($placeholders)");
        $stmt->execute($ids);
        $byId = [];
        foreach ($stmt->fetchAll() as $row) {
            $byId[(int) $row['id']] = $row;
        }

        // zachovat pořadí, ve kterém uživatel parcely přidával
        $ordered = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $ordered[] = $byId[$id];
            }
        }

        return $ordered;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function enrichedSummary(array $row): array
    {
        $summary = $this->summary($row);
        [$lon, $lat] = WebMercator::toLonLat((float) $row['label_x'], (float) $row['label_y']);
        $summary['zemedelska_puda'] = $this->codebooks->isAgricultural((int) $row['druh_pozemku']);
        $summary['bpej_kody'] = array_column($this->bpej($row['bpej']), 'kod');
        $summary['ochrana'] = array_column($this->protections($row['ochrana']), 'nazev');
        $summary['bod'] = ['lon' => round($lon, 7), 'lat' => round($lat, 7)];
        $summary['odkazy'] = ['nahlizeni' => self::NAHLIZENI_URL . $row['id']];

        return $summary;
    }

    /** @return array<string, mixed>|null */
    private function row(int $id): ?array
    {
        $stmt = $this->pdo->prepare(self::SELECT . ' WHERE p.id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function summary(array $row): array
    {
        $stavebni = (int) $row['druh_cislovani'] === 1;
        $cislo = $row['kmenove_cislo'] . ($row['pododdeleni'] === null ? '' : '/' . $row['pododdeleni']);

        return [
            'id' => (int) $row['id'],
            'cislo' => $cislo,
            'oznaceni' => ($stavebni ? 'st. ' : 'parc. č. ') . $cislo,
            'stavebni' => $stavebni,
            'ku' => ['kod' => (int) $row['ku_kod'], 'nazev' => $row['ku_nazev']],
            'obec' => $row['obec_nazev'],
            'druh_pozemku' => $this->codebooks->item('druh_pozemku', (int) $row['druh_pozemku']),
            'zpusob_vyuziti' => $this->codebooks->item(
                'zpusob_vyuziti',
                $row['zpusob_vyuziti'] === null ? null : (int) $row['zpusob_vyuziti'],
            ),
            'vymera' => (int) $row['vymera'],
        ];
    }

    /** @return list<array{kod: int, nazev: string}> */
    private function protections(?string $codes): array
    {
        if ($codes === null || $codes === '') {
            return [];
        }
        $items = [];
        foreach (array_unique(explode(',', $codes)) as $kod) {
            $item = $this->codebooks->item('ochrana', (int) $kod);
            if ($item !== null) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * BPEJ = bonitovaná půdně ekologická jednotka; pětimístný kód popisuje kvalitu zemědělské půdy
     * a podle něj se stanovuje úřední cena pozemku.
     *
     * @return list<array<string, mixed>>
     */
    private function bpej(?string $json): array
    {
        if ($json === null) {
            return [];
        }
        $parts = json_decode($json, true) ?: [];

        return array_map(static function (array $part): array {
            $kod = str_pad((string) $part['kod'], 5, '0', STR_PAD_LEFT);

            return [
                'kod' => substr($kod, 0, 1) . '.' . substr($kod, 1, 2) . '.' . substr($kod, 3, 2),
                'vymera' => (int) $part['vymera'],
                'klimaticky_region' => (int) $kod[0],
                'hlavni_pudni_jednotka' => (int) substr($kod, 1, 2),
            ];
        }, $parts);
    }

    /** @return list<array<string, mixed>> */
    private function buildings(int $parcelId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM budova WHERE parcela_id = ? ORDER BY kod');
        $stmt->execute([$parcelId]);
        $addresses = $this->pdo->prepare('SELECT text FROM adresa WHERE budova_kod = ? ORDER BY text');

        $result = [];
        foreach ($stmt->fetchAll() as $row) {
            $addresses->execute([$row['kod']]);
            $result[] = [
                'kod' => (int) $row['kod'],
                'typ' => $this->codebooks->name('typ_budovy', $row['typ'] === null ? null : (int) $row['typ']),
                'vyuziti' => $this->codebooks->name('vyuziti_budovy', $row['zpusob_vyuziti'] === null ? null : (int) $row['zpusob_vyuziti']),
                'cisla_domovni' => $row['cisla_domovni'],
                'cast_obce' => $row['cast_obce'],
                'zastavena_plocha' => $row['zastavena_plocha'] === null ? null : (int) $row['zastavena_plocha'],
                'pocet_bytu' => $row['pocet_bytu'] === null ? null : (int) $row['pocet_bytu'],
                'pocet_podlazi' => $row['pocet_podlazi'] === null ? null : (int) $row['pocet_podlazi'],
                'adresy' => $addresses->fetchAll(PDO::FETCH_COLUMN),
            ];
        }

        return $result;
    }

    /**
     * Sousední parcely = parcely, které s danou sdílejí aspoň dva lomové body (tedy hranu).
     * Souřadnice obou parcel pocházejí ze stejného zdroje a stejného převodu, takže se
     * společné body shodují přesně na centimetr – stačí porovnat množiny bodů.
     *
     * @param list<list<list<int>>> $polygons
     * @return list<array<string, mixed>>
     */
    private function neighbours(int $id, array $polygons): array
    {
        $vertices = [];
        foreach ($polygons as $rings) {
            foreach ($rings as $ring) {
                for ($i = 0, $n = count($ring); $i < $n; $i += 2) {
                    $vertices[$ring[$i] . ',' . $ring[$i + 1]] = true;
                }
            }
        }
        [$minX, $minY, $maxX, $maxY] = GeometryCodec::bbox($polygons);
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT p.id, p.geom FROM parcela_rtree r JOIN parcela p ON p.id = r.id
            WHERE r.max_x >= ? AND r.min_x <= ? AND r.max_y >= ? AND r.min_y <= ? AND r.id != ?
            SQL);
        $stmt->execute([$minX / 100 - 0.05, $maxX / 100 + 0.05, $minY / 100 - 0.05, $maxY / 100 + 0.05, $id]);

        $ids = [];
        foreach ($stmt->fetchAll() as $row) {
            $shared = 0;
            foreach (GeometryCodec::decode($row['geom']) as $rings) {
                foreach ($rings as $ring) {
                    for ($i = 0, $n = count($ring); $i < $n && $shared < 2; $i += 2) {
                        if (isset($vertices[$ring[$i] . ',' . $ring[$i + 1]])) {
                            $shared++;
                        }
                    }
                }
            }
            if ($shared >= 2) {
                $ids[] = (int) $row['id'];
            }
        }

        return $this->summaries($ids);
    }

    /**
     * @param list<list<list<int>>> $polygons
     * @return list<float> [západ, jih, východ, sever]
     */
    private function bboxLonLat(array $polygons): array
    {
        [$minX, $minY, $maxX, $maxY] = GeometryCodec::bbox($polygons);
        [$w, $s] = WebMercator::toLonLat($minX / 100, $minY / 100);
        [$e, $n] = WebMercator::toLonLat($maxX / 100, $maxY / 100);

        return [round($w, 7), round($s, 7), round($e, 7), round($n, 7)];
    }

    /**
     * @param list<list<list<int>>> $polygons
     * @return array<string, mixed>
     */
    public static function toGeoJson(array $polygons): array
    {
        $coordinates = [];
        foreach ($polygons as $rings) {
            $polygon = [];
            foreach ($rings as $ring) {
                $points = [];
                for ($i = 0, $n = count($ring); $i < $n; $i += 2) {
                    [$lon, $lat] = WebMercator::toLonLat($ring[$i] / 100, $ring[$i + 1] / 100);
                    $points[] = [round($lon, 7), round($lat, 7)];
                }
                $polygon[] = $points;
            }
            $coordinates[] = $polygon;
        }

        return count($coordinates) === 1
            ? ['type' => 'Polygon', 'coordinates' => $coordinates[0]]
            : ['type' => 'MultiPolygon', 'coordinates' => $coordinates];
    }
}
