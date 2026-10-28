<?php

declare(strict_types=1);

namespace App\Auth;

use Dot\Env;
use Dot\Mail\Mailer;
use Dot\Mail\Message;

/**
 * Correos de la cuenta. Cada método devuelve el envío como tarea para Response::after(): sale después de responder,
 * así que ni el tiempo ni un fallo del correo cambian la respuesta. Un fallo se registra sin el token.
 * Los enlaces salen de AUTH_VERIFY_URL, AUTH_RESET_URL y AUTH_EMAIL_URL, plantillas del frontend con {token}
 * (mejor en el fragmento: #token={token}); el token va con rawurlencode.
 */
final readonly class AuthMail
{
    private const array URLS = ['AUTH_VERIFY_URL', 'AUTH_RESET_URL', 'AUTH_EMAIL_URL'];

    public function __construct(private Mailer $mailer, private Env $env) {}

    /** al arrancar (config/auth.php): https (http solo en localhost o 127.0.0.1) y un {token}; si no, LogicException */
    public static function check(Env $env): void
    {
        foreach (self::URLS as $key) {
            self::url($env, $key);
        }
    }

    /** @return \Closure(): void */
    public function verify(string $email, #[\SensitiveParameter] string $token): \Closure
    {
        $hours = intdiv(OneTimeTokens::ttl($this->env, OneTimeTokens::VERIFY), 3600) ?: 1;
        $text = "Para confirmar tu email abre este enlace (caduca en $hours h) y escribe tu contraseña:\n\n{link}\n\n"
            . 'Si no has sido tú, ignora este correo.';
        return $this->later($email, 'Confirma tu email', $text, 'AUTH_VERIFY_URL', $token);
    }

    /** @return \Closure(): void */
    public function reset(string $email, #[\SensitiveParameter] string $token): \Closure
    {
        $minutes = intdiv(OneTimeTokens::ttl($this->env, OneTimeTokens::RESET), 60) ?: 1;
        $text = "Para elegir una contraseña nueva abre este enlace (caduca en $minutes min):\n\n{link}\n\n"
            . 'Si no lo has pedido tú, ignora este correo: tu contraseña no cambia.';
        return $this->later($email, 'Restablece tu contraseña', $text, 'AUTH_RESET_URL', $token);
    }

    /** @return \Closure(): void al email nuevo */
    public function emailChange(string $email, #[\SensitiveParameter] string $token): \Closure
    {
        return $this->later($email, 'Confirma tu nuevo email', "Para usar este email en tu cuenta abre este enlace:"
            . "\n\n{link}\n\nSi no lo has pedido tú, ignora este correo.", 'AUTH_EMAIL_URL', $token);
    }

    /** @return \Closure(): void aviso al email actual */
    public function emailNotice(string $email): \Closure
    {
        $text = "Se pidió cambiar el email de tu cuenta. Seguirá siendo este hasta que se confirme el nuevo.\n\n"
            . 'Si no fuiste tú, cambia tu contraseña.';
        return $this->later($email, 'Se pidió cambiar el email de tu cuenta', $text);
    }

    /** @return \Closure(): void aviso al email de la cuenta */
    public function passwordChanged(string $email): \Closure
    {
        return $this->later($email, 'Tu contraseña ha cambiado', 'La contraseña de tu cuenta acaba de cambiar y se '
            . "cerraron las sesiones abiertas.\n\nSi no fuiste tú, usa «olvidé mi contraseña» cuanto antes.");
    }

    /** @return \Closure(): void */
    private function later(
        string $to, string $subject, string $text, ?string $url = null, #[\SensitiveParameter] string $token = '',
    ): \Closure {
        return function () use ($to, $subject, $text, $url, $token): void {
            try {
                $link = $url === null ? '' : str_replace('{token}', rawurlencode($token), self::url($this->env, $url));
                $body = "Hola:\n\n" . str_replace('{link}', $link, $text) . "\n";
                $this->mailer->send(new Message($to, $subject, $body));
            } catch (\Throwable $e) {
                $why = $e->getMessage();
                $why = $token === '' ? $why : str_replace([$token, rawurlencode($token)], '***', $why);
                error_log(sprintf('dot.auth correo «%s» falló: %s: %s', $subject, $e::class, $why));
            }
        };
    }

    private static function url(Env $env, string $key): string
    {
        $url = $env->get($key) ?? '';
        $p = preg_match('~\s~', $url) === 1 ? false : parse_url($url);
        $scheme = strtolower(is_array($p) ? $p['scheme'] ?? '' : '');
        $host = strtolower(is_array($p) ? $p['host'] ?? '' : '');
        $local = in_array($host, ['localhost', '127.0.0.1'], true);
        $ok = $scheme === 'https' && $host !== '' || $scheme === 'http' && $local;
        $ok = $ok && substr_count($url, '{token}') === 1;
        $ok || throw new \LogicException("$key debe ser una URL https (http solo en localhost) con {token}, p. ej. "
            . 'https://app.example.com/verify-email#token={token}');
        return $url;
    }
}
