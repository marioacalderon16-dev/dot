<?php

declare(strict_types=1);

namespace Dot\Auth;

use Dot\Endpoint;
use Dot\Fail;
use Dot\Http\Request;
use Dot\Http\Response;

/**
 * Stage común: Bearer JWT (401), roles del grupo y guard (403); deja el User en el attribute 'user'.
 * $verify (config/auth.php) revisa cada sesión decodificada: null = 401; el User que devuelve sustituye al del token.
 */
final readonly class Authenticate
{
    /** @param (\Closure(User): ?User)|null $verify */
    public function __construct(private Jwt $jwt, private ?\Closure $verify = null) {}

    /** @param \Closure(Request): Response $next */
    public function __invoke(Request $r, Endpoint $e, \Closure $next): Response
    {
        $roles = $e->meta['roles'] ?? null;
        if (!is_array($roles)) {
            return $next($r);
        }
        $roles = array_values(array_filter($roles, is_string(...)));
        $user = $this->identify($r) ?? throw Fail::unauthorized();
        $why = match (true) {
            !self::allows($user, $roles) => 'roles: ' . implode(', ', $roles),
            $e->guard !== null && ($e->guard)($user, $r) !== true => 'guard',
            default => null,
        };
        return $why === null ? $next($r->withAttribute('user', $user))
            : throw Fail::forbidden(cause: new \UnexpectedValueException($why));
    }

    /** null sin cabecera Authorization; 401 si el token no vale */
    public function identify(Request $r): ?User
    {
        [$scheme, $token] = explode(' ', $header = $r->header('authorization') ?? '', 2) + [1 => ''];
        if ($header === '') {
            return null;
        }
        try {
            $user = User::fromClaims($this->jwt->decode(strcasecmp($scheme, 'Bearer') === 0 ? trim($token) : ''));
        } catch (\UnexpectedValueException $x) {
            throw Fail::unauthorized($x);
        }
        $user = $this->verify === null ? $user : ($this->verify)($user);
        return $user ?? throw Fail::unauthorized(new \UnexpectedValueException('sesión revocada'));
    }

    /** @param list<string>|null $roles null = pública; [] = basta un token; si no, uno de los roles */
    public static function allows(?User $u, ?array $roles): bool
    {
        return $roles === null || ($u !== null && ($roles === [] || array_intersect($roles, $u->roles) !== []));
    }
}
