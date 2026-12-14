<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Application;
use App\Config;
use App\Geo\GeometryCodec;
use App\Geo\WebMercator;
use App\Repository\AreaRepository;
use App\Repository\Codebooks;
use App\Repository\ParcelRepository;
use App\Repository\SearchService;
use App\Support\Database;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Integrační testy repozitářů, vyhledávání, statistik a exportů nad izolovanou SQLite databází.
 */
final class RepositoryAndExportTest extends TestCase
{
    private string $tempDir;
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/parcely-jicin-test-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir . '/data', 0777, true);
        $this->pdo = Database::connect($this->tempDir . '/data/parcely.sqlite');
        Database::createSchema($this->pdo);
        $this->seed($this->pdo);
    }

    protected function tearDown(): void
    {
        unset($this->pdo);
        foreach (glob($this->tempDir . '/data/*') ?: [] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        @rmdir($this->tempDir . '/data');
        @rmdir($this->tempDir);
    }

    public function testDetailIncludesNeighboursBpejAndProtections(): void
    {
        $repo = new ParcelRepository($this->pdo, new Codebooks($this->pdo));
        $detail = $repo->detail(1001);

        self::assertNotNull($detail);
        self::assertSame('parc. č. 100/1', $detail['oznaceni']);
        self::assertTrue($detail['zemedelska_puda']);
        self::assertSame('5.54.11', $detail['bpej'][0]['kod']);
        self::assertSame('zemědělský půdní fond', $detail['ochrana'][0]['nazev']);
        // 1002 sdílí hranu (2 vrcholy), 1003 je daleko
        self::assertCount(1, $detail['sousede']);
        self::assertSame(1002, $detail['sousede'][0]['id']);
        self::assertTrue($detail['sousede'][0]['zemedelska_puda']);
    }

    public function testFeatureCollectionPreservesOrderAndIncludesViagemMetadata(): void
    {
        $repo = new ParcelRepository($this->pdo, new Codebooks($this->pdo));
        $fc = $repo->featureCollection([1003, 1001]);

        self::assertSame('FeatureCollection', $fc['type']);
        self::assertCount(2, $fc['features']);
        self::assertSame(1003, $fc['features'][0]['id']);
        self::assertSame(1001, $fc['features'][1]['id']);
        self::assertSame(1.5, $fc['features'][1]['properties']['vymera_ha']);
        self::assertSame(['5.54.11'], $fc['features'][1]['properties']['bpej']);
        self::assertSame(['zemědělský půdní fond'], $fc['features'][1]['properties']['ochrana']);
    }

    public function testSearchFindsParcelsAndFulltextWithoutDiacritics(): void
    {
        $codebooks = new Codebooks($this->pdo);
        $search = new SearchService($this->pdo, new ParcelRepository($this->pdo, $codebooks));

        $byNumber = $search->search('100/1 jicin');
        self::assertCount(1, $byNumber);
        self::assertSame(1001, $byNumber[0]['id']);

        $byBuilding = $search->search('st. 1 jicin');
        self::assertCount(1, $byBuilding);
        self::assertSame(1003, $byBuilding[0]['id']);

        $byArea = $search->search('jicin');
        self::assertNotEmpty($byArea);
        self::assertSame('obec', $byArea[0]['typ']);
    }

    public function testAreaRepositoryComputesDistrictAndLargestAgricultural(): void
    {
        $areas = new AreaRepository($this->pdo, new Codebooks($this->pdo));
        $district = $areas->district();

        self::assertSame(3, $district['pocet_parcel']);
        self::assertSame(24500, $district['vymera_celkem']);
        self::assertSame(23500, $district['vymera_zemedelska']);
        self::assertCount(2, $district['nejvetsi_zemedelske']);
        self::assertSame(1001, $district['nejvetsi_zemedelske'][0]['id']);
    }

    public function testApplicationCsvAndGeoJsonExports(): void
    {
        $app = new Application(new Config($this->tempDir));

        $csv = $app->handle('GET', '/api/export?ids=1001,1002&format=csv');
        self::assertSame(200, $csv->status);
        self::assertStringStartsWith("\xEF\xBB\xBF", $csv->body);
        self::assertStringContainsString('"Výměra (ha)";BPEJ;Ochrana', $csv->body);
        self::assertStringContainsString('5.54.11', $csv->body);
        self::assertStringContainsString('23500;2,3500', $csv->body);

        $geojson = $app->handle('GET', '/api/export?ids=1001&format=geojson');
        self::assertSame(200, $geojson->status);
        $parsed = json_decode($geojson->body, true);
        self::assertSame('FeatureCollection', $parsed['type']);
        self::assertCount(1, $parsed['features']);

        self::assertSame(404, $app->handle('GET', '/api/parcely/999999')->status);
        self::assertSame(400, $app->handle('GET', '/tiles/v1/99/0/0.pbf')->status);
    }

    private function seed(PDO $pdo): void
    {
        [$cx, $cy] = WebMercator::fromLonLat(15.35, 50.437);
        $box = static fn (float $dx, float $dy, float $w, float $h): array => [[
            [
                $cx + $dx, $cy + $dy,
                $cx + $dx + $w, $cy + $dy,
                $cx + $dx + $w, $cy + $dy + $h,
                $cx + $dx, $cy + $dy + $h,
                $cx + $dx, $cy + $dy,
            ],
        ]];

        $pdo->exec("INSERT INTO meta VALUES ('version','test-1'),('data_date','2026-11-30'),('imported_at','2026-12-14T00:00:00Z'),('counts','{\"Parcela\":3,\"Obec\":1,\"KatastralniUzemi\":1}'),('bbox','[1700000,6500000,1720000,6520000]')");
        $pdo->exec("INSERT INTO codebook VALUES ('druh_pozemku',2,'orná půda','a'),('druh_pozemku',8,'trvalý travní porost','a'),('druh_pozemku',13,'zastavěná plocha a nádvoří','n'),('ochrana',1,'zemědělský půdní fond',NULL)");
        $pdo->exec("INSERT INTO obec VALUES (572659, 'Jičín')");

        $kuGeom = GeometryCodec::encode($box(-1000, -1000, 2000, 2000));
        $stmt = $pdo->prepare('INSERT INTO ku VALUES (659347, ?, 572659, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute(['Jičín', $cx, $cy, $kuGeom, $cx - 1000, $cy - 1000, $cx + 1000, $cy + 1000]);

        $insertParcel = $pdo->prepare('INSERT INTO parcela VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $insertRtree = $pdo->prepare('INSERT INTO parcela_rtree VALUES (?,?,?,?,?,?,?)');

        $parcels = [
            // 1001 a 1002 sdílejí hranu (x = 100)
            [1001, 100, 1, 2, 2, 15000, '1', '[{"kod":"55411","vymera":15000}]', $box(0, 0, 100, 150)],
            [1002, 100, 2, 2, 8, 8500, null, null, $box(100, 0, 100, 150)],
            [1003, 1, null, 1, 13, 1000, null, null, $box(500, 500, 40, 25)],
        ];
        foreach ($parcels as [$id, $kmen, $pod, $cisl, $druh, $vymera, $ochrana, $bpej, $poly]) {
            [$minX, $minY, $maxX, $maxY] = GeometryCodec::bbox($poly);
            $insertParcel->execute([
                $id, 659347, $kmen, $pod, $cisl, $druh, null, $vymera, '2026-01-01', $ochrana, $bpej,
                ($minX + $maxX) / 2, ($minY + $maxY) / 2, GeometryCodec::encode($poly),
            ]);
            $insertRtree->execute([$id, $minX, $maxX, $minY, $maxY, $vymera, $vymera]);
        }

        $pdo->exec("INSERT INTO hledani VALUES ('Jičín','obec',572659),('Jičín','ku',659347)");
    }
}
