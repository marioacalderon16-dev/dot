<?php

declare(strict_types=1);

namespace Dot\Mail;

/**
 * Driver `smtp`: una conexión por envío (EHLO, STARTTLS, AUTH, MAIL/RCPT/DATA, QUIT). Fuera de localhost exige
 * STARTTLS (o smtps) con el certificado verificado y TLS 1.2 o más: nunca manda AUTH en claro ni degrada.
 * Cada lectura tiene $timeout y el envío entero, un plazo de 3 × $timeout.
 */
final readonly class SmtpMailer implements Mailer
{
    private const int MAX_REPLY = 65536;
    private const int MAX_LINE = 1000;
    private const int TLS = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;

    /** @var \Closure(string, resource, float): mixed */
    private \Closure $connect;

    /** @param (\Closure(string, resource, float): mixed)|null $connect abre el socket (los tests lo sustituyen) */
    public function __construct(
        private SmtpUrl $url,
        private string $from,
        ?\Closure $connect = null,
        private float $timeout = 10.0,
    ) {
        Message::address($from, 'MAIL_FROM');
        $this->connect = $connect ?? $this->open(...);
    }

    /** @return array<string, string> */
    public function __debugInfo(): array { return ['url' => (string) $this->url, 'from' => $this->from]; }

    public function send(Message $message): void
    {
        $u = $this->url;
        $deadline = hrtime(true) + (int) (3 * $this->timeout * 1e9);
        $ssl = ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $u->host,
            'allow_self_signed' => false, 'crypto_method' => self::TLS];
        $host = str_contains($u->host, ':') ? "[$u->host]" : $u->host;
        $remote = ($u->implicitTls ? 'tls' : 'tcp') . "://$host:$u->port";
        $s = ($this->connect)($remote, stream_context_create(['ssl' => $ssl]), $this->timeout);
        is_resource($s) || throw $this->error('no se pudo conectar');
        try {
            $this->expect($s, $deadline, 'saludo', 220);
            $ext = $this->ehlo($s, $deadline);
            if (!$u->implicitTls && (in_array('STARTTLS', $ext, true) || !$u->local())) {
                in_array('STARTTLS', $ext, true) || throw $this->error('el servidor no anuncia STARTTLS');
                $this->command($s, $deadline, 'STARTTLS', 220);
                stream_get_meta_data($s)['unread_bytes'] === 0 || throw $this->error('datos tras STARTTLS');
                stream_context_set_option($s, ['ssl' => $ssl]);
                $this->tls($s);
                $ext = $this->ehlo($s, $deadline);
            }
            $u->user === '' || $this->auth($s, $deadline, $ext);
            $this->command($s, $deadline, "MAIL FROM:<$this->from>", 250);
            $this->command($s, $deadline, "RCPT TO:<$message->to>", 250, 251);
            $this->command($s, $deadline, 'DATA', 354);
            $this->command($s, $deadline, Mime::stuff(Mime::build($message, $this->from)) . "\r\n.", 250);
            @fwrite($s, "QUIT\r\n");
        } finally {
            fclose($s);
        }
    }

    /** @param resource $ctx */
    private function open(string $remote, $ctx, float $timeout): mixed
    {
        $s = @stream_socket_client($remote, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
        return $s !== false ? $s : throw $this->error("no se pudo conectar: $errstr");
    }

    /** @param resource $s el error de OpenSSL va en el mensaje (nunca lleva credenciales) */
    private function tls($s): void
    {
        $why = '';
        set_error_handler(function (int $no, string $msg) use (&$why): bool {
            $why = $msg;
            return true;
        });
        try {
            $ok = stream_socket_enable_crypto($s, true, self::TLS);
        } finally {
            restore_error_handler();
        }
        $why = $why !== '' ? $why : (function_exists('openssl_error_string') ? openssl_error_string() ?: '' : '');
        $ok === true || throw $this->error('falló el TLS' . ($why === '' ? '' : ": $why"));
    }

    /**
     * @param resource $s
     * @return list<string> extensiones anunciadas en mayúsculas ("STARTTLS", "AUTH PLAIN LOGIN", …)
     */
    private function ehlo($s, int $deadline): array
    {
        $host = gethostname() ?: '';
        $host = preg_match('~^[A-Za-z0-9.-]{1,253}$~', $host) === 1 ? $host : 'localhost';
        $lines = $this->command($s, $deadline, "EHLO $host", 250);
        return array_map(fn (string $l) => strtoupper(trim(substr($l, 4))), array_slice($lines, 1));
    }

    /**
     * PLAIN si se anuncia; si no, LOGIN.
     *
     * @param resource $s
     * @param list<string> $ext
     */
    private function auth($s, int $deadline, array $ext): void
    {
        $auth = array_find($ext, fn (string $e) => str_starts_with($e, 'AUTH ')) ?? '';
        $methods = explode(' ', $auth);
        [$user, $pass] = [$this->url->user, $this->url->password()];
        if (in_array('PLAIN', $methods, true)) {
            $this->command($s, $deadline, 'AUTH PLAIN ' . base64_encode("\0$user\0$pass"), 235);
        } elseif (in_array('LOGIN', $methods, true)) {
            $this->command($s, $deadline, 'AUTH LOGIN', 334);
            $this->command($s, $deadline, base64_encode($user), 334);
            $this->command($s, $deadline, base64_encode($pass), 235);
        } else {
            throw $this->error('el servidor no admite AUTH PLAIN ni LOGIN');
        }
    }

    /**
     * @param resource $s
     * @return list<string> las líneas de la respuesta
     */
    private function command($s, int $deadline, #[\SensitiveParameter] string $line, int ...$ok): array
    {
        for ($data = "$line\r\n"; $data !== ''; $data = substr($data, $n)) {
            $n = @fwrite($s, $data);
            $n !== false && $n > 0 || throw $this->error('no se pudo escribir');
        }
        $verb = strtoupper(preg_split('~[ :]~', $line, 2)[0] ?? '');
        $known = in_array($verb, ['MAIL', 'RCPT', 'EHLO', 'DATA', 'AUTH', 'STARTTLS'], true);
        return $this->expect($s, $deadline, $known ? $verb : 'datos', ...$ok);
    }

    /**
     * Lee una respuesta (multilínea con "250-") con topes de línea, de tamaño, de tiempo por lectura y de plazo.
     *
     * @param resource $s
     * @return list<string>
     */
    private function expect($s, int $deadline, string $step, int ...$ok): array
    {
        $lines = [];
        $size = 0;
        do {
            $left = ($deadline - hrtime(true)) / 1e9;
            $left > 0 || throw $this->error("plazo total agotado en $step");
            $wait = min($this->timeout, $left);
            stream_set_timeout($s, (int) $wait, (int) (fmod($wait, 1.0) * 1e6));
            $line = stream_get_line($s, self::MAX_LINE + 1, "\r\n");
            if ($line === false) {
                $late = hrtime(true) >= $deadline ? 'plazo total agotado' : 'tiempo agotado';
                $why = stream_get_meta_data($s)['timed_out'] ? $late : 'conexión cerrada';
                throw $this->error("$why en $step");
            }
            strlen($line) <= self::MAX_LINE || throw $this->error("línea de respuesta demasiado larga en $step");
            ($size += strlen($line)) <= self::MAX_REPLY || throw $this->error("respuesta demasiado grande en $step");
            $lines[] = $line;
        } while (preg_match('~^\d{3}-~', $line) === 1);
        $code = (int) substr($line, 0, 3);
        in_array($code, $ok, true) || throw $this->error("respondió $code a $step");
        return $lines;
    }

    private function error(string $what): MailError
    {
        return new MailError("SMTP {$this->url->host}:{$this->url->port} $what");
    }
}
