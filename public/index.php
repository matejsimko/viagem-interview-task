<?php

declare(strict_types=1);

use App\Application;
use App\Config;
use App\Http\Response;

require dirname(__DIR__) . '/vendor/autoload.php';

$config = Config::fromEnvironment();
if (!is_file($config->databasePath())) {
    Response::error('Databáze neexistuje. Spusť: composer data', 503)->send();
    exit;
}

(new Application($config))
    ->handle($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/')
    ->send();
