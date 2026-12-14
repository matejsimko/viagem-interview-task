<?php

declare(strict_types=1);

namespace App\Repository;

use PDO;

/**
 * Číselníky ISKN načtené z databáze (je jich jen pár desítek řádků, držíme je v paměti).
 */
final class Codebooks
{
    /** @var array<string, array<int, array{nazev: string, extra: ?string}>>|null */
    private ?array $all = null;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function name(string $codebook, ?int $kod): ?string
    {
        if ($kod === null) {
            return null;
        }

        return $this->all()[$codebook][$kod]['nazev'] ?? null;
    }

    /** @return array{kod: int, nazev: string}|null */
    public function item(string $codebook, ?int $kod): ?array
    {
        $nazev = $this->name($codebook, $kod);

        return $nazev === null || $kod === null ? null : ['kod' => $kod, 'nazev' => $nazev];
    }

    public function isAgricultural(int $druhPozemku): bool
    {
        return ($this->all()['druh_pozemku'][$druhPozemku]['extra'] ?? 'n') === 'a';
    }

    /** @return array<int, string> */
    public function list(string $codebook): array
    {
        return array_map(static fn (array $item): string => $item['nazev'], $this->all()[$codebook] ?? []);
    }

    /** @return array<string, array<int, array{nazev: string, extra: ?string}>> */
    private function all(): array
    {
        if ($this->all === null) {
            $this->all = [];
            foreach ($this->pdo->query('SELECT name, kod, nazev, extra FROM codebook ORDER BY name, kod') as $row) {
                $this->all[$row['name']][(int) $row['kod']] = ['nazev' => $row['nazev'], 'extra' => $row['extra']];
            }
        }

        return $this->all;
    }
}
