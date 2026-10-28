<?php

declare(strict_types=1);

namespace Dot\Routing;

use Dot\Endpoint;
use Dot\Fail;

/**
 * Router de archivos: cada endpoints/*.php devuelve un Endpoint. La tabla compilada es
 * exportable (sin closures ni rutas absolutas) y los archivos se cargan perezosamente al casar.
 * Varios orígenes: '' es la app ("x.php") y cada plugin lleva su prefijo ("mail:send.php").
 *
 * @phpstan-type Route array{file: string, method: string, path: string, params: list<string>,
 *     roles: list<string>|null, group: string|null, guard: bool, tool: Tool|null}
 * @phpstan-import-type Tool from Endpoint
 * @phpstan-type Table array{
 *     v: int, origins: list<string>, routes: list<Route>, static: array<string, array<string, int>>,
 *     dynamic: array<string, string>, tools: array<string, int>,
 * }
 */
final class Router
{
    private const int VERSION = 6;

    /**
     * @param Table $table
     * @param array<int, Endpoint> $loaded
     * @param (\Closure(Endpoint): Endpoint)|null $prepare se aplica a cada endpoint cargado (el Kernel lo compila)
     * @param array<string, object> $scope variables visibles en cada archivo de endpoint (p. ej. $db)
     */
    public function __construct(
        private readonly Sources $dirs,
        private readonly array $table,
        private readonly ?string $cacheFile = null,
        private array $loaded = [],
        private readonly ?\Closure $prepare = null,
        private readonly array $scope = [],
    ) {}

    /**
     * @param (\Closure(Endpoint): Endpoint)|null $prepare
     * @param array<string, object> $scope
     */
    public static function fromDirectory(
        string $dir, ?string $cacheFile = null, bool $fresh = false, ?\Closure $prepare = null, array $scope = [],
    ): self {
        return self::fromDirectories(['' => $dir], $cacheFile, $fresh, $prepare, $scope);
    }

    /**
     * La caché se recompila si cambia la versión o la lista de orígenes.
     *
     * @param array<string, string> $dirs '' => endpoints de la app, nombre del plugin => los suyos
     * @param (\Closure(Endpoint): Endpoint)|null $prepare
     * @param array<string, object> $scope
     */
    public static function fromDirectories(
        array $dirs, ?string $cacheFile = null, bool $fresh = false, ?\Closure $prepare = null, array $scope = [],
    ): self {
        $dirs = new Sources($dirs);
        /** @var Table|null $table */
        $table = $cacheFile !== null && !$fresh && is_file($cacheFile) ? require $cacheFile : null;
        if ($table !== null && $table['v'] === self::VERSION && $table['origins'] === $dirs->origins()) {
            return new self($dirs, $table, $cacheFile, prepare: $prepare, scope: $scope);
        }
        [$table, $loaded] = self::build($dirs, $prepare, $scope);
        if ($cacheFile !== null) {
            self::writeCache($table, $cacheFile);
        }
        return new self($dirs, $table, $cacheFile, $loaded, $prepare, $scope);
    }

    /** @return string|null la primera ruta con roles (no pública) (p. ej. "POST /x"), según la tabla compilada */
    public function firstAuthenticated(): ?string
    {
        $route = array_find($this->table['routes'], fn (array $r) => $r['roles'] !== null);
        return $route === null ? null : "{$route['method']} {$route['path']}";
    }

    /** @param Table $table */
    public static function writeCache(array $table, string $file): void
    {
        $dir = dirname($file);
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (!(is_dir($dir) || mkdir($dir, 0o777, true) || is_dir($dir))
            || file_put_contents($tmp, '<?php return ' . var_export($table, true) . ";\n") === false
            || !rename($tmp, $file)) {
            throw new \RuntimeException("No se pudo escribir la caché de rutas $file");
        }
        function_exists('opcache_invalidate') && opcache_invalidate($file, true);
    }

    /** @return array{Endpoint, array<string, string>} el endpoint y sus parámetros decodificados */
    public function match(string $method, string $path): array
    {
        $method = strtoupper($method);
        $path = self::normalize($path);
        $found = $this->find($method, $path) ?? ($method === 'HEAD' ? $this->find('GET', $path) : null);
        if ($found !== null) {
            return [$this->endpoint($found[0]), $found[1]];
        }
        $methods = array_unique([...array_keys($this->table['static']), ...array_keys($this->table['dynamic'])]);
        $allow = array_values(array_filter($methods, fn (string $m) => $this->find($m, $path) !== null));
        $allow = in_array('GET', $allow, true) ? [...$allow, 'HEAD'] : $allow;
        sort($allow);
        throw $allow === [] ? Fail::notFound() : Fail::methodNotAllowed($allow);
    }

    /** @return array<string, int> nombre de herramienta MCP => índice de ruta, sin cargar archivos */
    public function tools(): array { return $this->table['tools']; }

    /** @return list<Route> tabla pública de rutas (comando routes, OpenAPI) */
    public function routes(): array { return $this->table['routes']; }

    /** @return iterable<int, Endpoint> */
    public function endpoints(): iterable
    {
        foreach (array_keys($this->table['routes']) as $idx) {
            yield $idx => $this->endpoint($idx);
        }
    }

    /** @return array{int, array<string, string>}|null índice y parámetros (método en mayúsculas, path normalizado) */
    public function find(string $method, string $path): ?array
    {
        if (isset($this->table['static'][$method][$path])) {
            return [$this->table['static'][$method][$path], []];
        }
        $regex = $this->table['dynamic'][$method] ?? null;
        if ($regex === null || preg_match($regex, $path, $m) !== 1) {
            return null;
        }
        $idx = (int) $m['MARK'];
        $params = [];
        foreach ($this->table['routes'][$idx]['params'] as $i => $name) {
            $params[$name] = rawurldecode($m[$i + 1] ?? '');
        }
        return [$idx, $params];
    }

    public function endpoint(int $idx): Endpoint
    {
        [$path, $label] = $this->dirs->locate($this->table['routes'][$idx]['file']);
        if (!isset($this->loaded[$idx]) && !is_file($path)) {
            $cache = $this->cacheFile ?? 'la caché';
            throw new \LogicException("caché de rutas obsoleta (falta $label): borra $cache");
        }
        return $this->loaded[$idx] ??= self::load($path, $label, $this->prepare, $this->scope);
    }

    /**
     * @param (\Closure(Endpoint): Endpoint)|null $prepare
     * @param array<string, object> $scope
     */
    private static function load(string $path, string $label, ?\Closure $prepare, array $scope): Endpoint
    {
        $endpoint = (static function (string $__f, array $__s): mixed {
            extract($__s, EXTR_SKIP);
            return require $__f;
        })($path, $scope);
        if (!$endpoint instanceof Endpoint) {
            throw new \LogicException(sprintf(
                "%s devolvió %s: ¿falta return? debe ser `return Endpoint::get('/ruta', fn (\$input) => …);`",
                $label, get_debug_type($endpoint),
            ));
        }
        try {
            return $prepare === null ? $endpoint : $prepare($endpoint);
        } catch (\LogicException $e) {
            $where = sprintf('%s: %s %s', $label, strtoupper($endpoint->method), $endpoint->path);
            throw new \LogicException("$where: {$e->getMessage()}", previous: $e);
        }
    }

    /**
     * @param (\Closure(Endpoint): Endpoint)|null $prepare
     * @param array<string, object> $scope
     * @return array{Table, array<int, Endpoint>}
     */
    private static function build(Sources $dirs, ?\Closure $prepare, array $scope): array
    {
        $routes = $static = $dynamic = $seen = $loaded = $tools = [];
        foreach ($dirs->files() as $file) {
            [$abs, $label] = $dirs->locate($file);
            $endpoint = self::load($abs, $label, $prepare, $scope);
            [$method, $path] = [strtoupper($endpoint->method), self::normalize($endpoint->path)];
            $params = $endpoint->params();
            $where = "$label: $method $path";
            $stray = strpbrk(preg_replace(Endpoint::PARAM, '', $path) ?? '', '{}') !== false;
            if ($stray || count($params) !== count(array_unique($params))) {
                throw new \LogicException("Placeholders inválidos o repetidos en $where");
            }
            $key = $method . ' ' . preg_replace(Endpoint::PARAM, '{}', $path);
            if (isset($seen[$key])) {
                throw new \LogicException("Rutas que chocan: {$seen[$key]} y $where");
            }
            $seen[$key] = $where;
            if (($tool = $endpoint->tool) !== null && isset($tools[$tool['name']])) {
                throw new \LogicException("Herramienta MCP «{$tool['name']}» repetida en $where");
            }
            $loaded[$idx = count($routes)] = $endpoint;
            $tool === null || $tools[$tool['name']] = $idx;
            $roles = $endpoint->meta['roles'] ?? null;
            $roles = is_array($roles) ? array_values(array_filter($roles, is_string(...))) : null;
            $group = is_string($g = $endpoint->meta['group'] ?? null) ? $g : null;
            $routes[] = ['file' => $file, 'method' => $method, 'path' => $path, 'params' => $params,
                'roles' => $roles, 'group' => $group, 'guard' => $endpoint->guard !== null, 'tool' => $tool];
            if ($params === []) {
                $static[$method][$path] = $idx;
            } else {
                $dynamic[$method][] = $idx;
            }
        }
        $regexes = [];
        foreach ($dynamic as $method => $indexes) {
            $literals = fn (int $idx) => self::literals($routes[$idx]['path']);
            usort($indexes, fn (int $a, int $b) => $literals($b) <=> $literals($a));
            $alternatives = array_map(fn (int $idx) => self::pattern($routes[$idx]['path']) . "(*MARK:$idx)", $indexes);
            $regexes[$method] = '~^(?|' . implode('|', $alternatives) . ')$~';
        }
        $table = ['v' => self::VERSION, 'origins' => $dirs->origins(), 'routes' => $routes, 'static' => $static];
        return [[...$table, 'dynamic' => $regexes, 'tools' => $tools], $loaded];
    }

    private static function normalize(string $path): string
    {
        $path = rtrim(explode('?', $path, 2)[0], '/');
        return $path === '' ? '/' : $path;
    }

    private static function pattern(string $path): string
    {
        $literals = preg_split(Endpoint::PARAM, $path) ?: [];
        return implode('([^/]+)', array_map(fn (string $s) => preg_quote($s, '~'), $literals));
    }

    private static function literals(string $path): int
    {
        return count(array_filter(explode('/', $path), fn (string $s) => $s !== '' && !str_contains($s, '{')));
    }
}
