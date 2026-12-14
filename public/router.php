<?php

declare(strict_types=1);

/**
 * Router pro vestavěný server PHP (php -S). Statické soubory obslouží server sám,
 * vše ostatní (API, dlaždice) jde přes index.php.
 *
 * V produkci by stejnou roli hrál nginx/Apache s pravidlem „try_files $uri /index.php“.
 */

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

if ($path === '/') {
    $path = '/index.html';
}

$file = __DIR__ . $path;
if ($path !== '/index.php' && is_file($file)) {
    if ($path === '/index.html') {
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-cache');
        readfile($file);

        return true;
    }

    return false;
}

require __DIR__ . '/index.php';
