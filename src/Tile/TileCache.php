<?php

declare(strict_types=1);

namespace App\Tile;

/**
 * Souborová cache hotových dlaždic (gzip).
 *
 * Verze dat je součástí cesty i URL dlaždice, takže po novém importu se cache
 * nikdy nemusí ručně mazat a prohlížeč může dlaždice cachovat „navždy“ (immutable).
 */
final class TileCache
{
    public function __construct(
        private readonly string $dir,
        private readonly string $version,
        private readonly TileBuilder $builder,
    ) {
    }

    public function path(int $z, int $x, int $y): string
    {
        return sprintf('%s/%s/%d/%d/%d.pbf.gz', $this->dir, $this->version, $z, $x, $y);
    }

    /** @return string gzipovaná dlaždice */
    public function get(int $z, int $x, int $y): string
    {
        $path = $this->path($z, $x, $y);
        $cached = @file_get_contents($path);
        if ($cached !== false) {
            return $cached;
        }

        $data = gzencode($this->builder->build($z, $x, $y), 6);
        if ($data === false) {
            throw new \RuntimeException('gzip selhal');
        }
        $this->write($path, $data);

        return $data;
    }

    private function write(string $path, string $data): void
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        // zápis přes dočasný soubor + rename je atomický – souběžný požadavek nikdy nepřečte půlku souboru
        $temp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($temp, $data);
        rename($temp, $path);
    }
}
