<?php

declare(strict_types=1);

namespace Dot\Auth;

/** Usuario autenticado, sacado de los claims del JWT (attribute 'user' de la Request). */
final readonly class User
{
    /**
     * @param string $id el sub, normalizado a string (comparable con $r->params)
     * @param list<string> $roles
     * @param array<mixed> $claims
     */
    public function __construct(public string $id, public array $roles, public array $claims) {}

    /** @param array<mixed> $c roles de role (string) y roles (lista), solo strings */
    public static function fromClaims(array $c): self
    {
        $sub = $c['sub'] ?? null;
        $roles = [$c['role'] ?? null, ...(is_array($c['roles'] ?? null) ? array_values($c['roles']) : [])];
        $roles = array_values(array_unique(array_filter($roles, fn ($r) => is_string($r) && $r !== '')));
        $id = is_int($sub) || is_string($sub) ? "$sub" : throw new \UnexpectedValueException('sub ausente');
        return new self($id, $roles, $c);
    }

    public function hasRole(string ...$any): bool { return array_intersect($any, $this->roles) !== []; }

    public function claim(string $key, mixed $default = null): mixed { return $this->claims[$key] ?? $default; }
}
