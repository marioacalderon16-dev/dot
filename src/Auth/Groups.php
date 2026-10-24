<?php

declare(strict_types=1);

namespace Dot\Auth;

use Dot\Endpoint;

/** Grupos de rutas: null = pública; [] = basta un token válido; si no, hace falta uno de los roles. */
final readonly class Groups
{
    private const array FIXED = ['public' => null, 'protected' => [], 'authenticated' => []];

    /** @var array<string, list<string>|null> */
    private array $map;

    /** @param array<mixed> $groups nombre => list<string> de roles; se suman a los integrados */
    public function __construct(array $groups = [])
    {
        $map = [...self::FIXED, 'admin' => ['admin'], 'staff' => ['admin', 'editor']];
        foreach ($groups as $name => $roles) {
            $fixed = array_key_exists($name, self::FIXED);
            if ($fixed || !is_string($name) || preg_match('~^[a-z][a-z0-9_-]*$~', $name) !== 1) {
                throw new \LogicException("grupo '$name': nombre no válido o integrado (public, protected…)");
            }
            $valid = is_array($roles) && array_is_list($roles) ? array_filter($roles, is_string(...)) : [];
            if ($valid === [] || $valid !== $roles) {
                throw new \LogicException("grupo '$name': los roles deben ser una lista no vacía de strings");
            }
            $map[$name] = $valid;
        }
        $this->map = $map;
    }

    /** config/groups.php devuelve ['billing' => ['admin', 'finance']]; si no existe, solo los integrados */
    public static function fromFile(string $file): self
    {
        $config = is_file($file) ? require $file : [];
        if (!is_array($config)) {
            throw new \LogicException("$file debe devolver un array");
        }
        return new self($config);
    }

    /** @return list<string>|null */
    public function roles(string $group): ?array
    {
        if (array_key_exists($group, $this->map)) {
            return $this->map[$group];
        }
        $names = array_keys($this->map);
        usort($names, fn (string $a, string $b) => levenshtein($group, $a) <=> levenshtein($group, $b));
        $hint = levenshtein($group, $names[0]) <= 2 ? "; ¿quisiste decir '$names[0]'?" : '';
        $known = implode(', ', array_keys($this->map));
        throw new \LogicException("grupo '$group' desconocido$hint (disponibles: $known)");
    }

    /** Fija meta group y roles (null = pública); una ruta sin ->group() es 'protected' (falla cerrado). */
    public function apply(Endpoint $e): Endpoint
    {
        $group = $e->meta['group'] ?? 'protected';
        $roles = is_string($group) ? $this->roles($group)
            : throw new \LogicException("el grupo debe ser un string, p. ej. ->group('admin')");
        if ($roles === null && $e->guard !== null) {
            throw new \LogicException("->guard() en una ruta pública (grupo '$group'): usa un grupo con auth");
        }
        if ($roles === null && isset($e->meta['idempotent'])) {
            throw new \LogicException("->idempotent() necesita una ruta con auth: los anónimos compartirían las claves"
                . " ($e->method $e->path, grupo '$group')");
        }
        return $e->with('group', $group)->with('roles', $roles);
    }
}
