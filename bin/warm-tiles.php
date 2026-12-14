<?php

declare(strict_types=1);

/**
 * Předgeneruje všechny dlaždice okresu do cache, aby první otevření mapy bylo stejně rychlé jako každé další.
 *
 *   php bin/warm-tiles.php              # zoom 8–16, paralelně podle počtu jader
 *   php bin/warm-tiles.php --max-zoom=14
 *
 * Bez předgenerování aplikace funguje taky – chybějící dlaždice se vytvoří při prvním požadavku.
 */

use App\Config;
use App\Geo\WebMercator;
use App\Support\Database;
use App\Tile\TileBuilder;
use App\Tile\TileCache;

require dirname(__DIR__) . '/vendor/autoload.php';

$options = getopt('', ['max-zoom::', 'min-zoom::', 'worker::', 'workers::']);
$minZoom = (int) ($options['min-zoom'] ?? 8);
$maxZoom = (int) ($options['max-zoom'] ?? Config::MAX_TILE_ZOOM);
$workers = (int) ($options['workers'] ?? max(1, (int) trim((string) shell_exec('sysctl -n hw.ncpu 2>/dev/null || nproc 2>/dev/null')) ?: 4));

$config = Config::fromEnvironment();
$pdo = Database::connect($config->databasePath(), true);
$meta = $pdo->query('SELECT key, value FROM meta')->fetchAll(PDO::FETCH_KEY_PAIR);
[$minX, $minY, $maxX, $maxY] = json_decode($meta['bbox'], true);

// Seznam dlaždic, které protínají nějaké katastrální území (ne jen obdélník okresu).
$kuBoxes = $pdo->query('SELECT min_x, min_y, max_x, max_y FROM ku')->fetchAll(PDO::FETCH_NUM);
$tiles = [];
for ($z = $minZoom; $z <= $maxZoom; $z++) {
    $seen = [];
    foreach ($kuBoxes as [$a, $b, $c, $d]) {
        [$x0, $y0] = WebMercator::tileFor((float) $a, (float) $d, $z);
        [$x1, $y1] = WebMercator::tileFor((float) $c, (float) $b, $z);
        for ($x = $x0; $x <= $x1; $x++) {
            for ($y = $y0; $y <= $y1; $y++) {
                if (!isset($seen["$x/$y"])) {
                    $seen["$x/$y"] = true;
                    $tiles[] = [$z, $x, $y];
                }
            }
        }
    }
}

if (isset($options['worker'])) {
    // Pracovní proces: zpracuje každou N-tou dlaždici.
    $index = (int) $options['worker'];
    $cache = new TileCache($config->tileCacheDir(), TileBuilder::version($meta['version']), new TileBuilder($pdo));
    foreach ($tiles as $i => [$z, $x, $y]) {
        if ($i % $workers === $index) {
            $cache->get($z, $x, $y);
        }
    }
    exit(0);
}

printf("Dlaždic k vygenerování: %d (zoom %d–%d), procesů: %d\n", count($tiles), $minZoom, $maxZoom, $workers);
$started = microtime(true);
$processes = [];
for ($w = 0; $w < $workers; $w++) {
    $cmd = [PHP_BINARY, '-d', 'memory_limit=512M', __FILE__, "--worker=$w", "--workers=$workers", "--min-zoom=$minZoom", "--max-zoom=$maxZoom"];
    $processes[] = proc_open($cmd, [1 => STDOUT, 2 => STDERR], $pipes);
}
foreach ($processes as $process) {
    proc_close($process);
}

$dir = $config->tileCacheDir() . '/' . TileBuilder::version($meta['version']);
$size = (int) shell_exec('du -sk ' . escapeshellarg($dir) . ' | cut -f1');
printf("Hotovo za %.0f s, cache %.0f MB v %s\n", microtime(true) - $started, $size / 1024, $dir);
