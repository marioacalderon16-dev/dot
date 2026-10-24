<?php

declare(strict_types=1);

namespace Dot;

use Dot\Auth\User;
use Dot\Http\Request;
use Dot\Validation\Schema;
use Dot\Validation\Validator;

/**
 * Ruta como dato inspeccionable: método, path, handler, reglas, middleware y metadatos.
 *
 * @phpstan-type Handler \Closure|class-string
 * @phpstan-type Rules array<string, string|list<string>>
 */
final readonly class Endpoint
{
    public const string PARAM = '~\{(\w+)\}~';

    /**
     * @param Handler $handler closure o clase invocable (acción)
     * @param array<string, mixed> $meta
     * @param Rules $rules
     * @param list<Handler> $middleware
     * @param (\Closure(User, Request): bool)|null $guard tras la auth y antes de through() y del Validator
     */
    public function __construct(
        public string $method,
        public string $path,
        public \Closure|string $handler,
        public array $meta = [],
        public array $rules = [],
        public array $middleware = [],
        public ?Schema $schema = null,
        public ?\Closure $guard = null,
    ) {}

    /** @param Handler $handler */
    public static function get(string $path, \Closure|string $handler): self
    {
        return new self('GET', $path, $handler);
    }

    /** @param Handler $handler */
    public static function post(string $path, \Closure|string $handler): self
    {
        return new self('POST', $path, $handler);
    }

    /** @param Handler $handler */
    public static function put(string $path, \Closure|string $handler): self
    {
        return new self('PUT', $path, $handler);
    }

    /** @param Handler $handler */
    public static function patch(string $path, \Closure|string $handler): self
    {
        return new self('PATCH', $path, $handler);
    }

    /** @param Handler $handler */
    public static function delete(string $path, \Closure|string $handler): self
    {
        return new self('DELETE', $path, $handler);
    }

    #[\NoDiscard] public function with(string $key, mixed $value): self
    {
        return clone($this, ['meta' => [...$this->meta, $key => $value]]);
    }

    #[\NoDiscard] public function group(string $name): self { return $this->with('group', $name); }

    /** @param \Closure(User, Request): bool $check 403 si no devuelve true */
    #[\NoDiscard] public function guard(\Closure $check): self { return clone($this, ['guard' => $check]); }

    /** @param Rules $rules mandan sobre Accion::rules() */
    #[\NoDiscard] public function expects(array $rules): self { return clone($this, ['rules' => $rules]); }

    /** @param Handler ...$middleware */
    #[\NoDiscard] public function through(\Closure|string ...$middleware): self
    {
        return clone($this, ['middleware' => [...$this->middleware, ...array_values($middleware)]]);
    }

    /**
     * Comprueba acción y middleware y analiza las reglas; lo hace el Router al cargar el archivo.
     *
     * @param list<string> $services nombres que pueden pedir los constructores de acciones y middleware
     */
    #[\NoDiscard] public function compile(Validator $validator, array $services = []): self
    {
        if (is_string($this->handler)) {
            self::invocable($this->handler, 'la acción', $services);
        }
        foreach ($this->middleware as $middleware) {
            if (is_string($middleware)) {
                self::invocable($middleware, 'el middleware', $services);
            }
        }
        $rules = $this->rules();
        return clone($this, ['schema' => $rules === [] ? null : $validator->schema($rules)]);
    }

    /** @return list<string> nombres de los {parámetros} del path */
    public function params(): array
    {
        preg_match_all(self::PARAM, $this->path, $m);
        return $m[1];
    }

    /** @return array<mixed> expects() o, si no hay, el rules() estático de la acción */
    private function rules(): array
    {
        $handler = $this->handler;
        if ($this->rules !== [] || !is_string($handler) || !method_exists($handler, 'rules')) {
            return $this->rules;
        }
        $method = new \ReflectionMethod($handler, 'rules');
        if (!$method->isStatic()) {
            throw new \LogicException("rules() de $handler debe ser static");
        }
        $rules = $method->invoke(null);
        if (!is_array($rules)) {
            $type = get_debug_type($rules);
            throw new \LogicException("rules() de $handler debe devolver un array, devolvió $type");
        }
        return $rules;
    }

    /**
     * @param class-string $class
     * @param list<string> $services
     */
    private static function invocable(string $class, string $role, array $services): void
    {
        if (!class_exists($class)) {
            throw new \LogicException("$role $class no existe: revisa el namespace y el autoload");
        }
        if (!method_exists($class, '__invoke')) {
            throw new \LogicException("$role $class no tiene __invoke()");
        }
        foreach (new \ReflectionClass($class)->getConstructor()?->getParameters() ?? [] as $p) {
            if (!$p->isOptional() && !in_array($p->name, $services, true)) {
                $known = $services === [] ? 'ninguno' : implode(', ', $services);
                $reason = "pide \${$p->name}, que no es un servicio (disponibles: $known)";
                throw new \LogicException("el constructor de $class $reason");
            }
        }
    }
}
