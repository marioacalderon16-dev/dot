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
    'ip(): REMOTE_ADDR sin saltos; con n, la n-ésima XFF por la derecha; XFF falso' => function (): void {
        $r = fn (string $xff, string $remote = '10.0.0.1')
            => new Request('GET', '/', headers: ['x-forwarded-for' => $xff], remote: $remote);
        T::same('10.0.0.1', $r('1.1.1.1, 2.2.2.2')->ip());
        T::same('2.2.2.2', $r('6.6.6.6, 2.2.2.2')->ip(1));
        T::same('6.6.6.6', $r('6.6.6.6, 2.2.2.2')->ip(2));
        T::same('10.0.0.1', $r('1.1.1.1, no-es-ip')->ip(1));
        T::same('10.0.0.1', $r('2.2.2.2')->ip(3));
        T::same('::1', $r('', '::1')->ip(1));
        T::same('0.0.0.0', $r('basura', '')->ip(1));
        $saved = $_SERVER;
        try {
            $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/', 'REMOTE_ADDR' => '192.0.2.7'];
            T::same('192.0.2.7', Request::fromGlobals()->ip());
        } finally {
            $_SERVER = $saved;
        }
    },
    'ClientIp: con 0 saltos y X-Forwarded-For avisa una sola vez por instancia' => function (): void {
        $log = (string) tempnam(sys_get_temp_dir(), 'dot-ip');
        $old = ini_set('error_log', $log);
        try {
            $ip = new Dot\Http\ClientIp();
            $xff = new Request('GET', '/', headers: ['x-forwarded-for' => '6.6.6.6'], remote: '10.0.0.1');
            T::same(['10.0.0.1', '10.0.0.1'], [$ip($xff), $ip($xff)]);
            new Dot\Http\ClientIp(1)($xff);
            T::same(1, substr_count((string) file_get_contents($log), 'TRUST_PROXY_HOPS=0'));
        } finally {
            ini_set('error_log', (string) $old);
            unlink($log);
        }
    },
    'cabeceras insensibles a mayúsculas' => function (): void {
        $r = Request::create('GET', '/', headers: ['X-Api-Key' => 'k']);
        T::same(['k', 'k'], [$r->header('x-api-key'), $r->header('X-API-KEY')]);
    },
];
