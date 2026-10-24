<?php

declare(strict_types=1);

namespace Dot\Auth;

use Dot\Endpoint;
use Dot\Fail;
use Dot\Http\Request;
use Dot\Http\Response;

/** Stage común: Bearer JWT (401), roles del grupo y guard (403); deja el User en el attribute 'user'. */
final readonly class Authenticate
{
    public function __construct(private Jwt $jwt) {}

    /** @param \Closure(Request): Response $next */
    public function __invoke(Request $r, Endpoint $e, \Closure $next): Response
    {
        $roles = $e->meta['roles'] ?? null;
        if (!is_array($roles)) {
            return $next($r);
        }
        $roles = array_filter($roles, is_string(...));
        [$scheme, $token] = explode(' ', $r->header('authorization') ?? '', 2) + [1 => ''];
        try {
            $user = User::fromClaims($this->jwt->decode(strcasecmp($scheme, 'Bearer') === 0 ? trim($token) : ''));
        } catch (\UnexpectedValueException $x) {
            throw Fail::unauthorized($x);
        }
        $why = match (true) {
            $roles !== [] && array_intersect($roles, $user->roles) === [] => 'roles: ' . implode(', ', $roles),
            $e->guard !== null && ($e->guard)($user, $r) !== true => 'guard',
            default => null,
        };
        return $why === null ? $next($r->withAttribute('user', $user))
            : throw Fail::forbidden(cause: new \UnexpectedValueException($why));
    }
}
