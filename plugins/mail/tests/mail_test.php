<?php

declare(strict_types=1);

use Dot\Cli\Testing\T;
use Dot\Env;
use Dot\Mail\LogMailer;
use Dot\Mail\MailError;
use Dot\Mail\MailPlugin;
use Dot\Mail\Message;
use Dot\Mail\Mime;
use Dot\Mail\ResendMailer;
use Dot\Mail\SmtpUrl;

$tmp = fn (): string => sys_get_temp_dir() . '/dot-mail-' . bin2hex(random_bytes(4));

return [
    'log: una línea JSON por envío, crea el directorio y sent() los devuelve' => function () use ($tmp): void {
        $dir = $tmp();
        try {
            $log = new LogMailer("$dir/var/mail/sent.jsonl");
            $log->send(new Message('a@example.com', 'Hola', 'uno'));
            $log->send(new Message('b@example.com', 'Ñandú', 'dos', '<p>dos</p>'));
            T::same(2, count(file("$dir/var/mail/sent.jsonl") ?: []));
            $sent = array_map(fn (Message $m) => (array) $m, $log->sent());
            T::same([(array) new Message('a@example.com', 'Hola', 'uno'), (array) new Message('b@example.com', 'Ñandú', 'dos', '<p>dos</p>')], $sent);
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    },

    'CR, LF o NUL en subject o to lanzan; to debe ser un email' => function (): void {
        foreach ([['a@example.com', "Hola\r\nBcc: x@y.z"], ["a@example.com\nBcc: x@y.z", 'Hola'], ['a@example.com', "a\0"],
            ['no-es-email', 'Hola']] as [$to, $subject]) {
            T::throws(InvalidArgumentException::class, fn () => new Message($to, $subject, 'x'));
        }
    },

    'subject UTF-8 va en RFC 2047 base64 y el ASCII tal cual' => function (): void {
        T::same('Hola mundo', Mime::header('Hola mundo'));
        $encoded = Mime::header('Confirmación de tu pedido ñandú 🎉');
        T::true(str_starts_with($encoded, '=?UTF-8?B?'), $encoded);
        $decoded = implode('', array_map(fn (string $w) => base64_decode(substr(trim($w), 10, -2)), explode("\r\n", $encoded)));
        T::same('Confirmación de tu pedido ñandú 🎉', $decoded);
        foreach (explode("\r\n", $encoded) as $w) {
            T::true(strlen(trim($w)) <= 75, "palabra de más de 75: $w");
        }
    },

    'texto: cabeceras y cuerpo base64; con html, multipart/alternative' => function (): void {
        $plain = Mime::build(new Message('a@example.com', 'Hola', "línea 1\nlínea 2"), 'no-reply@example.com');
        foreach (['Date: ', 'Message-ID: <', 'From: no-reply@example.com', 'To: a@example.com', 'Subject: Hola',
            'MIME-Version: 1.0', 'Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: base64'] as $h) {
            T::true(str_contains($plain, "$h"), "falta $h");
        }
        T::true(str_contains($plain, '@example.com>'), 'Message-ID con el dominio de From');
        T::true(str_contains($plain, base64_encode("línea 1\nlínea 2")), 'cuerpo en base64');
        $multi = Mime::build(new Message('a@example.com', 'Hola', 'texto', '<p>html</p>'), 'no-reply@example.com');
        preg_match('~Content-Type: multipart/alternative; boundary="(dot-[0-9a-f]+)"~', $multi, $m);
        $b = $m[1] ?? '';
        T::true($b !== '', $multi);
        T::same(3, substr_count($multi, "--$b"));
        T::true(str_contains($multi, "--$b--") && str_contains($multi, 'Content-Type: text/html; charset=UTF-8'));
        T::true(str_contains($multi, base64_encode('<p>html</p>')));
        T::same(0, preg_match('~(?<!\r)\n~', $multi), 'todos los finales de línea son CRLF');
    },

    'dot-stuffing y CRLF' => function (): void {
        T::same("..hola\r\nmedio . punto\r\n..\r\n....x", Mime::stuff(".hola\nmedio . punto\r\n.\r...x"));
    },

    'SmtpUrl: rawurldecode y nunca muestra credenciales' => function (): void {
        $url = SmtpUrl::parse('smtp://user%40x.com:p%40ss%2Fw@smtp.example.com:2525');
        T::same(['user@x.com', 'p@ss/w', 'smtp.example.com', 2525, false], [$url->user, $url->password(), $url->host, $url->port, $url->implicitTls]);
        T::same('smtp://smtp.example.com:2525', (string) $url);
        $mailer = new Dot\Mail\SmtpMailer($url, 'no-reply@example.com');
        $resend = new ResendMailer('re_SECRETA', 'no-reply@example.com');
        $dump = print_r($url, true) . var_export($url, true) . json_encode($url) . serialize(strval($url));
        $dump .= print_r($mailer, true) . var_export($mailer, true) . json_encode($mailer);
        $dump .= print_r($resend, true) . var_export($resend, true) . json_encode($resend);
        $env = new Env(['MAIL_URL' => 'smtp://u:p@ss@h', 'DB_PASSWORD' => 'p@ss', 'API_TOKEN' => 'p@ss', 'APP_NAME' => 'demo']);
        $dump .= print_r($env, true);
        T::true(str_contains(print_r($env, true), 'demo'), 'Env muestra lo que no es secreto');
        T::true(!str_contains($dump, 're_SECRETA'), $dump);
        ob_start();
        var_dump($url);
        $dump .= ob_get_clean();
        T::true(!str_contains($dump, 'p@ss'), $dump);
        $s = SmtpUrl::parse('smtps://h.example.com');
        T::same([465, true], [$s->port, $s->implicitTls]);
        T::same(587, SmtpUrl::parse('smtp://h.example.com')->port);
        $e = T::throws(LogicException::class, fn () => SmtpUrl::parse('http://u:secreta@h'));
        T::true(!str_contains($e->getMessage(), 'secreta'), $e->getMessage());
    },

    'resend: POST JSON con Bearer; un estado no 2xx lanza con el mensaje y sin la clave' => function (): void {
        $calls = [];
        $ok = function (string $url, array $headers, string $body) use (&$calls): array {
            $calls[] = [$url, $headers, json_decode($body, true)];
            return [200, '{"id":"1"}'];
        };
        new ResendMailer('re_KEY', 'no-reply@example.com', $ok)->send(new Message('a@example.com', 'Hola', 't', '<b>h</b>'));
        T::same('https://api.resend.com/emails', $calls[0][0]);
        T::true(in_array('Authorization: Bearer re_KEY', $calls[0][1], true));
        T::same(['from' => 'no-reply@example.com', 'to' => ['a@example.com'], 'subject' => 'Hola', 'text' => 't', 'html' => '<b>h</b>'], $calls[0][2]);
        $bad = fn (): array => [422, '{"message":"dominio re_KEY sin verificar"}'];
        $e = T::throws(MailError::class, fn () => new ResendMailer('re_KEY', 'n@example.com', $bad)->send(new Message('a@example.com', 'x', 'y')));
        T::true(str_contains($e->getMessage(), '422') && str_contains($e->getMessage(), 'sin verificar'), $e->getMessage());
        T::true(!str_contains($e->getMessage(), 're_KEY'), $e->getMessage());
    },

    'plugin: MAIL_DRIVER, MAIL_FROM y log por defecto solo en debug' => function (): void {
        $env = fn (string ...$v): Env => new Env(array_filter($v, is_string(...), ARRAY_FILTER_USE_KEY));
        $from = ['MAIL_FROM' => 'no-reply@example.com'];
        $log = MailPlugin::mailer($env(...$from, APP_DEBUG: '1'), '/app');
        T::true($log instanceof LogMailer && $log->file === '/app/var/mail/sent.jsonl');
        T::throws(LogicException::class, fn () => MailPlugin::mailer($env(...$from), '/app'));
        T::throws(LogicException::class, fn () => MailPlugin::mailer($env(MAIL_DRIVER: 'log', MAIL_FROM: 'x'), '/app'));
        T::throws(LogicException::class, fn () => MailPlugin::mailer($env(...$from, MAIL_DRIVER: 'sendmail'), '/app'));
        $smtp = $env(...$from, MAIL_DRIVER: 'smtp', MAIL_URL: 'smtp://u:secreta@smtp.example.com:587');
        T::same('smtp smtp://smtp.example.com:587', MailPlugin::via($smtp));
        T::true(MailPlugin::mailer($smtp, '/app') instanceof Dot\Mail\SmtpMailer);
        $resend = $env(...$from, MAIL_DRIVER: 'resend', MAIL_URL: 'resend://re_x@');
        T::true(MailPlugin::mailer($resend, '/app') instanceof ResendMailer);
        T::same('resend api.resend.com', MailPlugin::via($resend));
        T::same(['mailer'], array_keys(new MailPlugin()->services($env(...$from, MAIL_DRIVER: 'log'), [], '/app')));
        $own = new LogMailer('/dev/null');
        T::same([], new MailPlugin()->services($env(), ['mailer' => $own], '/app'), 'un mailer inyectado no exige MAIL_*');
        T::throws(LogicException::class, fn () => MailPlugin::mailer($env(MAIL_DRIVER: 'log', MAIL_FROM: "a@b.co\r\nX: y"), '/'));
    },
];
