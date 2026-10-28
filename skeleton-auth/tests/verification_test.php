<?php

declare(strict_types=1);

use App\Actions\Register;
use App\Auth\AuthMail;
use Dot\Cli\Testing\T;
use Dot\Db\Db;
use Dot\Db\Migrator;
use Dot\Env;

require_once __DIR__ . '/support.php';

$user = ['email' => 'ana@example.com', 'name' => 'Ana', 'password' => 'secreto-largo-1'];
$login = fn (string $password = 'secreto-largo-1') => ['email' => 'ana@example.com', 'password' => $password];
$reset = 'Restablece tu contraseña';

return [
    'registro: 202 genérico y enlace de verificación al email, sin token en la respuesta' => function () use (
        $user,
    ): void {
        [$app, $db, $mail] = authApp();
        $r = call($app, 'POST', '/auth/register', $user);
        T::same([202, Register::CHECK_MAIL, null], [$r->status, data($r, 'message'), data($r, 'token')], $r->body);
        T::same(1, count($mail->sent()));
        $token = mailToken('ana@example.com');
        T::true(strlen($token) === 43 && str_contains($mail->sent()[0]->text, 'https://front.test/verify#token='));
        T::true(!str_contains($r->body, $token));
        T::same(null, $db->table('users')->value('email_verified_at'));
    },
    'registro duplicado: el mismo 202, sin otro usuario ni correo' => function () use ($user): void {
        [$app, $db, $mail] = authApp();
        $first = call($app, 'POST', '/auth/register', $user);
        $again = call($app, 'POST', '/auth/register', [...$user, 'email' => ' ANA@Example.com ', 'name' => 'Otra']);
        T::same([$first->status, $first->headers, $first->body], [$again->status, $again->headers, $again->body]);
        T::same([1, 1], [$db->table('users')->count(), count($mail->sent())]);
    },
    'login sin verificar: 403 email_not_verified solo con la contraseña buena; con la mala, 401' => function () use (
        $user, $login,
    ): void {
        [$app] = authApp();
        call($app, 'POST', '/auth/register', $user);
        $r = call($app, 'POST', '/auth/login', $login());
        T::same([403, 'email_not_verified', null], [$r->status, data($r, 'error', 'code'), data($r, 'token')]);
        T::same(401, call($app, 'POST', '/auth/login', $login('otra-cosa-mala'))->status);
        foreach ([1, 2, 3, 4] as $_) {
            T::same(403, call($app, 'POST', '/auth/login', $login())->status, 'el 403 cuenta como acierto');
        }
    },
    'verify: pide la contraseña; mala, 400 sin gastar el enlace; buena, verifica y el login entra' => function () use (
        $user, $login,
    ): void {
        [$app] = authApp();
        call($app, 'POST', '/auth/register', $user);
        $bad = call($app, 'POST', '/auth/verify', ['token' => mailToken('ana@example.com'), 'password' => 'otra-mala']);
        T::same([400, 'invalid_token'], [$bad->status, data($bad, 'error', 'code')]);
        T::true(str_contains(text(data($bad, 'error', 'message')), 'si ya verificaste tu email, inicia sesión'));
        $r = verify($app, 'ana@example.com');
        T::true(is_int(data($r, 'user', 'email_verified_at')), $r->body);
        T::same(200, call($app, 'POST', '/auth/login', $login())->status);
    },
    'verify: token reutilizado, caducado, de otro tipo o inventado da 400 invalid_token' => function () use (
        $user, $reset,
    ): void {
        [$app, $db] = authApp();
        call($app, 'POST', '/auth/register', $user);
        $token = mailToken('ana@example.com');
        $bad = fn (string $t) => call($app, 'POST', '/auth/verify', ['token' => $t, 'password' => $user['password']]);
        call($app, 'POST', '/auth/password/forgot', ['email' => 'ana@example.com']);
        T::same(400, $bad(mailToken('ana@example.com', $reset))->status, 'un token reset no verifica');
        $wrong = call($app, 'POST', '/auth/password/reset', ['token' => $token, 'password' => 'nueva-clave-larga']);
        T::same(400, $wrong->status, 'ni uno verify cambia la contraseña');
        $db->table('auth_tokens')->where('kind', 'verify')->update(['expires_at' => time() - 1]);
        T::same([400, 'invalid_token'], [$bad($token)->status, data($bad($token), 'error', 'code')]);
        $db->table('auth_tokens')->where('kind', 'verify')->update(['expires_at' => time() + 60]);
        T::same(200, $bad($token)->status);
        T::same(400, $bad($token)->status, 'un solo uso');
        T::same(400, $bad('inventado')->status);
    },
    'verify/request: 202 siempre; correo solo a una cuenta sin verificar' => function () use ($user): void {
        [$app, , $mail] = authApp();
        $ask = fn (string $email) => call($app, 'POST', '/auth/verify/request', ['email' => $email]);
        $none = $ask('nadie@example.com');
        T::same([202, 0], [$none->status, count($mail->sent())]);
        call($app, 'POST', '/auth/register', $user);
        $old = mailToken('ana@example.com');
        T::same([$none->status, $none->body], [$ask('ana@example.com')->status, $ask('ana@example.com')->body]);
        T::same(3, count($mail->sent()));
        $stale = call($app, 'POST', '/auth/verify', ['token' => $old, 'password' => $user['password']]);
        T::same(400, $stale->status, 'el nuevo anula el anterior');
        verify($app, 'ana@example.com');
        $ask('ana@example.com');
        T::same(3, count($mail->sent()), 'ya verificada: sin correo');
    },
    'forgot + reset: contraseña nueva, sesiones cerradas, enlace gastado y email verificado' => function () use (
        $reset, $login,
    ): void {
        [$app, $db, $mail] = authApp();
        [, $session] = register($app, 'ana@example.com');
        $db->table('users')->updateAll(['email_verified_at' => null]);
        $none = call($app, 'POST', '/auth/password/forgot', ['email' => 'nadie@example.com']);
        $r = call($app, 'POST', '/auth/password/forgot', ['email' => 'ANA@example.com']);
        T::same([202, $none->body, 2], [$r->status, $r->body, count($mail->sent())]);
        $token = mailToken('ana@example.com', $reset);
        T::true(str_contains(text(array_last($mail->sent())?->text), 'http://localhost:5173/reset#token='));
        $r = call($app, 'POST', '/auth/password/reset', ['token' => $token, 'password' => 'nueva-clave-larga']);
        T::same([200, null], [$r->status, data($r, 'token')], $r->body);
        T::same(401, call($app, 'GET', '/me', token: $session)->status);
        T::same('2', text($db->table('users')->value('token_version')), 'bump(): todas las sesiones cerradas');
        T::same(401, call($app, 'POST', '/auth/login', $login())->status);
        T::same(200, call($app, 'POST', '/auth/login', $login('nueva-clave-larga'))->status, 'verificado al resetear');
        T::same('Tu contraseña ha cambiado', array_last($mail->sent())?->subject, 'aviso tras el reset');
        // dos resets seguidos con el mismo enlace: el segundo da 400
        $again = call($app, 'POST', '/auth/password/reset', ['token' => $token, 'password' => 'otra-clave-larga']);
        T::same([400, 'invalid_token'], [$again->status, data($again, 'error', 'code')]);
    },
    'reset con contraseña débil: 422 y el enlace sigue sirviendo' => function () use ($reset): void {
        [$app] = authApp();
        register($app, 'ana@example.com');
        call($app, 'POST', '/auth/password/forgot', ['email' => 'ana@example.com']);
        $token = mailToken('ana@example.com', $reset);
        foreach (['password1234', 'xx-ana@example.com'] as $weak) {
            $r = call($app, 'POST', '/auth/password/reset', ['token' => $token, 'password' => $weak]);
            T::same(422, $r->status, "$weak: $r->body");
        }
        $ok = call($app, 'POST', '/auth/password/reset', ['token' => $token, 'password' => 'nueva-clave-larga']);
        T::same(200, $ok->status, $ok->body);
    },
    'forgot: pasado AUTH_MAX_MAIL, 202 sin correo (nadie bloquea a la víctima); por IP, 429' => function (): void {
        [$app, , $mail] = authApp(['AUTH_MAX_MAIL' => '2', 'AUTH_MAX_MAIL_IP' => '4']);
        register($app, 'ana@example.com');
        $ask = fn (string $email, string $ip = '127.0.0.1') => call($app, 'POST', '/auth/password/forgot',
            ['email' => $email], ip: $ip)->status;
        T::same([202, 202, 202], [$ask('ana@example.com'), $ask('ana@example.com'), $ask('ana@example.com')]);
        T::same(202, $ask('ana@example.com', '10.0.0.1'), 'por email, desde cualquier IP');
        T::same(3, count($mail->sent()), 'solo los 2 primeros envían');
        T::same([202, 429], [$ask('b@example.com'), $ask('c@example.com')]);
    },
    'ningún token en claro en respuestas ni en la auditoría, que registra los eventos nuevos' => function () use (
        $user, $reset,
    ): void {
        [$app] = authApp();
        $bodies = '';
        $log = logged(function () use ($app, $user, $reset, &$bodies): void {
            $bodies .= call($app, 'POST', '/auth/register', $user)->body;
            $bodies .= call($app, 'POST', '/auth/verify/request', ['email' => 'ana@example.com'])->body;
            $bodies .= verify($app, 'ana@example.com')->body;
            $bodies .= call($app, 'POST', '/auth/password/forgot', ['email' => 'ana@example.com'])->body;
            $body = ['token' => mailToken('ana@example.com', $reset), 'password' => 'nueva-clave-larga'];
            $bodies .= call($app, 'POST', '/auth/password/reset', $body)->body;
        });
        foreach (['verify_request', 'verified', 'forgot', 'reset'] as $event) {
            T::same(1, preg_match("~dot\\.auth evento=$event user=[0-9a-f]{32} ~", $log), $log);
        }
        foreach (mailbox()->sent() as $m) {
            preg_match('~token=([^\s&]+)~', $m->text, $t);
            $token = $t[1] ?? '';
            T::true($token === '' || !str_contains($bodies . $log, $token), "token visible: $token");
        }
        T::true(!str_contains($log, 'ana@'), $log);
    },
    'AUTH_*_URL: https (http solo en localhost) con {token}, o LogicException al arrancar' => function (): void {
        $mailer = mailbox(authApp()[2]);
        $bad = ['', 'ftp://x.test/{token}', 'https://x.test/verify', 'javascript:{token}',
            'http://front.test/#t={token}', 'https://x.test/#t={token}{token}', 'https:///#t={token}'];
        foreach ($bad as $url) {
            T::throws(LogicException::class, fn () => authApp(['AUTH_RESET_URL' => $url]));
        }
        $good = ['https://x.test/v#t={token}', 'http://localhost:5173/#t={token}', 'http://127.0.0.1/v?t={token}'];
        foreach ($good as $url) {
            AuthMail::check(new Env(array_fill_keys(['AUTH_VERIFY_URL', 'AUTH_RESET_URL', 'AUTH_EMAIL_URL'], $url)));
        }
        $ok = new AuthMail($mailer, new Env(['AUTH_VERIFY_URL' => 'https://x.test/v#t={token}']));
        ($ok->verify('a@example.com', 'a/b'))();
        T::true(str_contains(text(array_last($mailer->sent())?->text), 'https://x.test/v#t=a%2Fb'));
    },
    'bin/admin.php: el admin creado y el promovido quedan verificados' => function (): void {
        $root = dirname(__DIR__);
        $file = (string) tempnam(sys_get_temp_dir(), 'dot-admin');
        try {
            $db = Db::fromUrl("sqlite:$file");
            new Migrator($db, "$root/database/migrations")->run();
            $db->table('users')->insert(['id' => 'u1', 'email' => 'ana@example.com', 'name' => 'Ana',
                'password_hash' => 'x', 'roles' => '["user"]', 'created_at' => 1, 'updated_at' => 1]);
            foreach ([['root@example.com'], ['ana@example.com', '--promote']] as $args) {
                $cmd = [PHP_BINARY, "$root/bin/admin.php", ...$args];
                $env = ['DATABASE_URL' => "sqlite:$file", 'PATH' => (string) getenv('PATH')];
                $p = proc_open($cmd, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $root, $env);
                is_resource($p) || throw new RuntimeException('proc_open falló');
                fwrite($pipes[0], "una-clave-muy-larga\n");
                fclose($pipes[0]);
                $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
                T::same(0, proc_close($p), $out);
            }
            T::same(0, $db->table('users')->whereNull('email_verified_at')->count());
        } finally {
            unlink($file);
        }
    },
];
