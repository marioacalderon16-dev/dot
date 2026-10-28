<?php

declare(strict_types=1);

namespace Dot\Mail;

/**
 * MAIL_URL de SMTP: smtp://usuario:clave@host:587 (STARTTLS) o smtps://usuario:clave@host:465 (TLS implícito).
 * Usuario y clave van codificados en URL. __toString y __debugInfo nunca muestran credenciales.
 */
final readonly class SmtpUrl implements \Stringable
{
    /** @param \Closure(): string $password */
    private function __construct(
        public string $host,
        public int $port,
        public bool $implicitTls,
        public string $user,
        private \Closure $password,
    ) {}

    /** la clave vive en un closure: var_export, json_encode y serialize no la muestran */
    public function password(): string { return ($this->password)(); }

    public static function parse(#[\SensitiveParameter] string $url): self
    {
        $p = parse_url($url);
        $scheme = is_array($p) ? strtolower($p['scheme'] ?? '') : '';
        if (!is_array($p) || !in_array($scheme, ['smtp', 'smtps'], true) || ($p['host'] ?? '') === '') {
            $usage = 'usa smtp://usuario:clave@host:587 o smtps://host:465';
            throw new \LogicException("Dot\\Mail: MAIL_URL no válida: $usage");
        }
        $host = trim($p['host'], '[]');
        $port = $p['port'] ?? ($scheme === 'smtps' ? 465 : 587);
        [$user, $pass] = [rawurldecode($p['user'] ?? ''), rawurldecode($p['pass'] ?? '')];
        return new self($host, $port, $scheme === 'smtps', $user, static fn (): string => $pass);
    }

    /** sin STARTTLS solo se admite el propio equipo */
    public function local(): bool { return in_array(strtolower($this->host), ['localhost', '127.0.0.1', '::1'], true); }

    public function __toString(): string
    {
        $host = str_contains($this->host, ':') ? "[$this->host]" : $this->host;
        return ($this->implicitTls ? 'smtps' : 'smtp') . "://$host:$this->port";
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['url' => (string) $this, 'user' => $this->user === '' ? '' : '***', 'password' => '***'];
    }
}
