<?php

declare(strict_types=1);

namespace App\Import;

use PDO;
use RuntimeException;

/**
 * Načte číselníky ISKN (CSV ve Windows-1250) do tabulky codebook.
 */
final class CodebookImporter
{
    /** soubor => [název číselníku, sloupec s doplňkovou informací] */
    public const FILES = [
        'SC_D_POZEMKU' => ['druh_pozemku', 'ZEMEDELSKA_KULTURA'],
        'SC_ZP_VYUZITI_POZ' => ['zpusob_vyuziti', null],
        'SC_ZP_OCHRANY_NEM' => ['ochrana', null],
        'SC_T_BUDOV' => ['typ_budovy', null],
        'SC_ZP_VYUZITI_BUD' => ['vyuziti_budovy', null],
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function import(string $dir): int
    {
        $insert = $this->pdo->prepare('INSERT OR REPLACE INTO codebook (name, kod, nazev, extra) VALUES (?, ?, ?, ?)');
        $count = 0;
        foreach (self::FILES as $file => [$name, $extraColumn]) {
            $path = "$dir/$file.csv";
            $content = @file_get_contents($path);
            if ($content === false) {
                throw new RuntimeException("Chybí číselník $path – spusť nejdřív bin/download.php");
            }
            $content = (string) iconv('CP1250', 'UTF-8', $content);
            $lines = preg_split('/\r?\n/', trim($content)) ?: [];
            $header = str_getcsv((string) array_shift($lines), ';', '"', '');
            foreach ($lines as $line) {
                $row = array_combine($header, array_pad(str_getcsv($line, ';', '"', ''), count($header), null));
                $insert->execute([
                    $name,
                    (int) $row['KOD'],
                    (string) $row['NAZEV'],
                    $extraColumn === null ? null : $row[$extraColumn],
                ]);
                $count++;
            }
        }

        return $count;
    }
}
