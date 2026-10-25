<?php

declare(strict_types=1);

use Dot\Cli\Testing\T;

require_once __DIR__ . '/support.php';

$current = ['current_password' => 'secreto-largo-1'];

return [
    'GET /me da 200 con {user} y 401 sin token' => function (): void {
        [$app] = authApp();
        [$id, $token] = register($app, 'ana@example.com');
        $r = call($app, 'GET', '/me', token: $token);
        T::same([200, $id], [$r->status, data($r, 'user', 'id')], $r->body);
        T::same(401, call($app, 'GET', '/me')->status);
        T::same(401, call($app, 'GET', '/me', token: 'no.es.jwt')->status);
    },
    'PATCH /me: email ajeno 409; contraseña o email sin current_password 422' => function () use ($current): void {
        [$app] = authApp();
        register($app, 'otro@example.com');
        [, $token] = register($app, 'ana@example.com');
        T::same(409, call($app, 'PATCH', '/me', ['email' => 'OTRO@example.com', ...$current], $token)->status);
        T::same(422, call($app, 'PATCH', '/me', ['password' => 'nueva-clave-larga'], $token)->status);
        T::same(422, call($app, 'PATCH', '/me', ['email' => 'nuevo@example.com'], $token)->status);
        $wrong = ['password' => 'nueva-clave-larga', 'current_password' => 'no-es-esta'];
        T::same(422, call($app, 'PATCH', '/me', $wrong, $token)->status);
        $r = call($app, 'PATCH', '/me', ['name' => 'Ana María', 'email' => 'ANA@example.com'], $token);
        T::same([200, 'Ana María', null], [$r->status, data($r, 'user', 'name'), data($r, 'token')], $r->body);
    },
    'cambiar la contraseña invalida el token viejo y devuelve uno nuevo' => function () use ($current): void {
        [$app] = authApp();
        [, $old] = register($app, 'ana@example.com');
        T::same(422, call($app, 'PATCH', '/me', ['password' => 'ana@example.com!!', ...$current], $old)->status);
        $r = call($app, 'PATCH', '/me', ['password' => 'nueva-clave-larga', ...$current], $old);
        T::same(200, $r->status, $r->body);
        T::same(401, call($app, 'GET', '/me', token: $old)->status);
        T::same(200, call($app, 'GET', '/me', token: text(data($r, 'token')))->status);
        T::true(token($app, 'ana@example.com', 'nueva-clave-larga') !== '');
    },
    'cambiar el email exige current_password, cierra sesiones y devuelve token' => function () use ($current): void {
        [$app] = authApp();
        [, $old] = register($app, 'ana@example.com');
        $r = call($app, 'PATCH', '/me', ['email' => 'Ana.Nueva@example.com', ...$current], $old);
        T::same([200, 'ana.nueva@example.com'], [$r->status, data($r, 'user', 'email')], $r->body);
        T::same(401, call($app, 'GET', '/me', token: $old)->status);
        T::same(200, call($app, 'GET', '/me', token: text(data($r, 'token')))->status);
        T::true(token($app, 'ana.nueva@example.com') !== '');
    },
];
