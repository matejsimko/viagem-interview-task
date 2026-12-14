<?php

declare(strict_types=1);

/**
 * Stáhne data RÚIAN pro všechny obce okresu Jičín + číselníky ISKN.
 *
 *   php bin/download.php            # celý okres
 *   php bin/download.php 572659     # jen vybrané obce (kódy obcí)
 */

use App\Config;
use App\Import\VfrDownloader;
use App\Support\HttpClient;

require dirname(__DIR__) . '/vendor/autoload.php';

$config = Config::fromEnvironment();
$log = static function (string $message): void {
    fwrite(STDOUT, '  ' . $message . PHP_EOL);
};
$downloader = new VfrDownloader($config, new HttpClient(), $log);

echo "Číselníky ISKN…\n";
$downloader->downloadCodebooks(['SC_D_POZEMKU', 'SC_ZP_VYUZITI_POZ', 'SC_ZP_OCHRANY_NEM', 'SC_T_BUDOV', 'SC_ZP_VYUZITI_BUD']);

echo "Hledám nejnovější dávku VFR…\n";
$date = $downloader->latestDate();
echo "  dávka k $date\n";

$stateFile = $downloader->downloadState($date);
$obce = $downloader->obceInOkres($stateFile, Config::OKRES_KOD);
echo sprintf("Okres Jičín má %d obcí.\n", count($obce));

$only = array_map('intval', array_slice($_SERVER['argv'] ?? [], 1));
if ($only !== []) {
    $obce = array_intersect_key($obce, array_flip($only));
}

$i = 0;
foreach ($obce as $kod => $nazev) {
    $i++;
    echo sprintf('[%3d/%d] %s: ', $i, count($obce), $nazev);
    $file = $downloader->downloadObec($date, $kod);
    echo basename($file) . "\n";
}

echo "Hotovo.\n";
