<?php

declare(strict_types=1);

namespace App\Import;

use App\Geo\GeometryCodec;
use App\Geo\Krovak;
use App\Geo\WebMercator;
use DOMElement;
use PDO;
use PDOStatement;

/**
 * Načte jeden soubor VFR obce do SQLite.
 *
 * Souřadnice převádí rovnou do Web Mercatoru, aby se při generování dlaždic
 * už nemusela počítat žádná projekce.
 */
final class VfrImporter
{
    /** @var array<string, PDOStatement> */
    private array $statements = [];

    /** @var array<int, string> */
    private array $ulice = [];
    /** @var array<int, string> */
    private array $castiObce = [];
    /** @var array<int, array{cast: ?string, typ: ?int}> */
    private array $budovy = [];
    private string $obecNazev = '';

    public function __construct(
        private readonly PDO $pdo,
        private readonly Krovak $krovak = new Krovak(),
    ) {
    }

    /**
     * @return array<string, int> počty importovaných prvků podle typu
     */
    public function importFile(string $path): array
    {
        $this->ulice = [];
        $this->castiObce = [];
        $this->budovy = [];
        $counts = [];

        $this->pdo->beginTransaction();
        $types = ['Obec', 'CastObce', 'KatastralniUzemi', 'Ulice', 'Parcela', 'StavebniObjekt', 'AdresniMisto'];
        foreach (VfrReader::elements($path, $types) as [$type, $element]) {
            match ($type) {
                'Obec' => $this->importObec($element),
                'CastObce' => $this->castiObce[(int) VfrReader::text($element, 'Kod')] = (string) VfrReader::text($element, 'Nazev'),
                'Ulice' => $this->ulice[(int) VfrReader::text($element, 'Kod')] = (string) VfrReader::text($element, 'Nazev'),
                'KatastralniUzemi' => $this->importKu($element),
                'Parcela' => $this->importParcela($element),
                'StavebniObjekt' => $this->importBudova($element),
                'AdresniMisto' => $this->importAdresa($element),
                default => null, // jiné typy si VfrReader nevyžádal
            };
            $counts[$type] = ($counts[$type] ?? 0) + 1;
        }
        $this->pdo->commit();

        return $counts;
    }

    private function importObec(DOMElement $el): void
    {
        $kod = (int) VfrReader::text($el, 'Kod');
        $this->obecNazev = (string) VfrReader::text($el, 'Nazev');
        $this->stmt('INSERT OR REPLACE INTO obec (kod, nazev) VALUES (?, ?)')->execute([$kod, $this->obecNazev]);
        $this->stmt('INSERT INTO hledani (text, typ, ref) VALUES (?, ?, ?)')
            ->execute(['obec ' . $this->obecNazev, 'obec', $kod]);
    }

    private function importKu(DOMElement $el): void
    {
        $kod = (int) VfrReader::text($el, 'Kod');
        $nazev = (string) VfrReader::text($el, 'Nazev');
        $polygons = $this->geometry($el);
        if ($polygons === []) {
            return;
        }
        [$minX, $minY, $maxX, $maxY] = GeometryCodec::bbox($polygons);
        $label = $this->labelPoint($el) ?? [($minX + $maxX) / 2, ($minY + $maxY) / 2];

        $this->stmt(<<<'SQL'
            INSERT OR REPLACE INTO ku (kod, nazev, obec_kod, label_x, label_y, geom, min_x, min_y, max_x, max_y)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            SQL)->execute([
            $kod, $nazev, VfrReader::refCode($el, 'Obec'), $label[0], $label[1],
            GeometryCodec::encode($polygons), $minX, $minY, $maxX, $maxY,
        ]);
        $this->stmt('INSERT INTO hledani (text, typ, ref) VALUES (?, ?, ?)')
            ->execute(['katastrální území ' . $nazev, 'ku', $kod]);
    }

    private function importParcela(DOMElement $el): void
    {
        $polygons = $this->geometry($el);
        if ($polygons === []) {
            return;
        }
        $id = (int) VfrReader::text($el, 'Id');
        $label = $this->labelPoint($el) ?? $this->centerOf($polygons);

        $ochrana = array_map(
            static fn (DOMElement $z): string => (string) VfrReader::text($z, 'Kod'),
            VfrReader::findAll($el, 'ZpusobOchrany'),
        );
        $bpej = array_map(
            static fn (DOMElement $d): array => [
                'kod' => (string) VfrReader::text($d, 'BonitovanaJednotkaKod'),
                'vymera' => (int) VfrReader::text($d, 'Vymera'),
            ],
            VfrReader::findAll($el, 'BonitovanyDil'),
        );

        $pododdeleni = VfrReader::text($el, 'PododdeleniCisla');
        $zpusob = VfrReader::text($el, 'ZpusobyVyuzitiPozemku');

        $this->stmt(<<<'SQL'
            INSERT OR REPLACE INTO parcela (id, ku_kod, kmenove_cislo, pododdeleni, druh_cislovani, druh_pozemku,
                zpusob_vyuziti, vymera, plati_od, ochrana, bpej, label_x, label_y, geom)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            SQL)->execute([
            $id,
            VfrReader::refCode($el, 'KatastralniUzemi'),
            (int) VfrReader::text($el, 'KmenoveCislo'),
            $pododdeleni === null ? null : (int) $pododdeleni,
            (int) VfrReader::text($el, 'DruhCislovaniKod'),
            (int) VfrReader::text($el, 'DruhPozemkuKod'),
            $zpusob === null ? null : (int) $zpusob,
            (int) VfrReader::text($el, 'VymeraParcely'),
            substr((string) VfrReader::text($el, 'PlatiOd'), 0, 10),
            $ochrana === [] ? null : implode(',', $ochrana),
            $bpej === [] ? null : json_encode($bpej),
            $label[0],
            $label[1],
            GeometryCodec::encode($polygons),
        ]);

        [$minX, $minY, $maxX, $maxY] = GeometryCodec::bbox($polygons);
        $area = GeometryCodec::area($polygons);
        $this->stmt('INSERT OR REPLACE INTO parcela_rtree VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$id, $minX, $maxX, $minY, $maxY, $area, $area]);
    }

    private function importBudova(DOMElement $el): void
    {
        $kod = (int) VfrReader::text($el, 'Kod');
        $cisla = array_map(
            static fn (DOMElement $c): string => trim($c->textContent),
            VfrReader::findAll($el, 'CisloDomovni'),
        );
        $parcela = VfrReader::find($el, 'IdentifikacniParcela');
        $castKod = VfrReader::refCode($el, 'CastObce');
        $cast = $castKod === null ? null : ($this->castiObce[$castKod] ?? null);
        $typ = VfrReader::text($el, 'TypStavebnihoObjektuKod');
        $this->budovy[$kod] = ['cast' => $cast, 'typ' => $typ === null ? null : (int) $typ];

        $polygons = $this->geometry($el);
        $this->stmt(<<<'SQL'
            INSERT OR REPLACE INTO budova (kod, parcela_id, typ, zpusob_vyuziti, cisla_domovni, cast_obce,
                zastavena_plocha, pocet_bytu, pocet_podlazi, geom)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            SQL)->execute([
            $kod,
            $parcela === null ? null : (int) VfrReader::text($parcela, 'Id'),
            $typ,
            VfrReader::text($el, 'ZpusobVyuzitiKod'),
            $cisla === [] ? null : implode(', ', $cisla),
            $cast,
            VfrReader::text($el, 'ZastavenaPlocha'),
            VfrReader::text($el, 'PocetBytu'),
            VfrReader::text($el, 'PocetPodlazi'),
            $polygons === [] ? null : GeometryCodec::encode($polygons),
        ]);
        if ($polygons !== []) {
            [$minX, $minY, $maxX, $maxY] = GeometryCodec::bbox($polygons);
            $this->stmt('INSERT OR REPLACE INTO budova_rtree VALUES (?, ?, ?, ?, ?)')
                ->execute([$kod, $minX, $maxX, $minY, $maxY]);
        }
    }

    private function importAdresa(DOMElement $el): void
    {
        $kod = (int) VfrReader::text($el, 'Kod');
        $budovaKod = VfrReader::refCode($el, 'StavebniObjekt');
        $budova = $budovaKod === null ? null : ($this->budovy[$budovaKod] ?? null);
        $uliceKod = VfrReader::refCode($el, 'Ulice');

        // Formát podle zvyklostí české adresy: „Husova 123/4“ nebo „Robousy 12“ (část obce + č. p.)
        $cislo = (string) VfrReader::text($el, 'CisloDomovni');
        if (($budova['typ'] ?? null) === 2) {
            $cislo = 'č. ev. ' . $cislo;
        }
        $orientacni = VfrReader::text($el, 'CisloOrientacni');
        if ($orientacni !== null) {
            $cislo .= '/' . $orientacni . (VfrReader::text($el, 'CisloOrientacniPismeno') ?? '');
        }
        $ulice = $uliceKod === null ? null : ($this->ulice[$uliceKod] ?? null);
        $prefix = $ulice ?? $budova['cast'] ?? $this->obecNazev;
        $text = sprintf('%s %s, %s %s', $prefix, $cislo, (string) VfrReader::text($el, 'Psc'), $this->obecNazev);
        if ($ulice !== null && $budova['cast'] !== null && $budova['cast'] !== $this->obecNazev) {
            $text .= ' (' . $budova['cast'] . ')';
        }

        $point = $this->labelPoint($el);
        $this->stmt('INSERT OR REPLACE INTO adresa (kod, budova_kod, text, x, y) VALUES (?, ?, ?, ?, ?)')
            ->execute([$kod, $budovaKod, $text, $point[0] ?? null, $point[1] ?? null]);
        $this->stmt('INSERT INTO hledani (text, typ, ref) VALUES (?, ?, ?)')->execute([$text, 'adresa', $kod]);
    }

    /**
     * Originální hranice prvku převedené do Web Mercatoru.
     *
     * @return list<list<list<float>>>
     */
    private function geometry(DOMElement $el): array
    {
        $boundary = VfrReader::find($el, 'OriginalniHranice');
        if ($boundary === null) {
            return [];
        }
        $polygons = VfrReader::polygons($boundary);
        foreach ($polygons as &$rings) {
            foreach ($rings as &$ring) {
                $ring = $this->project($ring);
            }
        }

        return $polygons;
    }

    /** @return array{float, float}|null */
    private function labelPoint(DOMElement $el): ?array
    {
        $point = VfrReader::find($el, 'DefinicniBod');
        $xy = $point === null ? null : VfrReader::point($point);
        if ($xy === null) {
            return null;
        }
        [$lon, $lat] = $this->krovak->toWgs84($xy[0], $xy[1]);

        return WebMercator::fromLonLat($lon, $lat);
    }

    /**
     * @param list<list<list<float>>> $polygons
     * @return array{float, float}
     */
    private function centerOf(array $polygons): array
    {
        [$minX, $minY, $maxX, $maxY] = GeometryCodec::bbox($polygons);

        return [($minX + $maxX) / 2, ($minY + $maxY) / 2];
    }

    /**
     * @param list<float> $ring S-JTSK [x0, y0, ...]
     * @return list<float> Web Mercator
     */
    private function project(array $ring): array
    {
        $out = [];
        $n = count($ring);
        for ($i = 0; $i < $n; $i += 2) {
            [$lon, $lat] = $this->krovak->toWgs84($ring[$i], $ring[$i + 1]);
            [$x, $y] = WebMercator::fromLonLat($lon, $lat);
            $out[] = $x;
            $out[] = $y;
        }

        return $out;
    }

    private function stmt(string $sql): PDOStatement
    {
        return $this->statements[$sql] ??= $this->pdo->prepare($sql);
    }
}
