<?php

declare(strict_types=1);

use Dot\Cli\Testing\T;
use Dot\Mail\MailError;
use Dot\Mail\Message;
use Dot\Mail\SmtpMailer;
use Dot\Mail\SmtpUrl;

/**
 * Lanza el servidor SMTP falso, ejecuta $client con su puerto y devuelve la transcripción de lo que recibió.
 *
 * @param list<string> $flags
 * @param Closure(int): void $client
 */
function fakeSmtp(array $flags, Closure $client): string
{
    $io = [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']];
    $proc = proc_open([PHP_BINARY, __DIR__ . '/fixtures/smtp_server.php', ...$flags], $io, $pipes);
    if ($proc === false) {
        throw new RuntimeException('proc_open falló');
    }
    try {
        $client((int) fgets($pipes[1]));
        return (string) stream_get_contents($pipes[1]);
    } finally {
        array_map(fclose(...), $pipes);
        proc_terminate($proc);
        proc_close($proc);
    }
}

$message = new Message('ana@example.com', 'Hola', ".línea con punto\nfin");

return [
    'smtp: localhost en texto plano con AUTH PLAIN, MAIL, RCPT, DATA y QUIT' => function () use ($message): void {
        $log = fakeSmtp(['--no-starttls'], function (int $port) use ($message): void {
            new SmtpMailer(SmtpUrl::parse("smtp://ana%40x.com:cl%40ve@127.0.0.1:$port"), 'no-reply@example.com')->send($message);
        });
        $lines = explode("\n", trim($log));
        T::true(str_starts_with($lines[0], 'EHLO '), $log);
        T::same('AUTH PLAIN ' . base64_encode("\0ana@x.com\0cl@ve"), $lines[1]);
        T::same(['MAIL FROM:<no-reply@example.com>', 'RCPT TO:<ana@example.com>', 'DATA'], array_slice($lines, 2, 3));
        T::same(['.', 'QUIT'], array_slice($lines, -2));
        T::true(in_array('To: ana@example.com', $lines, true) && in_array('Subject: Hola', $lines, true), $log);
    },

    'smtp: un 550 lanza MailError con host, puerto y código, sin credenciales' => function () use ($message): void {
        fakeSmtp(['--no-starttls', '--fail=550'], function (int $port) use ($message): void {
            $mailer = new SmtpMailer(SmtpUrl::parse("smtp://ana:secreta@127.0.0.1:$port"), 'no-reply@example.com');
            $e = T::throws(MailError::class, fn () => $mailer->send($message));
            T::same("SMTP 127.0.0.1:$port respondió 550 a RCPT", $e->getMessage());
            T::true(!str_contains($e->getTraceAsString(), 'secreta'), 'la traza no lleva la clave');
        });
    },

    'smtp: tiempo agotado si el servidor no responde' => function () use ($message): void {
        fakeSmtp(['--mute'], function (int $port) use ($message): void {
            $mailer = new SmtpMailer(SmtpUrl::parse("smtp://127.0.0.1:$port"), 'no-reply@example.com', timeout: 0.3);
            $e = T::throws(MailError::class, fn () => $mailer->send($message));
            T::same("SMTP 127.0.0.1:$port tiempo agotado en saludo", $e->getMessage());
        });
    },

    'smtp_exige_starttls: fuera de localhost sin STARTTLS lanza antes de AUTH' => function () use ($message): void {
        $log = fakeSmtp(['--no-starttls'], function (int $port) use ($message): void {
            $connect = fn (): mixed => stream_socket_client("tcp://127.0.0.1:$port", $errno, $errstr, 2);
            $url = SmtpUrl::parse('smtp://ana:secreta@smtp.example.com:587');
            $mailer = new SmtpMailer($url, 'no-reply@example.com', $connect);
            $e = T::throws(MailError::class, fn () => $mailer->send($message));
            T::same('SMTP smtp.example.com:587 el servidor no anuncia STARTTLS', $e->getMessage());
        });
        T::true(str_starts_with($log, 'EHLO ') && !str_contains($log, 'AUTH') && !str_contains($log, 'MAIL'), $log);
    },

    'smtp: plazo total del envío aunque el servidor gotee líneas' => function () use ($message): void {
        fakeSmtp(['--slow'], function (int $port) use ($message): void {
            $mailer = new SmtpMailer(SmtpUrl::parse("smtp://127.0.0.1:$port"), 'no-reply@example.com', timeout: 0.2);
            $e = T::throws(MailError::class, fn () => $mailer->send($message));
            T::same("SMTP 127.0.0.1:$port plazo total agotado en saludo", $e->getMessage());
        });
    },

    'smtp: una línea de más de 1000 bytes es un error explícito' => function () use ($message): void {
        fakeSmtp(['--long'], function (int $port) use ($message): void {
            $mailer = new SmtpMailer(SmtpUrl::parse("smtp://127.0.0.1:$port"), 'no-reply@example.com');
            $e = T::throws(MailError::class, fn () => $mailer->send($message));
            T::same("SMTP 127.0.0.1:$port línea de respuesta demasiado larga en saludo", $e->getMessage());
        });
    },

    'smtp: bytes de más tras el 220 de STARTTLS lanzan antes del TLS' => function () use ($message): void {
        $log = fakeSmtp(['--extra'], function (int $port) use ($message): void {
            $mailer = new SmtpMailer(SmtpUrl::parse("smtp://u:secreta@127.0.0.1:$port"), 'no-reply@example.com');
            $e = T::throws(MailError::class, fn () => $mailer->send($message));
            T::same("SMTP 127.0.0.1:$port datos tras STARTTLS", $e->getMessage());
        });
        T::true(str_contains($log, 'STARTTLS') && !str_contains($log, 'AUTH'), $log);
    },

    'smtp: no se pudo conectar incluye el motivo; from inválido lanza' => function () use ($message): void {
        $url = SmtpUrl::parse('smtp://127.0.0.1:1');
        $e = T::throws(MailError::class, fn () => new SmtpMailer($url, 'no-reply@example.com', timeout: 1)->send($message));
        T::true(str_starts_with($e->getMessage(), 'SMTP 127.0.0.1:1 no se pudo conectar: ') && strlen($e->getMessage()) > 38);
        foreach (["a@example.com\r\nBcc: x@y.z", 'Nombre <a@example.com>', ''] as $from) {
            T::throws(InvalidArgumentException::class, fn () => new SmtpMailer($url, $from));
        }
    },
];
