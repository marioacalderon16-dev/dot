<?php

declare(strict_types=1);

namespace Dot\Mail;

use Dot\Env;
use Dot\Plugin;

/**
 * Plugin `mail`: servicio `mailer` (si no viene inyectado) y comando mail:test. Se activa en config/plugins.php con
 * `return [new Dot\Mail\MailPlugin()];`.
 *
 * MAIL_DRIVER: log (var/mail/sent.jsonl), smtp (MAIL_URL=smtp://u:p@host:587) o resend (MAIL_URL=resend://CLAVE@).
 * Sin MAIL_DRIVER vale log solo con APP_DEBUG=1. MAIL_FROM es obligatorio.
 */
final class MailPlugin extends Plugin
{
    public const string LOG = 'var/mail/sent.jsonl';

    public function name(): string { return 'mail'; }

    /** un `mailer` inyectado (tests) gana: entonces no hace falta configurar MAIL_* */
    public function services(Env $env, array $services, string $root): array
    {
        return isset($services['mailer']) ? [] : ['mailer' => self::mailer($env, $root)];
    }

    public function commands(): array { return [new Commands\MailTest()]; }

    /** el driver configurado: MAIL_DRIVER, o log si falta y APP_DEBUG=1 */
    public static function driver(Env $env): string
    {
        $driver = $env->get('MAIL_DRIVER') ?? '';
        if ($driver === '') {
            $missing = 'Dot\\Mail: falta MAIL_DRIVER (log, smtp o resend); sin él, log solo con APP_DEBUG=1';
            $env->get('APP_DEBUG') === '1' || throw new \LogicException($missing);
            return 'log';
        }
        in_array($driver, ['log', 'smtp', 'resend'], true)
            || throw new \LogicException("Dot\\Mail: MAIL_DRIVER «{$driver}» no válido (log, smtp o resend)");
        return $driver;
    }

    public static function mailer(Env $env, string $root): Mailer
    {
        $from = $env->get('MAIL_FROM') ?? '';
        if (strpbrk($from, "\r\n\0") !== false || filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
            throw new \LogicException('Dot\\Mail: MAIL_FROM debe ser un email sin nombre (no-reply@example.com)');
        }
        return match (self::driver($env)) {
            'log' => new LogMailer(rtrim($root, '/') . '/' . self::LOG),
            'smtp' => new SmtpMailer(SmtpUrl::parse($env->require('MAIL_URL')), $from),
            default => new ResendMailer(self::resendKey($env->require('MAIL_URL')), $from),
        };
    }

    /** dónde envía, sin credenciales: "log var/mail/sent.jsonl", "smtp smtp://host:587", "resend api.resend.com" */
    public static function via(Env $env): string
    {
        return match (self::driver($env)) {
            'log' => 'log ' . self::LOG,
            'smtp' => 'smtp ' . SmtpUrl::parse($env->require('MAIL_URL')),
            default => 'resend api.resend.com',
        };
    }

    private static function resendKey(#[\SensitiveParameter] string $url): string
    {
        preg_match('~^resend://([^@/]+)@$~', $url, $m) === 1
            || throw new \LogicException('Dot\\Mail: MAIL_URL no válida para resend: usa resend://CLAVE@');
        return rawurldecode($m[1]);
    }
}
