<?php

declare(strict_types=1);

namespace App;

use App\Http\Response;
use App\Http\Router;
use App\Repository\AreaRepository;
use App\Repository\Codebooks;
use App\Repository\ParcelRepository;
use App\Repository\SearchService;
use App\Support\Database;
use App\Tile\TileBuilder;
use App\Tile\TileCache;
use PDO;
use Throwable;

/**
 * Sestavení aplikace: závislosti + routy HTTP API.
 *
 *   GET /tiles/{verze}/{z}/{x}/{y}.pbf    vektorová dlaždice (MVT, gzip)
 *   GET /api/meta                         verze dat, rozsah, číselníky
 *   GET /api/parcely/{id}                 detail parcely
 *   GET /api/parcely?ids=1,2,3            souhrn více parcel (výkupní seznam)
 *   GET /api/export?ids=…&format=csv|geojson
 *   GET /api/hledat?q=…                   vyhledávání
 *   GET /api/ku                           seznam katastrálních území
 *   GET /api/ku/{kod}                     statistiky katastrálního území
 *   GET /api/okres                        statistiky celého okresu
 */
final class Application
{
    private const MAX_IDS = 500;

    private PDO $pdo;
    /** @var array<string, string> */
    private array $meta;

    public function __construct(private readonly Config $config)
    {
        $this->pdo = Database::connect($config->databasePath(), true);
        $this->meta = $this->pdo->query('SELECT key, value FROM meta')->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    public function handle(string $method, string $uri): Response
    {
        $path = (string) parse_url($uri, PHP_URL_PATH);
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);

        try {
            return $this->router()->dispatch($method, $path, $query);
        } catch (Throwable $e) {
            error_log((string) $e);

            return Response::error('Interní chyba serveru', 500);
        }
    }

    private function router(): Router
    {
        $codebooks = new Codebooks($this->pdo);
        $parcels = new ParcelRepository($this->pdo, $codebooks);
        $areas = new AreaRepository($this->pdo, $codebooks);
        $router = new Router();

        $router->get('/tiles/{version}/{z}/{x}/{y}.pbf', fn (array $p) => $this->tile($p));

        $router->get('/api/meta', fn () => Response::json($this->metaPayload($codebooks), maxAge: 300));

        $router->get('/api/parcely/{id}', function (array $p) use ($parcels): Response {
            $detail = ctype_digit($p['id']) ? $parcels->detail((int) $p['id']) : null;

            return $detail === null ? Response::error('Parcela nenalezena', 404) : Response::json($detail, maxAge: 3600);
        });

        $router->get('/api/parcely', fn (array $p, array $q) => Response::json($parcels->summaries($this->ids($q))));

        $router->get('/api/export', fn (array $p, array $q) => $this->export($parcels, $this->ids($q), (string) ($q['format'] ?? 'csv')));

        $router->get('/api/hledat', fn (array $p, array $q) => Response::json(
            (new SearchService($this->pdo, $parcels))->search(is_string($q['q'] ?? null) ? $q['q'] : ''),
        ));

        $router->get('/api/ku', fn () => Response::json($areas->list(), maxAge: 3600));

        $router->get('/api/ku/{kod}', function (array $p) use ($areas): Response {
            $detail = ctype_digit($p['kod']) ? $areas->detail((int) $p['kod']) : null;

            return $detail === null ? Response::error('Katastrální území nenalezeno', 404) : Response::json($detail, maxAge: 3600);
        });

        $router->get('/api/okres', fn () => Response::json($areas->district(), maxAge: 3600));

        return $router;
    }

    /** @param array<string, string> $p */
    private function tile(array $p): Response
    {
        foreach (['z', 'x', 'y'] as $key) {
            if (!ctype_digit($p[$key])) {
                return Response::error('Neplatná dlaždice', 400);
            }
        }
        [$z, $x, $y] = [(int) $p['z'], (int) $p['x'], (int) $p['y']];
        if ($z > Config::MAX_TILE_ZOOM || $x >= (1 << $z) || $y >= (1 << $z)) {
            return Response::error('Neplatná dlaždice', 400);
        }

        $version = TileBuilder::version($this->meta['version']);
        $cache = new TileCache($this->config->tileCacheDir(), $version, new TileBuilder($this->pdo));
        // Starou verzi v URL obsloužíme taky, jen ji necachujeme navždy.
        $immutable = $p['version'] === $version;

        return new Response($cache->get($z, $x, $y), 200, [
            'Content-Type' => 'application/vnd.mapbox-vector-tile',
            'Content-Encoding' => 'gzip',
            'Cache-Control' => $immutable ? 'public, max-age=31536000, immutable' : 'no-cache',
        ]);
    }

    /** @return array<string, mixed> */
    private function metaPayload(Codebooks $codebooks): array
    {
        $bbox = json_decode($this->meta['bbox'], true);
        [$w, $s] = Geo\WebMercator::toLonLat($bbox[0], $bbox[1]);
        [$e, $n] = Geo\WebMercator::toLonLat($bbox[2], $bbox[3]);

        return [
            'verze' => $this->meta['version'],
            'datum_dat' => $this->meta['data_date'],
            'importovano' => $this->meta['imported_at'],
            'pocty' => json_decode($this->meta['counts'], true),
            'bbox' => [round($w, 6), round($s, 6), round($e, 6), round($n, 6)],
            'dlazdice' => [
                'url' => '/tiles/' . TileBuilder::version($this->meta['version']) . '/{z}/{x}/{y}.pbf',
                'minzoom' => 8,
                'maxzoom' => Config::MAX_TILE_ZOOM,
            ],
            'ciselniky' => [
                'druh_pozemku' => $codebooks->list('druh_pozemku'),
                'zpusob_vyuziti' => $codebooks->list('zpusob_vyuziti'),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $query
     * @return list<int>
     */
    private function ids(array $query): array
    {
        $raw = is_string($query['ids'] ?? null) ? $query['ids'] : '';
        $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', $raw)))));

        return array_slice($ids, 0, self::MAX_IDS);
    }

    /** @param list<int> $ids */
    private function export(ParcelRepository $parcels, array $ids, string $format): Response
    {
        $date = date('Y-m-d');
        if ($format === 'geojson') {
            $body = json_encode($parcels->featureCollection($ids), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

            return new Response($body, 200, [
                'Content-Type' => 'application/geo+json; charset=utf-8',
                'Content-Disposition' => "attachment; filename=\"vykupni-seznam-$date.geojson\"",
            ]);
        }

        // CSV pro český Excel: středník jako oddělovač a BOM, aby se správně zobrazila diakritika
        $out = fopen('php://temp', 'r+');
        assert($out !== false);
        fwrite($out, "\xEF\xBB\xBF");
        $columns = [
            'Parcela', 'Katastrální území', 'Kód k. ú.', 'Obec', 'Druh pozemku', 'Způsob využití',
            'Zemědělská půda', 'Výměra (m²)', 'Výměra (ha)', 'BPEJ', 'Ochrana', 'GPS (lat, lon)', 'Nahlížení do KN',
        ];
        fputcsv($out, $columns, ';', '"', '');
        $total = 0;
        foreach ($parcels->summaries($ids) as $p) {
            $total += $p['vymera'];
            fputcsv($out, [
                self::csvCell((string) $p['oznaceni']),
                self::csvCell((string) $p['ku']['nazev']),
                $p['ku']['kod'],
                self::csvCell((string) $p['obec']),
                self::csvCell((string) ($p['druh_pozemku']['nazev'] ?? '')),
                self::csvCell((string) ($p['zpusob_vyuziti']['nazev'] ?? '')),
                $p['zemedelska_puda'] ? 'Ano' : 'Ne',
                $p['vymera'],
                number_format($p['vymera'] / 10000, 4, ',', ''),
                implode(', ', $p['bpej_kody']),
                self::csvCell(implode(', ', $p['ochrana'])),
                sprintf('%.6f, %.6f', $p['bod']['lat'], $p['bod']['lon']),
                $p['odkazy']['nahlizeni'],
            ], ';', '"', '');
        }
        fputcsv($out, [
            'Celkem', '', '', '', '', '', '',
            $total, number_format($total / 10000, 4, ',', ''), '', '', '', '',
        ], ';', '"', '');
        rewind($out);

        return new Response((string) stream_get_contents($out), 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => "attachment; filename=\"vykupni-seznam-$date.csv\"",
        ]);
    }

    /** Ochrana proti CSV formula injection v Excelu (buňky začínající =, +, -, @). */
    private static function csvCell(string $value): string
    {
        return $value !== '' && str_contains("=+-@\t\r", $value[0]) ? "'" . $value : $value;
    }
}
