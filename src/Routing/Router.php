<?php

declare(strict_types=1);

namespace Dot\Routing;

use Dot\Endpoint;
use Dot\Fail;

/**
 * Router de archivos: cada endpoints/*.php devuelve un Endpoint. La tabla compilada es
 * exportable (sin closures) y los archivos se cargan perezosamente al casar.
 *
 * @phpstan-type Route array{file: string, method: string, path: string, params: list<string>}
 * @phpstan-type Table array{v: int, routes: list<Route>, static: array<string, array<string, int>>, dynamic: array<string, string>}
 */
final class Router
{
    private const int VERSION = 1;

    /**
     * @param Table $table
     * @param array<int, Endpoint> $loaded
     */
    public function __construct(
        private readonly string $dir, private readonly array $table, private readonly ?string $cacheFile = null, private array $loaded = [],
    ) {}

    public static function fromDirectory(string $dir, ?string $cacheFile = null, bool $fresh = false): self
    {
        $dir = rtrim($dir, '/');
        /** @var Table|null $table */
        $table = $cacheFile !== null && !$fresh && is_file($cacheFile) ? require $cacheFile : null;
        if ($table !== null && $table['v'] === self::VERSION) {
            return new self($dir, $table, $cacheFile);
        }
        [$table, $loaded] = self::build($dir);
        if ($cacheFile !== null) {
            self::writeCache($table, $cacheFile);
        }
        return new self($dir, $table, $cacheFile, $loaded);
    }

    /** @param Table $table */
    public static function writeCache(array $table, string $file): void
    {
        $dir = dirname($file);
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (!(is_dir($dir) || mkdir($dir, 0o777, true) || is_dir($dir))
            || file_put_contents($tmp, '<?php return ' . var_export($table, true) . ";\n") === false || !rename($tmp, $file)) {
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

    /** @return iterable<int, Endpoint> */
    public function endpoints(): iterable
    {
        foreach (array_keys($this->table['routes']) as $idx) {
            yield $idx => $this->endpoint($idx);
        }
    }

    /** @return array{int, array<string, string>}|null índice de ruta y parámetros */
    private function find(string $method, string $path): ?array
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

    private function endpoint(int $idx): Endpoint
    {
        $file = $this->table['routes'][$idx]['file'];
        return $this->loaded[$idx] ??= is_file("$this->dir/$file") ? self::load($this->dir, $file) : throw new \LogicException(
            sprintf('caché de rutas obsoleta (falta %s/%s): borra %s', basename($this->dir), $file, $this->cacheFile ?? 'la caché'),
        );
    }

    private static function load(string $dir, string $file): Endpoint
    {
        $endpoint = require "$dir/$file";
        return $endpoint instanceof Endpoint ? $endpoint : throw new \LogicException(sprintf("%s/%s devolvió %s: ¿falta return? "
            . "debe ser `return Endpoint::get('/ruta', fn (\$input) => …);`", basename($dir), $file, get_debug_type($endpoint)));
    }

    /** @return array{Table, array<int, Endpoint>} */
    private static function build(string $dir): array
    {
        $routes = $static = $dynamic = $seen = $loaded = [];
        foreach (self::scan($dir) as $file) {
            $endpoint = self::load($dir, $file);
            [$method, $path, $params] = [strtoupper($endpoint->method), self::normalize($endpoint->path), $endpoint->params()];
            $where = basename($dir) . "/$file: $method $path";
            if (strpbrk(preg_replace(Endpoint::PARAM, '', $path) ?? '', '{}') !== false || count($params) !== count(array_unique($params))) {
                throw new \LogicException("Placeholders inválidos o repetidos en $where");
            }
            $key = $method . ' ' . preg_replace(Endpoint::PARAM, '{}', $path);
            if (isset($seen[$key])) {
                throw new \LogicException("Rutas que chocan: {$seen[$key]} y $where");
            }
            $seen[$key] = $where;
            $loaded[$idx = count($routes)] = $endpoint;
            $routes[] = ['file' => $file, 'method' => $method, 'path' => $path, 'params' => $params];
            if ($params === []) {
                $static[$method][$path] = $idx;
            } else {
                $dynamic[$method][] = $idx;
            }
        }
        $regexes = [];
        foreach ($dynamic as $method => $indexes) {
            usort($indexes, fn (int $a, int $b) => self::literals($routes[$b]['path']) <=> self::literals($routes[$a]['path']));
            $alternatives = array_map(fn (int $idx) => self::pattern($routes[$idx]['path']) . "(*MARK:$idx)", $indexes);
            $regexes[$method] = '~^(?|' . implode('|', $alternatives) . ')$~';
        }
        return [['v' => self::VERSION, 'routes' => $routes, 'static' => $static, 'dynamic' => $regexes], $loaded];
    }

    /** @return list<string> rutas relativas a $dir, sin los archivos que empiezan por _ */
    private static function scan(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        $paths = array_keys(iterator_to_array(new \RegexIterator($it, '~/(?!_)[^/]+\.php$~', flags: \RegexIterator::USE_KEY)));
        $files = array_map(fn (string $f) => substr($f, strlen($dir) + 1), $paths);
        sort($files);
        return $files;
    }

    private static function normalize(string $path): string
    {
        $path = rtrim(explode('?', $path, 2)[0], '/');
        return $path === '' ? '/' : $path;
    }

    private static function pattern(string $path): string
    {
        return implode('([^/]+)', array_map(fn (string $s) => preg_quote($s, '~'), preg_split(Endpoint::PARAM, $path) ?: []));
    }

    private static function literals(string $path): int
    {
        return count(array_filter(explode('/', $path), fn (string $s) => $s !== '' && !str_contains($s, '{')));
    }
}
