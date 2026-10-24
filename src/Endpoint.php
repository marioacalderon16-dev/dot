<?php

declare(strict_types=1);

namespace Dot;

/** Ruta como dato inspeccionable: método, path, handler y metadatos. */
final readonly class Endpoint
{
    public const string PARAM = '~\{(\w+)\}~';

    /** @param array<string, mixed> $meta */
    public function __construct(public string $method, public string $path, public \Closure $handler, public array $meta = []) {}

    public static function get(string $path, \Closure $handler): self { return new self('GET', $path, $handler); }
    public static function post(string $path, \Closure $handler): self { return new self('POST', $path, $handler); }
    public static function put(string $path, \Closure $handler): self { return new self('PUT', $path, $handler); }
    public static function patch(string $path, \Closure $handler): self { return new self('PATCH', $path, $handler); }
    public static function delete(string $path, \Closure $handler): self { return new self('DELETE', $path, $handler); }
    #[\NoDiscard] public function with(string $key, mixed $value): self { return clone($this, ['meta' => [...$this->meta, $key => $value]]); }

    /** @return list<string> nombres de los {parámetros} del path */
    public function params(): array
    {
        preg_match_all(self::PARAM, $this->path, $m);
        return $m[1];
    }
}
