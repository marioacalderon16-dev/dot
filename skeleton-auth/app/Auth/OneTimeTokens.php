<?php

declare(strict_types=1);

namespace App\Auth;

use Dot\Db\Db;
use Dot\Env;

/**
 * Tokens de un solo uso en auth_tokens (verify, reset y email_change, que caduca como verify): 32 bytes en
 * base64url que solo viajan en el correo; en la DB, su sha256.
 * Uno vivo por usuario y tipo: emitir otro borra los anteriores, y usar uno borra los demás de ese tipo.
 */
final readonly class OneTimeTokens
{
    public const string VERIFY = 'verify';
    public const string RESET = 'reset';
    public const string EMAIL = 'email_change';

    public function __construct(private Db $db) {}

    /** caducidad en segundos: AUTH_VERIFY_TTL (24 h) o AUTH_RESET_TTL (30 min) */
    public static function ttl(Env $env, string $kind): int
    {
        [$key, $default] = $kind === self::RESET ? ['AUTH_RESET_TTL', 1800] : ['AUTH_VERIFY_TTL', 86400];
        $v = filter_var($env->get($key), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return is_int($v) ? $v : $default;
    }

    /** @return string el token en claro, para el correo */
    public function issue(string $userId, string $kind, int $ttl): string
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $now = time();
        $this->db->transaction(function () use ($userId, $kind, $token, $now, $ttl): void {
            $this->db->table('auth_tokens')->where('user_id', $userId)->where('kind', $kind)->delete();
            $this->db->table('auth_tokens')->insert(['id' => self::hash($token), 'user_id' => $userId,
                'kind' => $kind, 'expires_at' => $now + $ttl, 'created_at' => $now]);
        });
        return $token;
    }

    /** issue() con la caducidad de ttl() */
    public function fresh(string $userId, string $kind, Env $env): string
    {
        return $this->issue($userId, $kind, self::ttl($env, $kind));
    }

    /** el userId si el token existe, es de $kind y no ha caducado, sin gastarlo; si no, null */
    public function peek(string $token, string $kind): ?string
    {
        $q = $this->db->table('auth_tokens')->where('id', self::hash($token))->where('kind', $kind);
        $user = $q->where('expires_at', '>', time())->value('user_id');
        return is_string($user) ? $user : null;
    }

    /** el userId si el token existe, es de $kind y no ha caducado; lo gasta (un solo uso). Si no, null */
    public function consume(string $token, string $kind): ?string
    {
        return $this->db->transaction(function () use ($token, $kind): ?string {
            $q = fn () => $this->db->table('auth_tokens')->where('id', self::hash($token))->where('kind', $kind)
                ->where('expires_at', '>', time());
            $user = $q()->value('user_id');
            if (!is_string($user) || $q()->delete() !== 1) {
                return null;
            }
            $this->db->table('auth_tokens')->where('user_id', $user)->where('kind', $kind)->delete();
            return $user;
        });
    }

    private static function hash(string $token): string { return hash('sha256', $token); }
}
