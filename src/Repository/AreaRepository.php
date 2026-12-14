<?php

declare(strict_types=1);

namespace App\Repository;

use App\Geo\WebMercator;
use PDO;

/**
 * Souhrnné statistiky katastrálních území a celého okresu.
 */
final class AreaRepository
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly Codebooks $codebooks,
    ) {
    }

    /** @return list<array<string, mixed>> všechna k. ú. (pro výběr v rozhraní) */
    public function list(): array
    {
        $rows = $this->pdo->query(<<<'SQL'
            SELECT k.kod, k.nazev, o.nazev AS obec, k.min_x, k.min_y, k.max_x, k.max_y,
                   (SELECT COUNT(*) FROM parcela p WHERE p.ku_kod = k.kod) AS parcel
            FROM ku k JOIN obec o ON o.kod = k.obec_kod
            ORDER BY k.nazev
            SQL)->fetchAll();

        return array_map(fn (array $row): array => [
            'kod' => (int) $row['kod'],
            'nazev' => $row['nazev'],
            'obec' => $row['obec'],
            'parcel' => (int) $row['parcel'],
            'bbox' => $this->bbox($row),
        ], $rows);
    }

    /** @return array<string, mixed>|null */
    public function detail(int $kod): ?array
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT k.kod, k.nazev, o.nazev AS obec, k.min_x, k.min_y, k.max_x, k.max_y
            FROM ku k JOIN obec o ON o.kod = k.obec_kod WHERE k.kod = ?
            SQL);
        $stmt->execute([$kod]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }

        return [
            'kod' => (int) $row['kod'],
            'nazev' => $row['nazev'],
            'obec' => $row['obec'],
            'bbox' => $this->bbox($row),
        ] + $this->statistics('WHERE p.ku_kod = ?', [$kod]);
    }

    /** @return array<string, mixed> statistiky za celý okres */
    public function district(): array
    {
        return $this->statistics('', []);
    }

    /**
     * @param list<int> $params
     * @return array<string, mixed>
     */
    private function statistics(string $where, array $params): array
    {
        $stmt = $this->pdo->prepare(<<<SQL
            SELECT p.druh_pozemku, COUNT(*) AS pocet, SUM(p.vymera) AS vymera
            FROM parcela p $where
            GROUP BY p.druh_pozemku ORDER BY vymera DESC
            SQL);
        $stmt->execute($params);
        $byType = [];
        $total = 0;
        $count = 0;
        $agricultural = 0;
        foreach ($stmt->fetchAll() as $row) {
            $druh = (int) $row['druh_pozemku'];
            $byType[] = [
                'kod' => $druh,
                'nazev' => $this->codebooks->name('druh_pozemku', $druh),
                'pocet' => (int) $row['pocet'],
                'vymera' => (int) $row['vymera'],
            ];
            $total += (int) $row['vymera'];
            $count += (int) $row['pocet'];
            if ($this->codebooks->isAgricultural($druh)) {
                $agricultural += (int) $row['vymera'];
            }
        }

        // největší zemědělské pozemky – typicky první, co zajímá výkup
        $stmt = $this->pdo->prepare(<<<SQL
            SELECT p.id, p.kmenove_cislo, p.pododdeleni, p.vymera, p.druh_pozemku, k.nazev AS ku
            FROM parcela p JOIN ku k ON k.kod = p.ku_kod
            $where {$this->and($where)} p.druh_pozemku IN (2, 3, 4, 5, 6, 7, 8)
            ORDER BY p.vymera DESC LIMIT 5
            SQL);
        $stmt->execute($params);
        $largest = array_map(fn (array $row): array => [
            'id' => (int) $row['id'],
            'oznaceni' => 'parc. č. ' . $row['kmenove_cislo'] . ($row['pododdeleni'] === null ? '' : '/' . $row['pododdeleni']),
            'ku' => $row['ku'],
            'vymera' => (int) $row['vymera'],
            'druh' => $this->codebooks->name('druh_pozemku', (int) $row['druh_pozemku']),
        ], $stmt->fetchAll());

        return [
            'pocet_parcel' => $count,
            'vymera_celkem' => $total,
            'vymera_zemedelska' => $agricultural,
            'prumerna_vymera' => $count > 0 ? (int) round($total / $count) : 0,
            'druhy' => $byType,
            'nejvetsi_zemedelske' => $largest,
        ];
    }

    private function and(string $where): string
    {
        return $where === '' ? 'WHERE' : 'AND';
    }

    /**
     * @param array<string, mixed> $row
     * @return list<float>
     */
    private function bbox(array $row): array
    {
        [$w, $s] = WebMercator::toLonLat((float) $row['min_x'], (float) $row['min_y']);
        [$e, $n] = WebMercator::toLonLat((float) $row['max_x'], (float) $row['max_y']);

        return [round($w, 6), round($s, 6), round($e, 6), round($n, 6)];
    }
}
