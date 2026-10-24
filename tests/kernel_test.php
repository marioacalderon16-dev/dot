<?php

declare(strict_types=1);

use Dot\Http\Request;
use Dot\Http\Response;
use Dot\Kernel;
use Dot\Endpoint;
use Dot\Routing\Router;
use Dot\Tests\Fixture\Stamp;
use Dot\Cli\Testing\T;
use Dot\Validation\Validator;

ini_set('error_log', '/dev/null');
$router = Router::fromDirectory(__DIR__ . '/fixtures/endpoints');
$kernel = new Kernel($router, new Validator());
$validated = Router::fromDirectory(__DIR__ . '/fixtures/validation', prepare: fn (Endpoint $e) => $e->compile(new Validator()));
$app = new Kernel($validated, new Validator());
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
        $e = $error(new Kernel($router, new Validator(), debug: true)->handle(Request::create('GET', '/boom')));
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
    'closure recibe validados y Request' => function () use ($app): void {
        $r = $app->handle(Request::create('POST', '/signup?age=20', ['email' => 'a@b.co', 'extra' => 1]));
        T::same([200, ['input' => ['email' => 'a@b.co', 'age' => 20], 'path' => '/signup']], [$r->status, $r->data()]);
    },
    'acción recibe datos y user null' => function () use ($app): void {
        $r = $app->handle(Request::create('POST', '/action', ['name' => ' Ana ', 'otro' => 1]));
        T::same(['data' => ['name' => 'Ana', 'admin' => false], 'user' => null], $r->data());
    },
    'sin reglas quita _*' => fn () => T::same(['a' => '1'], $app->handle(Request::create('GET', '/raw?a=1&_token=x'))->data()),
    'forma del 422' => function () use ($app): void {
        $r = $app->handle(Request::create('POST', '/signup', ['email' => 'nope', 'age' => '15']));
        T::same([422, ['error' => ['status' => 422, 'code' => 'invalid', 'message' => 'Los datos enviados no son válidos', 'details' => [
            'email' => ['El campo email debe ser un email válido'], 'age' => ['El campo age debe ser al menos 18'],
        ]]]], [$r->status, $r->data()]);
    },
    'orden de stages' => function () use ($validated): void {
        $kernel = new Kernel($validated, new Validator(), stages: [new Stamp('a'), new Stamp('b')]);
        $data = $kernel->handle(Request::create('POST', '/through', ['name' => 'x']))->data();
        T::same(['a', 'b', 'closure', 'stamp'], is_array($data) ? $data['trace'] : null);
    },
    'through con closure' => function () use ($app): void {
        $data = $app->handle(Request::create('POST', '/through', ['name' => ' Ana ', 'x' => 1]))->data();
        T::same(['trace' => ['closure', 'stamp'], 'input' => ['name' => 'Ana']], $data);
    },
    'through corre antes del 422' => fn () => T::same(403, $app->handle(Request::create('GET', '/stop'))->status),
    'through con class-string' => fn () => T::same(422, $app->handle(Request::create('POST', '/through', []))->status),
    'middleware que corta la cadena' => function () use ($app): void {
        $r = $app->handle(Request::create('GET', '/stop'));
        T::same([403, ['cortado' => true]], [$r->status, $r->data()]);
    },
    'dos peticiones seguidas sin fuga' => function () use ($app): void {
        $a = $app->handle(Request::create('POST', '/through', ['name' => 'uno']))->data();
        $b = $app->handle(Request::create('POST', '/through', ['name' => 'dos']))->data();
        T::same([['closure', 'stamp'], ['name' => 'dos']], [is_array($a) ? $a['trace'] : null, is_array($b) ? $b['input'] : null]);
    },
];
