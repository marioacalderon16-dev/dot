<?php

declare(strict_types=1);

use Dot\Cli\Testing\T;
use Dot\Db\Db;
use Dot\Db\Migrator;
use Dot\Env;
use Dot\Http\Request;
use Dot\Http\Response;
use Dot\Kernel;

ini_set('error_log', '/dev/null'); // la auditoría escribe en error_log; logged() la captura cuando hace falta

/**
 * Kernel sobre SQLite en memoria ya migrado, con AUTH_MAX_PAIR=3.
 *
 * @param array<string, string> $env
 * @return array{Kernel, Db}
 */
function authApp(array $env = []): array
{
    $root = dirname(__DIR__);
    $db = Db::memory();
    new Migrator($db, "$root/database/migrations")->run();
    $vars = ['JWT_SECRET' => bin2hex(random_bytes(32)), 'AUTH_MAX_PAIR' => '3', 'AUTH_REGISTRATION' => '1', ...$env];
    $services = ['env' => new Env($vars), 'db' => $db];
    return [Kernel::boot($root, services: $services, freshRoutes: true, cache: false), $db];
}

/**
 * Además comprueba que ninguna respuesta filtra un hash de contraseña.
 *
 * @param array<mixed>|null $json
 */
function call(
    Kernel $app, string $method, string $uri, ?array $json = null, ?string $token = null, string $ip = '127.0.0.1',
): Response {
    $headers = $token === null ? [] : ['Authorization' => "Bearer $token"];
    $r = Request::create($method, $uri, $json, $headers);
    $r = new Request($r->method, $r->path, $r->query, $r->headers, $r->body, remote: $ip);
    $response = $app->handle($r);
    $leak = preg_match('~password_hash|\$argon2|\$2y\$~', $response->body) === 1;
    T::true(!$leak, "$method $uri filtra un hash: $response->body");
    return $response;
}

/** @return array{string, string} id y token de un usuario recién registrado */
function register(Kernel $app, string $email, string $password = 'secreto-largo-1', string $ip = '127.0.0.1'): array
{
    $body = ['email' => $email, 'name' => 'Ana', 'password' => $password];
    $data = call($app, 'POST', '/auth/register', $body, ip: $ip)->data();
    $id = is_array($data) && is_array($data['user'] ?? null) ? $data['user']['id'] ?? '' : '';
    $token = is_array($data) ? $data['token'] ?? '' : '';
    return [is_string($id) ? $id : '', is_string($token) ? $token : ''];
}

/** registra y promueve a admin en la DB; el token de registro ya vale porque verify() lee los roles de la DB */
function admin(Kernel $app, Db $db, string $email): string
{
    [, $token] = register($app, $email);
    $db->table('users')->where('email', $email)->update(['roles' => '["user","admin"]']);
    return $token;
}

function token(Kernel $app, string $email, string $password = 'secreto-largo-1', string $ip = '127.0.0.1'): string
{
    $data = call($app, 'POST', '/auth/login', ['email' => $email, 'password' => $password], ip: $ip)->data();
    $token = is_array($data) ? $data['token'] ?? '' : '';
    return is_string($token) ? $token : '';
}

function text(mixed $v): string { return is_scalar($v) ? (string) $v : ''; }

function data(Response $r, string ...$keys): mixed
{
    $v = $r->data();
    foreach ($keys as $k) {
        $v = is_array($v) ? $v[$k] ?? null : null;
    }
    return $v;
}

/**
 * Ejecuta $fn con error_log redirigido a un archivo temporal y devuelve lo que se escribió.
 */
function logged(Closure $fn): string
{
    $file = (string) tempnam(sys_get_temp_dir(), 'dot-audit');
    $old = ini_set('error_log', $file);
    try {
        $fn();
        return (string) file_get_contents($file);
    } finally {
        ini_set('error_log', (string) $old);
        unlink($file);
    }
}
