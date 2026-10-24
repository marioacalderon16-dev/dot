<?php

declare(strict_types=1);

use Dot\Auth\Jwt;
use Dot\Auth\User;
use Dot\Env;
use Dot\Cli\Testing\T;

const SECRET = 'una-clave-de-pruebas-de-32-bytes!';
$now = 1_000_000;
$jwt = new Jwt(SECRET, clock: fn () => $now);
$b64 = fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
/**
 * @param array<string, mixed> $header
 * @param array<string, mixed> $claims
 */
$forge = function (array $header, array $claims, string $secret = SECRET) use ($b64): string {
    $data = $b64(json_encode($header, JSON_THROW_ON_ERROR)) . '.' . $b64(json_encode($claims, JSON_THROW_ON_ERROR));
    return $data . '.' . $b64(hash_hmac('sha256', $data, $secret, true));
};
$hs = ['alg' => 'HS256', 'typ' => 'JWT'];
$reject = function (string $token, string $why, ?Jwt $with = null) use ($jwt): void {
    $e = T::throws(UnexpectedValueException::class, fn () => ($with ?? $jwt)->decode($token));
    T::same($why, $e->getMessage());
};

return [
    'ida y vuelta, ttl por defecto; extra no puede traer claims reservados' => function () use ($jwt, $now): void {
        $claims = $jwt->decode($jwt->issue(7, ['admin'], ['x' => 'y']));
        T::same(['x' => 'y', 'sub' => 7, 'roles' => ['admin'], 'iat' => $now, 'exp' => $now + 3600], $claims);
        T::same($now + 60, $jwt->decode($jwt->issue('u', ttl: 60))['exp']);
        T::throws(LogicException::class, fn () => $jwt->issue('u', ttl: 0));
        foreach (['sub', 'role', 'roles', 'iat', 'nbf', 'exp', 'iss', 'aud'] as $key) {
            $m = T::throws(LogicException::class, fn () => $jwt->issue('u', [], [$key => 'x']))->getMessage();
            T::same("claims reservados en \$extra: $key", $m);
        }
    },
    'none, HS384, RS256 y crit se rechazan' => function () use ($forge, $reject, $hs, $now): void {
        $ok = ['sub' => 1, 'exp' => $now + 10];
        foreach (['none', 'HS384', 'RS256'] as $alg) {
            $reject($forge(['alg' => $alg], $ok), 'alg no admitido');
        }
        $reject($forge([...$hs, 'crit' => ['exp']], $ok), 'crit no admitido');
        [$h, $p] = explode('.', $forge(['alg' => 'none'], $ok));
        $reject("$h.$p.", 'token mal formado');
    },
    'firma manipulada, secreto incorrecto, mal formado, con relleno o enorme' => function () use ($jwt, $reject, $forge, $hs, $now): void {
        [$h, $p, $s] = explode('.', $jwt->issue(1));
        $reject("$h.$p." . strrev($s), 'firma no válida');
        $other = new Jwt('otra-clave-distinta-de-32-bytes!!', clock: fn () => $now);
        $reject($forge($hs, ['sub' => 1, 'roles' => ['admin'], 'exp' => $now + 9]), 'firma no válida', $other);
        $reject("$h.$p.$s=", 'token mal formado');
        $reject("$h.$p", 'token mal formado');
        $reject('a.b.c.d', 'token mal formado');
        $reject("$h.$p.$s" . str_repeat('A', 8192), 'token mal formado');
        $reject("$h.e.$s", 'segmento no válido (base64url y objeto JSON)');
        $reject("$h.YWJj.$s", 'segmento no válido (base64url y objeto JSON)');
        $reject("$h.MQ.$s", 'segmento no válido (base64url y objeto JSON)');
    },
    'exp, nbf y sub' => function () use ($forge, $reject, $hs, $now, $jwt): void {
        $reject($forge($hs, ['sub' => 1]), 'exp ausente o no entero');
        $reject($forge($hs, ['sub' => 1, 'exp' => (string) ($now + 99)]), 'exp ausente o no entero');
        $reject($forge($hs, ['sub' => 1, 'exp' => $now - 30]), 'token caducado');
        T::same($now - 29, $jwt->decode($forge($hs, ['sub' => 1, 'exp' => $now - 29]))['exp']);
        $reject($forge($hs, ['sub' => 1, 'exp' => $now + 99, 'nbf' => $now + 31]), 'token aún no válido (nbf)');
        $reject($forge($hs, ['sub' => 1, 'exp' => $now + 99, 'nbf' => 'ya']), 'nbf no entero');
        foreach ([null, '', ['x'], 1.5] as $sub) {
            $reject($forge($hs, ['sub' => $sub, 'exp' => $now + 99]), 'sub ausente');
        }
        $reject($forge($hs, ['exp' => $now + 99]), 'sub ausente');
    },
    'iat: no entero o en el futuro se rechaza; dentro del margen vale' => function () use ($forge, $reject, $hs, $now, $jwt): void {
        $ok = ['sub' => 1, 'exp' => $now + 99];
        $reject($forge($hs, [...$ok, 'iat' => '1']), 'iat no entero');
        $reject($forge($hs, [...$ok, 'iat' => 1.5]), 'iat no entero');
        $reject($forge($hs, [...$ok, 'iat' => $now + 31]), 'iat en el futuro');
        T::same($now + 30, $jwt->decode($forge($hs, [...$ok, 'iat' => $now + 30]))['iat']);
        $reject($forge($hs, [...$ok, 'nbf' => 1.5]), 'nbf no entero');
    },
    'iss y aud' => function () use ($forge, $reject, $hs, $now): void {
        $strict = new Jwt(SECRET, 'dot', 'web', clock: fn () => $now);
        T::same(['dot', 'web'], array_values(array_intersect_key($strict->decode($strict->issue(1)), ['iss' => 1, 'aud' => 1])));
        $ok = ['sub' => 1, 'exp' => $now + 9, 'iss' => 'dot'];
        $reject($forge($hs, [...$ok, 'iss' => 'otro', 'aud' => 'web']), 'iss no válido', $strict);
        $reject($forge($hs, [...$ok, 'aud' => 'cli']), 'aud no válido', $strict);
        $reject($forge($hs, [...$ok, 'aud' => [['web']]]), 'aud no válido', $strict);
        T::same(['x', 'web'], $strict->decode($forge($hs, [...$ok, 'aud' => ['x', 'web']]))['aud']);
        foreach ([['k' => 'web'], ['x' => 'a', 'y' => 'web'], [1 => 'web'], ['web', 5], 5, true, null] as $aud) {
            $reject($forge($hs, [...$ok, 'aud' => $aud]), 'aud no válido', $strict);
        }
    },
    'fromEnv: secreto corto lanza fuera de debug y en debug avisa sin mostrarlo' => function (): void {
        $short = new Env(['JWT_SECRET' => 'cortito123', 'JWT_AUDIENCE' => 'app', 'JWT_TTL' => '60']);
        T::true(str_contains(T::throws(LogicException::class, fn () => Jwt::fromEnv($short))->getMessage(), '32 bytes'));
        $log = (string) tempnam(sys_get_temp_dir(), 'dot');
        $old = ini_set('error_log', $log);
        try {
            $jwt = Jwt::fromEnv($short, debug: true);
            $written = (string) file_get_contents($log);
            T::true(str_contains($written, '32 bytes') && !str_contains($written, 'cortito123'), $written);
            T::same('app', $jwt->decode($jwt->issue(1))['aud']);
        } finally {
            ini_set('error_log', (string) $old);
            unlink($log);
        }
        T::throws(LogicException::class, fn () => Jwt::fromEnv(new Env()));
        foreach (['0', '-5', 'abc'] as $ttl) {
            T::throws(LogicException::class, fn () => Jwt::fromEnv(new Env(['JWT_SECRET' => SECRET, 'JWT_TTL' => $ttl])));
        }
    },
    'User: role, roles, unión, basura e id string desde sub' => function (): void {
        T::same(['admin'], User::fromClaims(['sub' => 1, 'role' => 'admin'])->roles);
        T::same(['a', 'b'], User::fromClaims(['sub' => 1, 'roles' => ['a', 'b']])->roles);
        $u = User::fromClaims(['sub' => 'u1', 'role' => 'a', 'roles' => ['b', 'a', 3, null, ['x'], '']]);
        T::same(['u1', ['a', 'b']], [$u->id, $u->roles]);
        T::same(['42', []], [User::fromClaims(['sub' => 42, 'role' => 5])->id, User::fromClaims(['sub' => 1, 'roles' => 'x'])->roles]);
        T::throws(UnexpectedValueException::class, fn () => User::fromClaims(['id' => 9]));
        T::true($u->hasRole('z', 'b') && !$u->hasRole('z'));
        T::same(['u1', 'd'], [$u->claim('sub'), $u->claim('nope', 'd')]);
    },
];
