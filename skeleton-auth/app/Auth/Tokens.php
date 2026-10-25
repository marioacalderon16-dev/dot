<?php

declare(strict_types=1);

namespace App\Auth;

use Dot\Auth\Jwt;
use Dot\Env;

/** JWT de sesión, sin refresh: caduca a los AUTH_TTL segundos (1 h) y el cliente vuelve a hacer login. */
final readonly class Tokens
{
    public function __construct(private Jwt $jwt, private Env $env) {}

    /**
     * @param list<string> $roles
     * @param int $tokenVersion claim tv, que Users::verify() exige en cada petición
     * @return array{token: string, token_type: string, expires_in: int}
     */
    public function issue(string $id, array $roles, int $tokenVersion): array
    {
        $ttl = filter_var($this->env->get('AUTH_TTL'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $ttl = is_int($ttl) ? $ttl : 3600;
        $token = $this->jwt->issue($id, $roles, ['tv' => $tokenVersion], $ttl);
        return ['token' => $token, 'token_type' => 'Bearer', 'expires_in' => $ttl];
    }
}
