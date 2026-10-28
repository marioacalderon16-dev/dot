<?php

declare(strict_types=1);

namespace Dot\Cli;

use Dot\Db\Db;
use Dot\Db\Migrator;
use Dot\Env;
use Dot\Kernel;
use Dot\Plugins;
use Dot\Routing\Router;

/**
 * El proyecto sobre el que actúa la CLI: rutas relativas a la raíz, entorno, base de datos y Kernel.
 *
 * @phpstan-import-type Route from Router
 */
final class Project
{
    private const string MISSING = 'No es un proyecto Dot (falta composer.json + endpoints/); usa dot new';

    /** @param bool $found false si no se encontró un proyecto Dot (solo vale para `dot new`) */
    /** config/plugins.php, cargado una sola vez por proceso */
    private ?Plugins $plugins = null;

    public function __construct(public readonly string $root, public readonly bool $found = true) {}

    /** la raíz es el primer directorio hacia arriba con composer.json y endpoints/; si no hay, el propio $cwd */
    public static function locate(string $cwd): self
    {
        for ($dir = rtrim($cwd, '/') ?: '/'; ; $dir = dirname($dir)) {
            if (is_file("$dir/composer.json") && is_dir("$dir/endpoints")) {
                return new self($dir);
            }
            if (dirname($dir) === $dir) {
                return new self($cwd, false);
            }
        }
    }

    public function path(string $rel = ''): string { return $rel === '' ? $this->root : "$this->root/$rel"; }

    /** .env del proyecto más el entorno real, que gana (como Kernel::boot) */
    public function env(): Env { return new Env([...Env::read($this->path('.env')), ...getenv()]); }

    public function debug(): bool { return $this->env()->get('APP_DEBUG') === '1'; }

    public function db(): Db { return Db::fromUrl($this->env()->get('DATABASE_URL'), $this->root); }

    /**
     * @param array<string, object> $services
     * @param bool $fresh recompila las rutas; con $cache false, sin leer ni escribir la caché
     */
    public function kernel(array $services = [], bool $fresh = false, bool $cache = true): Kernel
    {
        $this->found || throw new \RuntimeException(self::MISSING);
        $services = ['env' => $this->env(), ...$services];
        return Kernel::boot($this->root, $this->debug(), $services, $fresh ?: null, $cache, $this->plugins()->list);
    }

    /** @return list<Route> tabla de rutas compilada en fresco, sin tocar la caché */
    public function routes(): array { return $this->kernel(fresh: true, cache: false)->router()->routes(); }

    /** los de config/plugins.php; fuera de un proyecto, ninguno */
    public function plugins(): Plugins
    {
        return $this->plugins ??= Plugins::load($this->found ? "$this->root/config/plugins.php" : null);
    }

    /** migraciones de la app y de los plugins */
    public function migrator(?Db $db = null): Migrator
    {
        return $this->plugins()->migrator($db ?? $this->db(), "$this->root/database/migrations");
    }

    /** @return array<string, string> cabecera Authorization si hay token */
    public static function bearer(?string $token): array
    {
        return $token === null || $token === '' ? [] : ['authorization' => "Bearer $token"];
    }

    /** crea un archivo nuevo (falla si ya existe) dentro de la raíz */
    public function create(string $rel, string $content): void
    {
        $file = $this->inside($rel);
        $h = @fopen($file, 'x');
        if ($h === false) {
            throw new \RuntimeException(file_exists($file) ? "$rel ya existe" : "No se pudo crear $rel");
        }
        fwrite($h, $content);
        fclose($h);
    }

    /** escritura atómica (temporal en el mismo directorio + rename) dentro de la raíz */
    public function write(string $rel, string $content, int $mode = 0o644): void
    {
        $file = $this->inside($rel);
        $tmp = "$file." . bin2hex(random_bytes(8)) . '.tmp';
        $h = @fopen($tmp, 'x');
        // chmod antes de escribir: un secreto nunca queda en un archivo legible por otros
        $ok = $h !== false && chmod($tmp, $mode) && fwrite($h, $content) === strlen($content);
        $h === false || fclose($h);
        if (!$ok || !rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException("No se pudo escribir $rel");
        }
    }

    /** ruta absoluta de $rel con su directorio creado; rechaza .. y enlaces que salgan de la raíz */
    private function inside(string $rel): string
    {
        if ($rel === '' || str_starts_with($rel, '/') || in_array('..', explode('/', $rel), true)) {
            throw new \InvalidArgumentException("Ruta no válida: $rel");
        }
        $dir = $base = dirname($this->path($rel));
        while (!is_dir($base)) {
            $base = dirname($base);
        }
        [$real, $root] = [realpath($base), realpath($this->root)];
        if ($real === false || $root === false || !str_starts_with("$real/", rtrim($root, '/') . '/')) {
            throw new \InvalidArgumentException("$rel queda fuera del proyecto");
        }
        is_dir($dir) || mkdir($dir, 0o777, true) || is_dir($dir);
        return $real . substr($dir, strlen($base)) . '/' . basename($rel);
    }
}
