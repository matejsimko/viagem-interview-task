<?php

declare(strict_types=1);

namespace App\Support;

use PDO;

/**
 * SQLite připojení + schéma.
 *
 * Proč SQLite: celý okres má ~250 tisíc parcel, to je pro SQLite malé množství,
 * nevyžaduje žádný databázový server (aplikace se spustí jen s PHP) a má
 * vestavěný prostorový index R*Tree a fulltext FTS5.
 */
final class Database
{
    public static function connect(string $path, bool $readOnly = false): PDO
    {
        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA foreign_keys = ON');
        if ($readOnly) {
            $pdo->exec('PRAGMA query_only = ON');
        }

        return $pdo;
    }

    public static function createSchema(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS meta (
                key   TEXT PRIMARY KEY,
                value TEXT NOT NULL
            );

            -- číselníky ISKN
            CREATE TABLE IF NOT EXISTS codebook (
                name  TEXT    NOT NULL,      -- druh_pozemku, zpusob_vyuziti, ochrana, typ_budovy, vyuziti_budovy
                kod   INTEGER NOT NULL,
                nazev TEXT    NOT NULL,
                extra TEXT,                  -- např. příznak zemědělské kultury
                PRIMARY KEY (name, kod)
            );

            CREATE TABLE IF NOT EXISTS obec (
                kod   INTEGER PRIMARY KEY,
                nazev TEXT NOT NULL
            );

            CREATE TABLE IF NOT EXISTS ku (
                kod       INTEGER PRIMARY KEY,
                nazev     TEXT    NOT NULL,
                obec_kod  INTEGER NOT NULL REFERENCES obec (kod),
                label_x   REAL,
                label_y   REAL,
                geom      BLOB    NOT NULL,   -- Web Mercator, viz GeometryCodec
                min_x REAL, min_y REAL, max_x REAL, max_y REAL
            );

            CREATE TABLE IF NOT EXISTS parcela (
                id               INTEGER PRIMARY KEY,   -- ID parcely v ISKN (stejné jako v Nahlížení do KN)
                ku_kod           INTEGER NOT NULL REFERENCES ku (kod),
                kmenove_cislo    INTEGER NOT NULL,
                pododdeleni      INTEGER,
                druh_cislovani   INTEGER NOT NULL,      -- 1 = stavební parcela, 2 = pozemková
                druh_pozemku     INTEGER NOT NULL,
                zpusob_vyuziti   INTEGER,
                vymera           INTEGER NOT NULL,      -- výměra z katastru v m²
                plati_od         TEXT,
                ochrana          TEXT,                  -- kódy způsobu ochrany oddělené čárkou
                bpej             TEXT,                  -- JSON [{kod, vymera}]
                label_x          REAL NOT NULL,
                label_y          REAL NOT NULL,
                geom             BLOB NOT NULL
            );
            CREATE INDEX IF NOT EXISTS parcela_ku ON parcela (ku_kod, kmenove_cislo, pododdeleni);

            -- Prostorový index: x, y (Web Mercator) + plocha.
            -- Třetí dimenze dovolí při malém zoomu rovnou v indexu vynechat drobné parcely.
            CREATE VIRTUAL TABLE IF NOT EXISTS parcela_rtree USING rtree (
                id, min_x, max_x, min_y, max_y, min_area, max_area
            );

            CREATE TABLE IF NOT EXISTS budova (
                kod              INTEGER PRIMARY KEY,   -- kód stavebního objektu RÚIAN
                parcela_id       INTEGER,
                typ              INTEGER,
                zpusob_vyuziti   INTEGER,
                cisla_domovni    TEXT,
                cast_obce        TEXT,
                zastavena_plocha INTEGER,
                pocet_bytu       INTEGER,
                pocet_podlazi    INTEGER,
                geom             BLOB
            );
            CREATE INDEX IF NOT EXISTS budova_parcela ON budova (parcela_id);
            CREATE VIRTUAL TABLE IF NOT EXISTS budova_rtree USING rtree (id, min_x, max_x, min_y, max_y);

            CREATE TABLE IF NOT EXISTS adresa (
                kod        INTEGER PRIMARY KEY,
                budova_kod INTEGER,
                text       TEXT NOT NULL,
                x          REAL,
                y          REAL
            );
            CREATE INDEX IF NOT EXISTS adresa_budova ON adresa (budova_kod);

            -- fulltext pro vyhledávání (bez ohledu na diakritiku)
            CREATE VIRTUAL TABLE IF NOT EXISTS hledani USING fts5 (
                text, typ UNINDEXED, ref UNINDEXED,
                tokenize = "unicode61 remove_diacritics 2"
            );
            SQL);
    }
}
