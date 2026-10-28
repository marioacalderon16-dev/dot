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
        $last = array_last(mailbox()->sent());
        T::same(['ana@example.com', 'Tu contraseña ha cambiado'], [$last?->to, $last?->subject]);
    },
    'cambiar el email: queda pendiente, el actual sigue valiendo y el enlace al nuevo lo aplica' => function () use (
        $current,
    ): void {
        [$app, , $mail] = authApp();
        [, $old] = register($app, 'ana@example.com');
        $r = call($app, 'PATCH', '/me', ['email' => 'Ana.Nueva@example.com', ...$current], $old);
        $got = [$r->status, data($r, 'user', 'email'), data($r, 'user', 'pending_email'), data($r, 'token')];
        T::same([200, 'ana@example.com', 'ana.nueva@example.com', null], $got, $r->body);
        $sent = array_map(fn ($m) => [$m->to, $m->subject], array_slice($mail->sent(), -2));
        T::same([['ana.nueva@example.com', 'Confirma tu nuevo email'],
            ['ana@example.com', 'Se pidió cambiar el email de tu cuenta']], $sent);
        T::true(str_contains($mail->sent()[1]->text, 'https://front.test/email?x=1#token='));
        T::same(200, call($app, 'GET', '/me', token: $old)->status, 'hasta confirmar, nada cambia');
        T::true(token($app, 'ana@example.com') !== '');
        $token = mailToken('ana.nueva@example.com', 'Confirma tu nuevo email');
        $c = call($app, 'POST', '/auth/email/confirm', ['token' => $token]);
        T::same([200, 'ana.nueva@example.com', null], [$c->status, data($c, 'user', 'email'),
            data($c, 'user', 'pending_email')], $c->body);
        T::true(is_int(data($c, 'user', 'email_verified_at')));
        T::same(401, call($app, 'GET', '/me', token: $old)->status, 'confirmar cierra las sesiones');
        T::same(400, call($app, 'POST', '/auth/email/confirm', ['token' => $token])->status, 'un solo uso');
        T::true(token($app, 'ana.nueva@example.com') !== '' && token($app, 'ana@example.com') === '');
    },
    'confirmar un email que otro registró entretanto: 409 y el enlace sigue sirviendo' => function () use (
        $current,
    ): void {
        [$app, $db] = authApp();
        [, $old] = register($app, 'ana@example.com');
        call($app, 'PATCH', '/me', ['email' => 'nueva@example.com', ...$current], $old);
        $token = mailToken('nueva@example.com', 'Confirma tu nuevo email');
        register($app, 'nueva@example.com');
        T::same(409, call($app, 'POST', '/auth/email/confirm', ['token' => $token])->status);
        T::same(1, $db->table('auth_tokens')->where('kind', 'email_change')->count());
    },
];
