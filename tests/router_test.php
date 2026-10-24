<?php

declare(strict_types=1);

use Dot\Fail;
use Dot\Routing\Router;
use Dot\Tests\T;

$router = Router::fromDirectory(__DIR__ . '/fixtures/endpoints');
$fail = fn (callable $fn) => ($e = T::throws(Fail::class, $fn)) instanceof Fail ? $e : throw new LogicException();
$broken = fn (string $dir) => T::throws(LogicException::class, fn () => Router::fromDirectory(__DIR__ . "/fixtures/$dir"))->getMessage();

return [
    'match estático' => fn () => T::same('/users', $router->match('GET', '/users')[0]->path),
    'params dinámicos' => function () use ($router): void {
        T::same(['post' => '3', 'id' => '9'], $router->match('GET', '/posts/3/comments/9')[1]);
        T::same(['id' => '5'], $router->match('DELETE', '/users/5')[1]);
    },
    'la estática gana a la dinámica' => fn () => T::same('/users/me', $router->match('GET', '/users/me')[0]->path),
    'barra final normalizada' => function () use ($router): void {
        T::same('/users', $router->match('GET', '/users/?x=1')[0]->path);
        T::same('/', $router->match('GET', '/')[0]->path);
    },
    'HEAD cae a GET' => fn () => T::same(['id' => '1'], $router->match('HEAD', '/users/1')[1]),
    '404' => fn () => T::same(404, $fail(fn () => $router->match('GET', '/nada'))->status),
    '405 con Allow' => function () use ($router, $fail): void {
        $e = $fail(fn () => $router->match('PUT', '/users/1'));
        T::same([405, ['allow' => 'DELETE, GET, HEAD']], [$e->status, $e->headers]);
    },
    'ignora archivos que empiezan por _' => fn () => T::same(9, iterator_count($router->endpoints())),
    'rutas que chocan lanzan' => function () use ($broken): void {
        $msg = $broken('duplicate');
        T::true(str_contains($msg, 'duplicate/a.php') && str_contains($msg, 'duplicate/b.php'), $msg);
    },
    'placeholder inválido lanza' => fn () => T::true(str_contains($m = $broken('badparam'), 'badparam/a.php: GET /users/{id'), $m),
    'placeholder repetido lanza' => fn () => T::true(str_contains($m = $broken('repeated'), 'repeated/a.php'), $m),
    'archivo que no devuelve Endpoint lanza' => function () use ($broken): void {
        $msg = $broken('invalid');
        T::true(str_contains($msg, 'invalid/bad.php devolvió int') && str_contains($msg, '¿falta return?'), $msg);
    },
    'param urlencoded decodificado' => fn () => T::same(['id' => 'a b/ñ'], $router->match('GET', '/users/a%20b%2F%C3%B1')[1]),
];
