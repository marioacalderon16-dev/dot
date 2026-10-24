<?php

declare(strict_types=1);

namespace Dot\Auth;

use Dot\Env;

/** JWT HS256 sin dependencias: issue() firma y decode() verifica (o lanza \UnexpectedValueException). */
final readonly class Jwt
{
    private const array RESERVED = ['sub', 'role', 'roles', 'iat', 'nbf', 'exp', 'iss', 'aud'];

    /** @param (\Closure(): int)|null $clock segundos Unix; por defecto time() */
    public function __construct(
        private string $secret, private ?string $issuer = null, private ?string $audience = null,
        private int $ttl = 3600, private int $leeway = 30, private ?\Closure $clock = null,
    ) {}

    /** JWT_SECRET (32 bytes o más; en debug basta un aviso), JWT_ISSUER, JWT_AUDIENCE y JWT_TTL. */
    public static function fromEnv(Env $env, bool $debug = false): self
    {
        $secret = $env->require('JWT_SECRET');
        if (strlen($secret) < 32) {
            $debug || throw new \LogicException('JWT_SECRET debe medir al menos 32 bytes');
            error_log('Dot\Auth\Jwt: JWT_SECRET mide menos de 32 bytes; fuera de debug no arrancaría');
        }
        $ttl = filter_var($env->get('JWT_TTL') ?? '3600', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!is_int($ttl)) {
            throw new \LogicException('JWT_TTL debe ser un entero mayor que 0');
        }
        return new self($secret, $env->get('JWT_ISSUER') ?: null, $env->get('JWT_AUDIENCE') ?: null, $ttl);
    }

    /**
     * @param list<string> $roles
     * @param array<string, mixed> $extra claims propios; los reservados (sub, roles, exp…) lanzan LogicException
     */
    public function issue(int|string $sub, array $roles = [], array $extra = [], ?int $ttl = null): string
    {
        $ttl ??= $this->ttl;
        $reserved = array_intersect(self::RESERVED, array_keys($extra));
        if ($ttl <= 0) {
            throw new \LogicException("el ttl debe ser > 0, es $ttl");
        }
        if ($reserved !== []) {
            throw new \LogicException('claims reservados en $extra: ' . implode(', ', $reserved));
        }
        $now = $this->clock === null ? time() : ($this->clock)();
        $claims = ['sub' => $sub, 'roles' => $roles ?: null, 'iat' => $now, 'exp' => $now + $ttl,
            'iss' => $this->issuer, 'aud' => $this->audience];
        $payload = json_encode([...$extra, ...array_filter($claims, fn ($v) => $v !== null)], JSON_THROW_ON_ERROR);
        $data = self::b64('{"alg":"HS256","typ":"JWT"}') . '.' . self::b64($payload);
        return "$data." . $this->sign($data);
    }

    /** @return array<mixed> los claims de un token válido, que siempre trae sub */
    public function decode(string $token): array
    {
        $p = explode('.', $token);
        if (strlen($token) > 8192 || count($p) !== 3 || preg_grep('~^[A-Za-z0-9_-]+$~', $p) !== $p) {
            throw new \UnexpectedValueException('token mal formado');
        }
        [$header, $c, $leeway] = [self::segment($p[0]), self::segment($p[1]), $this->leeway];
        $now = $this->clock === null ? time() : ($this->clock)();
        $why = match (true) {
            ($header['alg'] ?? null) !== 'HS256' => 'alg no admitido',
            array_key_exists('crit', $header) => 'crit no admitido',
            !hash_equals($this->sign("$p[0].$p[1]"), $p[2]) => 'firma no válida',
            !is_int($c['exp'] ?? null) => 'exp ausente o no entero',
            $now >= $c['exp'] + $leeway => 'token caducado',
            isset($c['nbf']) && !is_int($c['nbf']) => 'nbf no entero',
            isset($c['nbf']) && $now < $c['nbf'] - $leeway => 'token aún no válido (nbf)',
            isset($c['iat']) && !is_int($c['iat']) => 'iat no entero',
            isset($c['iat']) && $c['iat'] > $now + $leeway => 'iat en el futuro',
            !is_int($c['sub'] ?? null) && (!is_string($c['sub'] ?? null) || $c['sub'] === '') => 'sub ausente',
            $this->issuer !== null && ($c['iss'] ?? null) !== $this->issuer => 'iss no válido',
            $this->audience !== null && !$this->audience($c['aud'] ?? null) => 'aud no válido',
            default => null,
        };
        return $why === null ? $c : throw new \UnexpectedValueException($why);
    }

    /** aud: el string configurado o una lista de strings que lo contenga; un objeto u otro tipo no vale. */
    private function audience(mixed $aud): bool
    {
        if (is_string($aud)) {
            return $aud === $this->audience;
        }
        $list = is_array($aud) && array_is_list($aud) && array_all($aud, fn (mixed $a) => is_string($a));
        return $list && in_array($this->audience, $aud, true);
    }

    /** La firma se compara codificada: solo vale la forma canónica. */
    private function sign(string $data): string { return self::b64(hash_hmac('sha256', $data, $this->secret, true)); }

    private static function b64(string $raw): string { return rtrim(strtr(base64_encode($raw), '+/', '-_'), '='); }

    /** @return array<mixed> base64url estricto y luego JSON objeto */
    private static function segment(string $s): array
    {
        $raw = base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
        $data = $raw === false ? null : json_decode($raw, true, 32);
        return is_array($data) ? $data
            : throw new \UnexpectedValueException('segmento no válido (base64url y objeto JSON)');
    }
}
