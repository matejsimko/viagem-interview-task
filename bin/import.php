<?php

declare(strict_types=1);

/**
 * Převede stažené soubory VFR do SQLite databáze data/parcely.sqlite.
 *
 * Import běží do dočasného souboru a teprve na konci ho přejmenuje,
 * takže běžící aplikace nikdy neuvidí napůl naimportovaná data.
 */

use App\Config;
use App\Import\CodebookImporter;
use App\Import\VfrImporter;
use App\Support\Database;

require dirname(__DIR__) . '/vendor/autoload.php';

$config = Config::fromEnvironment();
$started = microtime(true);

$files = glob($config->rawDir() . '/*_OB_*_UKSH.xml.zip') ?: [];
if ($files === []) {
    fwrite(STDERR, "Žádná data – spusť nejdřív: php bin/download.php\n");
    exit(1);
}
// Pokud je staženo víc dávek, použij jen nejnovější.
rsort($files);
$latest = substr(basename($files[0]), 0, 8);
$files = array_values(array_filter($files, static fn (string $f): bool => str_starts_with(basename($f), $latest)));
sort($files);

$target = $config->databasePath();
$temp = $target . '.importing';
@unlink($temp);
$pdo = Database::connect($temp);
$pdo->exec('PRAGMA journal_mode = OFF');
$pdo->exec('PRAGMA synchronous = OFF');
Database::createSchema($pdo);

echo 'Číselníky: ' . (new CodebookImporter($pdo))->import($config->codebookDir()) . " položek\n";

$importer = new VfrImporter($pdo);
$totals = [];
foreach ($files as $i => $file) {
    $t = microtime(true);
    $counts = $importer->importFile($file);
    foreach ($counts as $type => $n) {
        $totals[$type] = ($totals[$type] ?? 0) + $n;
    }
    printf(
        "[%3d/%d] %-40s %6d parcel  %4.1fs\n",
        $i + 1,
        count($files),
        basename($file),
        $counts['Parcela'] ?? 0,
        microtime(true) - $t,
    );
}

// rozsah dat pro úvodní pohled mapy
$bbox = $pdo->query('SELECT MIN(min_x) a, MIN(min_y) b, MAX(max_x) c, MAX(max_y) d FROM ku')->fetch();
$meta = [
    'data_date' => substr($latest, 0, 4) . '-' . substr($latest, 4, 2) . '-' . substr($latest, 6, 2),
    'imported_at' => date(DATE_ATOM),
    'version' => substr(sha1($latest . microtime()), 0, 10),
    'bbox' => json_encode([$bbox['a'], $bbox['b'], $bbox['c'], $bbox['d']]),
    'counts' => json_encode($totals),
];
$insert = $pdo->prepare('INSERT OR REPLACE INTO meta (key, value) VALUES (?, ?)');
foreach ($meta as $key => $value) {
    $insert->execute([$key, $value]);
}
$pdo->exec('ANALYZE');
$pdo->exec("INSERT INTO hledani (hledani) VALUES ('optimize')");
$pdo->exec('VACUUM');
$pdo = null;

foreach (['', '-wal', '-shm'] as $suffix) {
    @unlink($target . $suffix);
}
rename($temp, $target);

printf(
    "\nHotovo za %.0f s: %d obcí, %d k. ú., %d parcel, %d budov, %d adres.\nVerze dat: %s\n",
    microtime(true) - $started,
    $totals['Obec'] ?? 0,
    $totals['KatastralniUzemi'] ?? 0,
    $totals['Parcela'] ?? 0,
    $totals['StavebniObjekt'] ?? 0,
    $totals['AdresniMisto'] ?? 0,
    $meta['version'],
);
echo "Dále: php bin/warm-tiles.php (předgeneruje dlaždice)\n";
