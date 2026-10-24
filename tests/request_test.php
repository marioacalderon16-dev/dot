<?php

declare(strict_types=1);

use Dot\Fail;
use Dot\Http\Request;
use Dot\Cli\Testing\T;

$reason = fn (callable $fn) => ($e = T::throws(Fail::class, $fn)) instanceof Fail ? [$e->status, $e->details['reason'] ?? null] : [];

return [
    'create no toca superglobales' => function (): void {
        $_SERVER['REQUEST_URI'] = '/otra';
        $r = Request::create('post', '/users?page=2', ['name' => 'Ana']);
        T::same(['POST', '/users', ['page' => '2']], [$r->method, $r->path, $r->query]);
        T::same('application/json', $r->header('content-type'));
    },
    'json decodifica el body' => function (): void {
        T::same(['name' => 'Ana'], Request::create('POST', '/', ['name' => 'Ana'])->json());
        T::same([], Request::create('GET', '/')->json());
    },
    'sin content-type json no decodifica' => fn () => T::same([], new Request('POST', '/', body: '{"a":1}')->json()),
    'json inválido da 400 con motivo' => function () use ($reason): void {
        T::same([400, 'Syntax error'], $reason(fn () => new Request('POST', '/', [], ['content-type' => 'application/json'], '{mal')->json()));
    },
    'input exige un objeto' => function () use ($reason): void {
        T::same(400, $reason(fn () => Request::create('POST', '/', [1, 2])->input())[0] ?? null);
    },
    'input combina y los params ganan' => function (): void {
        $r = Request::create('POST', '/u?id=q&a=1', ['id' => 'json', 'b' => 2])->withParams(['id' => '7']);
        $input = $r->input();
        ksort($input);
        T::same(['a' => '1', 'b' => 2, 'id' => '7'], $input);
    },
    'withParams es inmutable' => function (): void {
        $r = Request::create('GET', '/');
        $r2 = $r->withParams(['id' => '1']);
        T::same([[], ['id' => '1']], [$r->params, $r2->params]);
        T::same('x', $r->withAttribute('user', 'x')->attribute('user'));
        T::same(null, $r->attribute('user'));
    },
    'cabeceras insensibles a mayúsculas' => function (): void {
        $r = Request::create('GET', '/', headers: ['X-Api-Key' => 'k']);
        T::same(['k', 'k'], [$r->header('x-api-key'), $r->header('X-API-KEY')]);
    },
];
