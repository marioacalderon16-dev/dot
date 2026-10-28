<?php

declare(strict_types=1);

use App\Auth\Users;
use Dot\Cli\Testing\T;
use Dot\Db\Db;
use Dot\Db\Migrator;
use Dot\Env;
use Dot\Http\Request;
use Dot\Http\Response;
use Dot\Kernel;
use Dot\Mail\LogMailer;
use Dot\Mail\Mailer;

ini_set('error_log', '/dev/null'); // la auditoría escribe en error_log; logged() la captura cuando hace falta

/**
 * Kernel sobre SQLite en memoria ya migrado, con AUTH_MAX_PAIR=3 y un LogMailer en un archivo temporal como servicio
 * `mailer` (también en mailbox(), para los helpers), salvo que se pase otro $mailer.
 *
 * @param array<string, string> $env
 * @return array{Kernel, Db, LogMailer}
 */
function authApp(array $env = [], ?Mailer $mailer = null): array
{
    $root = dirname(__DIR__);
    $db = Db::memory();
    new Migrator($db, "$root/database/migrations")->run();
    $vars = ['JWT_SECRET' => bin2hex(random_bytes(32)), 'AUTH_MAX_PAIR' => '3', 'AUTH_REGISTRATION' => '1',
        'AUTH_VERIFY_URL' => 'https://front.test/verify#token={token}',
        'AUTH_RESET_URL' => 'http://localhost:5173/reset#token={token}',
        'AUTH_EMAIL_URL' => 'https://front.test/email?x=1#token={token}', ...$env];
    $file = (string) tempnam(sys_get_temp_dir(), 'dot-mail');
    register_shutdown_function(static fn () => is_file($file) && unlink($file));
    $log = mailbox(new LogMailer($file));
    $services = ['env' => new Env($vars), 'db' => $db, 'mailer' => $mailer ?? $log];
    return [Kernel::boot($root, services: $services, freshRoutes: true, cache: false), $db, $log];
}

/** el LogMailer del último authApp() */
function mailbox(?LogMailer $set = null): LogMailer
{
    static $current = null;
    $current = $set ?? $current;
    return $current instanceof LogMailer ? $current : throw new LogicException('Llama antes a authApp()');
}

/** el token del último correo $subject enviado a $to, sacado del enlace; '' si no hay */
function mailToken(string $to, string $subject = 'Confirma tu email'): string
{
    $mails = array_filter(mailbox()->sent(), fn ($m) => $m->to === $to && $m->subject === $subject);
    $last = array_last($mails);
    $found = $last !== null && preg_match('~token=([^\s&]+)~', $last->text, $m) === 1;
    return $found ? rawurldecode($m[1]) : '';
}

/**
 * Además comprueba que ninguna respuesta filtra un hash de contraseña, y ejecuta las tareas after() (correos), como
 * haría emit() tras enviar.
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
    $response->runAfter();
    return $response;
}

/** @return array{string, string} id y token de un usuario recién registrado, verificado con el enlace del correo */
function register(Kernel $app, string $email, string $password = 'secreto-largo-1', string $ip = '127.0.0.1'): array
{
    $body = ['email' => $email, 'name' => 'Ana', 'password' => $password];
    $status = call($app, 'POST', '/auth/register', $body, ip: $ip)->status;
    T::same(202, $status, "registro de $email");
    verify($app, $email, $password, $ip);
    $r = call($app, 'POST', '/auth/login', ['email' => $email, 'password' => $password], ip: $ip);
    return [text(data($r, 'user', 'id')), text(data($r, 'token'))];
}

/** abre el último enlace de verificación enviado a $email, con la contraseña de la cuenta */
function verify(Kernel $app, string $email, string $password = 'secreto-largo-1', string $ip = '127.0.0.1'): Response
{
    $body = ['token' => mailToken(Users::normalize($email)), 'password' => $password];
    $r = call($app, 'POST', '/auth/verify', $body, ip: $ip);
    T::same(200, $r->status, $r->body);
    return $r;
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
