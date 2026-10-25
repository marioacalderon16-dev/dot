<?php

declare(strict_types=1);

use Dot\Cli\Testing\T;

require_once __DIR__ . '/support.php';

$user = ['email' => 'ana@example.com', 'name' => 'Ana', 'password' => 'secreto-largo-1'];
$login = fn (string $password, string $email = 'ana@example.com') => ['email' => $email, 'password' => $password];

return [
    'register da 201 con user y token; repetido con otras mayúsculas, 409' => function () use ($user): void {
        [$app] = authApp();
        $r = call($app, 'POST', '/auth/register', $user);
        T::same(201, $r->status, $r->body);
        T::same(['ana@example.com', 'Bearer'], [data($r, 'user', 'email'), data($r, 'token_type')]);
        $again = call($app, 'POST', '/auth/register', [...$user, 'email' => ' ANA@Example.com ']);
        T::same(409, $again->status, $again->body);
    },
    'con AUTH_REGISTRATION=0, 403 antes incluso de validar' => function () use ($user): void {
        [$app] = authApp(['AUTH_REGISTRATION' => '0']);
        foreach ([$user, []] as $body) {
            $r = call($app, 'POST', '/auth/register', $body);
            T::same([403, 'registration_disabled'], [$r->status, data($r, 'error', 'code')]);
        }
    },
    'contraseña: mínimo 12, no común y sin el email dentro' => function () use ($user): void {
        [$app] = authApp();
        foreach (['corta-123', 'password1234', 'x-ana@example.com-x'] as $bad) {
            $r = call($app, 'POST', '/auth/register', [...$user, 'password' => $bad]);
            T::same(422, $r->status, "$bad: $r->body");
        }
    },
    'registro limitado por IP (AUTH_MAX_REGISTER) antes de calcular el hash' => function () use ($user): void {
        [$app, $db] = authApp(['AUTH_MAX_REGISTER' => '2']);
        T::same(201, call($app, 'POST', '/auth/register', [...$user, 'email' => 'a1@example.com'])->status);
        T::same(201, call($app, 'POST', '/auth/register', [...$user, 'email' => 'a2@example.com'])->status);
        $r = call($app, 'POST', '/auth/register', [...$user, 'email' => 'a3@example.com']);
        T::true($r->status === 429 && (int) $r->header('retry-after') >= 1, $r->body);
        T::same(2, $db->table('users')->count());
        $other = call($app, 'POST', '/auth/register', [...$user, 'email' => 'a3@example.com'], ip: '10.0.0.9');
        T::same(201, $other->status);
    },
    'login correcto: token Bearer, expires_in y el user sin hash' => function () use ($user, $login): void {
        [$app] = authApp();
        call($app, 'POST', '/auth/register', $user);
        $r = call($app, 'POST', '/auth/login', $login('secreto-largo-1', 'Ana@example.com'));
        T::same(200, $r->status, $r->body);
        $got = [data($r, 'token_type'), data($r, 'expires_in'), data($r, 'user', 'roles')];
        T::same(['Bearer', 3600, ['user']], $got);
        T::same(200, call($app, 'GET', '/me', token: text(data($r, 'token')))->status);
    },
    '401 idéntico con email inexistente y con contraseña mala' => function () use ($user, $login): void {
        [$app] = authApp();
        call($app, 'POST', '/auth/register', $user);
        $bad = call($app, 'POST', '/auth/login', $login('otra-cosa-mala'));
        $none = call($app, 'POST', '/auth/login', $login('otra-cosa-mala', 'nadie@example.com'));
        T::same([401, 'invalid_credentials'], [$bad->status, data($bad, 'error', 'code')]);
        T::same([$bad->status, $bad->headers, $bad->body], [$none->status, $none->headers, $none->body]);
    },
    'al límite: 2 fallos + acierto pasa; tras 3 fallos, 429 aunque acierte' => function () use ($user, $login): void {
        [$app, $db] = authApp();
        call($app, 'POST', '/auth/register', $user);
        $status = fn (string $pw) => call($app, 'POST', '/auth/login', $login($pw))->status;
        T::same([401, 401, 200], [$status('mala'), $status('mala'), $status('secreto-largo-1')]);
        T::same([401, 401, 401, 429, 429], [$status('mala'), $status('mala'), $status('mala'), $status('mala'),
            $status('secreto-largo-1')]);
        T::same(3, $db->table('auth_attempts')->where('k', 'like', 'p:%')->count(), 'nunca más de AUTH_MAX_PAIR');
        $r = call($app, 'POST', '/auth/login', $login('secreto-largo-1'));
        T::true((int) $r->header('retry-after') >= 1, 'Retry-After: ' . $r->header('retry-after'));
    },
    'e: saturado desde otras IPs no bloquea a la víctima desde una IP limpia' => function () use ($user, $login): void {
        [$app] = authApp(['AUTH_MAX_EMAIL' => '3']);
        call($app, 'POST', '/auth/register', $user);
        foreach (['10.0.0.1', '10.0.0.2', '10.0.0.3'] as $ip) {
            T::same(401, call($app, 'POST', '/auth/login', $login('mala'), ip: $ip)->status);
        }
        T::same(429, call($app, 'POST', '/auth/login', $login('secreto-largo-1'), ip: '10.0.0.1')->status);
        T::same(200, call($app, 'POST', '/auth/login', $login('secreto-largo-1'), ip: '192.0.2.50')->status);
        T::same(401, call($app, 'POST', '/auth/login', $login('mala'), ip: '10.0.0.4')->status);
    },
    'logout da 204 y cierra todas las sesiones' => function (): void {
        [$app] = authApp();
        [, $one] = register($app, 'ana@example.com');
        $two = token($app, 'ana@example.com');
        T::same(204, call($app, 'POST', '/auth/logout', token: $one)->status);
        T::same(401, call($app, 'GET', '/me', token: $one)->status);
        T::same(401, call($app, 'GET', '/me', token: $two)->status);
        T::same(401, call($app, 'POST', '/auth/logout')->status);
    },
    'auditoría: una línea por evento, sin email en claro ni contraseña' => function () use ($user, $login): void {
        [$app] = authApp();
        $log = logged(function () use ($app, $user, $login): void {
            call($app, 'POST', '/auth/register', $user);
            call($app, 'POST', '/auth/login', $login('contraseña-mala'));
            call($app, 'POST', '/auth/login', $login('secreto-largo-1'));
        });
        foreach (['register', 'login.fail', 'login.ok'] as $event) {
            T::same(1, preg_match("~dot\\.auth evento=$event user=[0-9a-f]{32} ip=127\\.0\\.0\\.1~", $log), $log);
        }
        T::true(!str_contains($log, 'ana@') && !str_contains($log, 'secreto') && !str_contains($log, 'mala'), $log);
    },
];
