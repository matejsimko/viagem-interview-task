<?php

declare(strict_types=1);

namespace App\Repository;

use App\Geo\WebMercator;
use PDO;

/**
 * Vyhledávání: parcelní číslo („520/3 Jičín“, „st. 12 Robousy“), adresa, obec nebo katastrální území.
 */
final class SearchService
{
    private const LIMIT = 12;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ParcelRepository $parcels,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function search(string $query): array
    {
        $query = trim(preg_replace('/\s+/u', ' ', $query) ?? '');
        if (mb_strlen($query) < 2 && !ctype_digit($query)) {
            return [];
        }

        // Vypadá-li dotaz jako parcelní číslo a něco se našlo, adresy by jen mátly.
        $results = $this->parcelNumber($query);

        return $results !== [] ? $results : $this->fulltext($query, self::LIMIT);
    }

    /**
     * Parcelní číslo: volitelně „st.“ / „p.“ / „parc. č.“, číslo, lomítko a pododdělení, za ním název území.
     *
     * @return list<array<string, mixed>>
     */
    private function parcelNumber(string $query): array
    {
        $pattern = '~^(?:(st\.?|p\.?|parc\.?\s*(?:č\.?)?)\s*)?(\d{1,5})(?:\s*/\s*(\d{1,4}))?(?:\s*,?\s*(.+))?$~iu';
        if (preg_match($pattern, $query, $m) !== 1) {
            return [];
        }
        $prefix = mb_strtolower($m[1]);
        $stavebni = $prefix === '' ? null : str_starts_with($prefix, 'st');
        $kuKody = isset($m[4]) ? $this->kuByName($m[4]) : null;

        $found = $this->parcels->findByNumber(
            (int) $m[2],
            isset($m[3]) && $m[3] !== '' ? (int) $m[3] : null,
            $stavebni,
            $kuKody,
            self::LIMIT,
        );

        return array_map(static fn (array $p): array => [
            'typ' => 'parcela',
            'id' => $p['id'],
            'nazev' => $p['oznaceni'],
            'popis' => sprintf('k. ú. %s · %s · %s m²', $p['ku']['nazev'], $p['druh_pozemku']['nazev'] ?? '', number_format($p['vymera'], 0, ',', ' ')),
            'bod' => $p['bod'],
        ], $found);
    }

    /** @return list<int> kódy k. ú., jejichž název (nebo název obce) odpovídá textu */
    private function kuByName(string $text): array
    {
        if ($this->ftsQuery($text) === '') {
            return [];
        }
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT ref FROM hledani WHERE hledani MATCH ? AND typ IN ('ku', 'obec')
            SQL);
        $stmt->execute([$this->ftsQuery($text)]);
        $kody = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $ref) {
            $kody[] = (int) $ref;
        }
        if ($kody === []) {
            return [];
        }
        // ref může být kód obce – přidej její katastrální území
        $placeholders = implode(',', array_fill(0, count($kody), '?'));
        $stmt = $this->pdo->prepare("SELECT kod, nazev FROM ku WHERE kod IN ($placeholders) OR obec_kod IN ($placeholders)");
        $stmt->execute([...$kody, ...$kody]);
        $areas = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

        // „st. 1 Jičín“ má najít k. ú. Jičín, ne Jičíněves – přesná shoda názvu má přednost před prefixem.
        $exact = array_keys(array_filter($areas, fn (string $nazev): bool => self::normalize($nazev) === self::normalize($text)));

        return array_map('intval', $exact !== [] ? $exact : array_keys($areas));
    }

    private static function normalize(string $text): string
    {
        $ascii = \Transliterator::create('Any-Latin; Latin-ASCII; Lower()')?->transliterate($text);

        return trim((string) preg_replace('/\s+/', ' ', (string) ($ascii ?: mb_strtolower($text))));
    }

    /** @return list<array<string, mixed>> */
    private function fulltext(string $query, int $limit): array
    {
        if ($this->ftsQuery($query) === '') {
            return [];
        }
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT text, typ, ref FROM hledani WHERE hledani MATCH ?
            ORDER BY CASE typ WHEN 'obec' THEN 0 WHEN 'ku' THEN 1 ELSE 2 END, rank
            LIMIT ?
            SQL);
        $stmt->execute([$this->ftsQuery($query), $limit]);

        $results = [];
        foreach ($stmt->fetchAll() as $row) {
            $result = match ($row['typ']) {
                'adresa' => $this->address((int) $row['ref'], $row['text']),
                'ku' => $this->area('ku', (int) $row['ref']),
                'obec' => $this->area('obec', (int) $row['ref']),
                default => null,
            };
            if ($result !== null) {
                $results[] = $result;
            }
        }

        return $results;
    }

    /** @return array<string, mixed>|null */
    private function address(int $kod, string $text): ?array
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT a.x, a.y, b.parcela_id FROM adresa a LEFT JOIN budova b ON b.kod = a.budova_kod WHERE a.kod = ?
            SQL);
        $stmt->execute([$kod]);
        $row = $stmt->fetch();
        if ($row === false || $row['x'] === null) {
            return null;
        }
        [$lon, $lat] = WebMercator::toLonLat((float) $row['x'], (float) $row['y']);

        return [
            'typ' => 'adresa',
            'id' => $row['parcela_id'] === null ? null : (int) $row['parcela_id'],
            'nazev' => $text,
            'popis' => 'Adresní místo',
            'bod' => ['lon' => round($lon, 7), 'lat' => round($lat, 7)],
        ];
    }

    /** @return array<string, mixed>|null */
    private function area(string $type, int $kod): ?array
    {
        $sql = $type === 'ku'
            ? 'SELECT k.nazev, o.nazev AS obec, k.min_x a, k.min_y b, k.max_x c, k.max_y d FROM ku k JOIN obec o ON o.kod = k.obec_kod WHERE k.kod = ?'
            : 'SELECT o.nazev, o.nazev AS obec, MIN(k.min_x) a, MIN(k.min_y) b, MAX(k.max_x) c, MAX(k.max_y) d FROM obec o JOIN ku k ON k.obec_kod = o.kod WHERE o.kod = ?';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$kod]);
        $row = $stmt->fetch();
        if ($row === false || $row['nazev'] === null) {
            return null;
        }
        [$w, $s] = WebMercator::toLonLat((float) $row['a'], (float) $row['b']);
        [$e, $n] = WebMercator::toLonLat((float) $row['c'], (float) $row['d']);

        return [
            'typ' => $type,
            'id' => $kod,
            'nazev' => $row['nazev'],
            'popis' => $type === 'ku' ? 'Katastrální území · obec ' . $row['obec'] : 'Obec',
            'bbox' => [round($w, 6), round($s, 6), round($e, 6), round($n, 6)],
        ];
    }

    /** Každé slovo jako prefixový dotaz: „husov jic“ → "husov"* "jic"* */
    private function ftsQuery(string $text): string
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return implode(' ', array_map(static fn (string $w): string => '"' . $w . '"*', $words));
    }
}
