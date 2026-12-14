<?php

declare(strict_types=1);

namespace App\Import;

use App\Config;
use App\Support\HttpClient;
use DateTimeImmutable;
use RuntimeException;

/**
 * Stahuje data RÚIAN (VFR) z výdejní služby ČÚZK.
 *
 * - státní soubor ST_UZSZ (bez geometrie, ~5 MB) slouží jen ke zjištění seznamu obcí v okrese,
 * - pro každou obec se stáhne OB_<kod>_UKSH (úplná, kompletní data vč. parcel a originálních hranic).
 *
 * Data ČÚZK aktualizuje jednou měsíčně (k poslednímu dni měsíce), proto si je stahujeme
 * dopředu místo živého dotazování WFS – viz README.
 */
final class VfrDownloader
{
    /** @var callable(string): void */
    private $log;

    public function __construct(
        private readonly Config $config,
        private readonly HttpClient $http,
        ?callable $log = null,
    ) {
        $this->log = $log ?? static function (string $message): void {
        };
    }

    /** Najde nejnovější dostupné datum dávky (poslední den některého z posledních měsíců). */
    public function latestDate(): string
    {
        $month = new DateTimeImmutable('first day of this month');
        for ($i = 0; $i < 4; $i++) {
            $date = $month->modify("-$i month")->modify('-1 day')->format('Ymd');
            if ($this->http->exists($this->url($date . '_ST_UZSZ.xml.zip'))) {
                return $date;
            }
        }

        throw new RuntimeException('Nepodařilo se najít aktuální dávku VFR na ' . Config::VFR_BASE_URL);
    }

    public function downloadState(string $date): string
    {
        return $this->fetch($date . '_ST_UZSZ.xml.zip');
    }

    public function downloadObec(string $date, int $obecKod): string
    {
        return $this->fetch(sprintf('%s_OB_%d_UKSH.xml.zip', $date, $obecKod));
    }

    /**
     * Obce okresu ze státního souboru.
     *
     * @return array<int, string> kód obce => název
     */
    public function obceInOkres(string $stateFile, int $okresKod): array
    {
        $obce = [];
        foreach (VfrReader::elements($stateFile, ['Obec']) as [, $obec]) {
            if (VfrReader::refCode($obec, 'Okres') === $okresKod) {
                $obce[(int) VfrReader::text($obec, 'Kod')] = (string) VfrReader::text($obec, 'Nazev');
            }
        }
        asort($obce);

        return $obce;
    }

    /** @param list<string> $names názvy číselníků, např. SC_D_POZEMKU */
    public function downloadCodebooks(array $names): void
    {
        $dir = $this->config->codebookDir();
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        foreach ($names as $name) {
            $csv = "$dir/$name.csv";
            if (is_file($csv)) {
                continue;
            }
            $zip = "$dir/$name.zip";
            $this->http->download(Config::CODEBOOK_BASE_URL . $name . '.zip', $zip);
            $archive = new \ZipArchive();
            if ($archive->open($zip) !== true) {
                throw new RuntimeException("Poškozený archiv $zip");
            }
            $archive->extractTo($dir);
            $archive->close();
            unlink($zip);
            ($this->log)("číselník $name");
        }
    }

    private function fetch(string $file): string
    {
        $dir = $this->config->rawDir();
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $target = "$dir/$file";
        if (is_file($target)) {
            ($this->log)("$file (už staženo)");

            return $target;
        }
        $bytes = $this->http->download($this->url($file), $target);
        ($this->log)(sprintf('%s (%.1f MB)', $file, $bytes / 1048576));

        return $target;
    }

    private function url(string $file): string
    {
        return Config::VFR_BASE_URL . $file;
    }
}
