<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Http\Response;
use App\Http\Router;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    public function testDispatchesNamedParamsAndQuery(): void
    {
        $router = new Router();
        $router->get('/api/parcely/{id}', static fn (array $p, array $q): Response => Response::json([
            'id' => $p['id'],
            'format' => $q['format'] ?? null,
        ]));

        $res = $router->dispatch('GET', '/api/parcely/12345', ['format' => 'csv']);

        self::assertSame(200, $res->status);
        self::assertSame(['id' => '12345', 'format' => 'csv'], json_decode($res->body, true));
    }

    public function testHeadAllowedOnGetRoutes(): void
    {
        $router = new Router();
        $router->get('/api/okres', static fn (): Response => Response::json(['ok' => true]));

        $res = $router->dispatch('HEAD', '/api/okres', []);

        self::assertSame(200, $res->status);
    }

    public function testMethodNotAllowedAndNotFound(): void
    {
        $router = new Router();
        $router->get('/api/okres', static fn (): Response => Response::json(['ok' => true]));

        self::assertSame(405, $router->dispatch('POST', '/api/okres', [])->status);
        self::assertSame(404, $router->dispatch('GET', '/api/neexistuje', [])->status);
    }
}
