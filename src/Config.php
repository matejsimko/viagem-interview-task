<?php

declare(strict_types=1);

namespace App;

/**
 * Jedno místo pro všechny cesty a konstanty aplikace.
 */
final class Config
{
    /** Kód okresu Jičín v RÚIAN (NUTS4/LAU1 CZ0522). */
    public const OKRES_KOD = 3604;

    /** Základní URL výdejní služby výměnného formátu RÚIAN (VFR). */
    public const VFR_BASE_URL = 'https://vdp.cuzk.gov.cz/vymenny_format/soucasna/';

    /** Číselníky ISKN (druh pozemku, způsob využití, ...). */
    public const CODEBOOK_BASE_URL = 'https://services.cuzk.cz/sestavy/cis/';

    /** Nejvyšší zoom, pro který se generují dlaždice; dál MapLibre jen zvětšuje (overzoom). */
    public const MAX_TILE_ZOOM = 16;

    /** Od kterého zoomu se zobrazují všechny parcely bez ohledu na velikost. */
    public const FULL_DETAIL_ZOOM = 15;

    public function __construct(
        public readonly string $rootDir,
    ) {
    }

    public static function fromEnvironment(): self
    {
        return new self(dirname(__DIR__));
    }

    public function dataDir(): string
    {
        return $this->rootDir . '/data';
    }

    public function rawDir(): string
    {
        return $this->dataDir() . '/raw';
    }

    public function codebookDir(): string
    {
        return $this->dataDir() . '/codebooks';
    }

    public function databasePath(): string
    {
        return $this->dataDir() . '/parcely.sqlite';
    }

    public function tileCacheDir(): string
    {
        return $this->dataDir() . '/cache/tiles';
    }
}
