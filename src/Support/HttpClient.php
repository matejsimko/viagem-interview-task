<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * Minimální HTTP klient nad ext-curl – stačí na stahování souborů z ČÚZK.
 */
final class HttpClient
{
    private const USER_AGENT = 'parcely-jicin/1.0 (interview project)';

    public function exists(string $url): bool
    {
        $ch = $this->init($url);
        curl_setopt($ch, CURLOPT_NOBODY, true);
        curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        return $status === 200;
    }

    /**
     * Stáhne URL do souboru. Zapisuje nejdřív do .part, aby přerušené stažení nezůstalo jako „hotový“ soubor.
     */
    public function download(string $url, string $target): int
    {
        $partial = $target . '.part';
        $fh = fopen($partial, 'wb');
        if ($fh === false) {
            throw new RuntimeException("Nelze zapisovat do $partial");
        }

        $ch = $this->init($url);
        curl_setopt($ch, CURLOPT_FILE, $fh);
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        fclose($fh);

        if ($ok === false || $status !== 200) {
            @unlink($partial);
            throw new RuntimeException("Stažení $url selhalo (HTTP $status) $error");
        }

        rename($partial, $target);

        return (int) filesize($target);
    }

    private function init(string $url): \CurlHandle
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT => 600,
            CURLOPT_USERAGENT => self::USER_AGENT,
            CURLOPT_FAILONERROR => false,
        ]);

        return $ch;
    }
}
