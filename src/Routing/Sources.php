<?php

declare(strict_types=1);

namespace Dot\Routing;

/**
 * Los directorios de endpoints por origen: '' es la app y cada plugin va por su nombre. Los archivos se nombran
 * relativos a su origen ("users.php", "mail:send.php"), así la caché no guarda rutas absolutas.
 */
final readonly class Sources
{
    /** @var array<string, string> */
    private array $dirs;

    /** @param array<string, string> $dirs origen => directorio */
    public function __construct(array $dirs)
    {
        $this->dirs = array_map(fn (string $d) => rtrim($d, '/'), $dirs);
    }

    /** @return list<string> */
    public function origins(): array { return array_map(strval(...), array_keys($this->dirs)); }

    /** @return list<string> todos los archivos de endpoints, por origen y en orden alfabético dentro de cada uno */
    public function files(): array
    {
        $files = [];
        foreach ($this->dirs as $origin => $dir) {
            foreach (self::scan($dir, $origin === '') as $f) {
                $files[] = $origin === '' ? $f : "$origin:$f";
            }
        }
        return $files;
    }

    /** @return array{string, string} ruta absoluta y etiqueta para mensajes ("endpoints/x.php", "mail:send.php") */
    public function locate(string $file): array
    {
        [$origin, $rel] = str_contains($file, ':') ? explode(':', $file, 2) : ['', $file];
        $dir = $this->dirs[$origin] ?? throw new \LogicException("caché de rutas obsoleta (origen «{$origin}»)");
        return ["$dir/$rel", $origin === '' ? basename($dir) . "/$rel" : $file];
    }

    /** @return list<string> rutas relativas a $dir, sin los archivos que empiezan por _ */
    private static function scan(string $dir, bool $app): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        $php = new \RegexIterator($it, '~/(?!_)[^/]+\.php$~', flags: \RegexIterator::USE_KEY);
        $paths = array_keys(iterator_to_array($php));
        $files = array_map(fn (string $f) => substr($f, strlen($dir) + 1), $paths);
        sort($files);
        $bad = $app ? array_find($files, fn (string $f) => str_contains($f, ':')) : null;
        $bad === null || throw new \LogicException(basename($dir) . "/$bad: el nombre no puede llevar «:»");
        return $files;
    }
}
