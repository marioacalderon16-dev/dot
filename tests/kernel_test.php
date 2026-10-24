<?php

declare(strict_types=1);

use Dot\Http\Request;
use Dot\Http\Response;
use Dot\Kernel;
use Dot\Routing\Router;
use Dot\Tests\T;

ini_set('error_log', '/dev/null');
$router = Router::fromDirectory(__DIR__ . '/fixtures/endpoints');
$kernel = new Kernel($router);
$error = fn (Response $r): mixed => is_array($d = $r->data()) && is_array($d['error'] ?? null) ? $d['error'] : null;

return [
    'devuelve la Response del handler' => function () use ($kernel): void {
        $r = $kernel->handle(Request::create('POST', '/users', ['name' => 'Ana']));
        T::same([201, ['name' => 'Ana']], [$r->status, $r->data()]);
    },
    'array → json' => function () use ($kernel): void {
        $r = $kernel->handle(Request::create('GET', '/users/7'));
        T::same([200, ['id' => '7'], 'application/json; charset=utf-8'], [$r->status, $r->data(), $r->header('content-type')]);
        T::same(204, $kernel->handle(Request::create('DELETE', '/users/7'))->status);
    },
    'Fail mapeado' => function () use ($kernel, $error): void {
        $r = $kernel->handle(Request::create('GET', '/teapot'));
        T::same([418, 'teapot'], [$r->status, ($error($r) ?? [])['code'] ?? null]);
        T::same(404, $kernel->handle(Request::create('GET', '/nada'))->status);
    },
    'Throwable → 500 oculta detalles' => function () use ($kernel): void {
        $r = $kernel->handle(Request::create('GET', '/boom'));
        T::same([500, ['error' => ['status' => 500, 'code' => 'internal_error', 'message' => 'Internal Server Error']]], [$r->status, $r->data()]);
    },
    'debug muestra detalles' => function () use ($router, $error): void {
        $e = $error(new Kernel($router, debug: true)->handle(Request::create('GET', '/boom')));
        $debug = is_array($e) && is_array($e['details'] ?? null) ? $e['details'] : [];
        T::same(['RuntimeException', 'secreto'], [$debug['exception'] ?? null, $debug['message'] ?? null]);
        T::true(is_array($debug['trace'] ?? null) && count($debug['trace']) <= 20);
    },
    'HEAD sin body' => function () use ($kernel): void {
        $r = $kernel->handle(Request::create('HEAD', '/users/1'));
        T::same([200, '', 'application/json; charset=utf-8'], [$r->status, $r->body, $r->header('content-type')]);
    },
    '100 peticiones alternas sin fuga de estado' => function () use ($kernel): void {
        for ($i = 0; $i < 100; $i++) {
            $r = $i % 2 === 0
                ? $kernel->handle(Request::create('GET', "/users/$i"))
                : $kernel->handle(Request::create('GET', "/posts/$i/comments/x?extra=1"));
            $expected = $i % 2 === 0 ? ['id' => (string) $i] : ['post' => (string) $i, 'id' => 'x', 'extra' => '1'];
            T::same($expected, $r->data(), "petición $i");
        }
    },
];
