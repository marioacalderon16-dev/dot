<?php

declare(strict_types=1);

use Dot\Cli\Testing\T;
use Dot\Http\Request;
use Dot\Mail\MailError;
use Dot\Mail\Mailer;
use Dot\Mail\Message;

require_once __DIR__ . '/support.php';

/** mailer que siempre falla, con el cuerpo (y el token) en el mensaje de error */
final class BrokenMailer implements Mailer
{
    public function send(Message $message): void { throw new MailError("smtp caído: $message->text"); }
}

return [
    'pre-hijack: quien registra el email de otro no logra activarlo; la víctima entra con reset' => function (): void {
        [$app] = authApp();
        $attacker = ['email' => 'victima@example.com', 'name' => 'X', 'password' => 'clave-del-atacante'];
        call($app, 'POST', '/auth/register', $attacker);
        $link = ['token' => mailToken('victima@example.com'), 'password' => 'clave-de-la-victima'];
        T::same(400, call($app, 'POST', '/auth/verify', $link)->status, 'la víctima no sabe la otra contraseña');
        call($app, 'POST', '/auth/password/forgot', ['email' => 'victima@example.com']);
        $reset = ['token' => mailToken('victima@example.com', 'Restablece tu contraseña'),
            'password' => 'clave-de-la-victima'];
        T::same(200, call($app, 'POST', '/auth/password/reset', $reset)->status);
        T::true(token($app, 'victima@example.com', 'clave-de-la-victima') !== '', 'la víctima queda dentro');
        $old = ['email' => 'victima@example.com', 'password' => 'clave-del-atacante'];
        T::same(401, call($app, 'POST', '/auth/login', $old)->status, 'la del atacante ya no sirve');
        T::same(400, call($app, 'POST', '/auth/verify', [...$link, 'password' => 'clave-del-atacante'])->status,
            'el reset anula el enlace de verificación');
    },
    'el correo sale en runAfter(), no en handle()' => function (): void {
        [$app, , $mail] = authApp();
        register($app, 'ana@example.com');
        $before = count($mail->sent());
        $r = $app->handle(Request::create('POST', '/auth/password/forgot', ['email' => 'ana@example.com']));
        T::same([202, $before], [$r->status, count($mail->sent())]);
        $r->runAfter();
        T::same($before + 1, count($mail->sent()));
    },
    'un mailer que falla no cambia ni el estado ni la respuesta, y el log no lleva el token' => function (): void {
        [$app, $db] = authApp(mailer: new BrokenMailer());
        $responses = [];
        $log = logged(function () use ($app, &$responses): void {
            $body = ['email' => 'ana@example.com', 'name' => 'Ana', 'password' => 'secreto-largo-1'];
            $responses = [call($app, 'POST', '/auth/register', $body),
                call($app, 'POST', '/auth/register', [...$body, 'email' => 'otro@example.com']),
                call($app, 'POST', '/auth/password/forgot', ['email' => 'ana@example.com']),
                call($app, 'POST', '/auth/password/forgot', ['email' => 'nadie@example.com']),
                call($app, 'POST', '/auth/verify/request', ['email' => 'ana@example.com']),
                call($app, 'POST', '/auth/verify/request', ['email' => 'nadie@example.com'])];
        });
        $pairs = array_map(fn ($r) => [$r->status, $r->body], $responses);
        T::same([$pairs[0], $pairs[2], $pairs[4]], [$pairs[1], $pairs[3], $pairs[5]], 'mismo 202 con y sin cuenta');
        $count = fn (string $kind) => $db->table('auth_tokens')->where('kind', $kind)->count();
        T::same([2, 1, 2], [$db->table('users')->count(), $count('reset'), $count('verify')], 'el estado no cambia');
        T::true(str_contains($log, 'dot.auth correo «Restablece tu contraseña» falló: Dot\Mail\MailError'), $log);
        T::same(0, preg_match('~token=(?!\*\*\*)[\w-]{20,}~', $log), $log);
    },
    'admin cambia el email: pendiente, enlace al nuevo, aviso al viejo, auditoría y el usuario confirma' => function (
    ): void {
        [$app, $db, $mail] = authApp();
        [$id, $session] = register($app, 'ana@example.com');
        $root = admin($app, $db, 'root@example.com');
        $r = null;
        $log = logged(function () use ($app, $id, $root, &$r): void {
            $r = call($app, 'PATCH', "/users/$id", ['email' => 'Ana2@example.com', 'name' => 'Ana B'], $root);
        });
        $r instanceof Dot\Http\Response || throw new LogicException('sin respuesta');
        $got = [$r->status, data($r, 'email'), data($r, 'pending_email'), data($r, 'name')];
        T::same([200, 'ana@example.com', 'ana2@example.com', 'Ana B'], $got, $r->body);
        T::same(1, preg_match("~evento=email\\.change user=$id ~", $log), $log);
        $sent = array_map(fn ($m) => $m->to, array_slice($mail->sent(), -2));
        T::same(['ana2@example.com', 'ana@example.com'], $sent);
        T::same(200, call($app, 'GET', '/me', token: $session)->status);
        $token = mailToken('ana2@example.com', 'Confirma tu nuevo email');
        $c = call($app, 'POST', '/auth/email/confirm', ['token' => $token]);
        T::same([200, 'ana2@example.com'], [$c->status, data($c, 'user', 'email')], $c->body);
        T::same(401, call($app, 'GET', '/me', token: $session)->status);
    },
];
