<?php

declare(strict_types=1);

namespace Dot;

/**
 * Entorno de la app (servicio `env`). read() es puro: no toca putenv ni $_ENV. Admite comentarios
 * (`#` al principio o tras un espacio), comillas y el prefijo export.
 */
final readonly class Env
{
    private const string LINE = '~^\s*(?:export\s+)?([A-Za-z_]\w*)\s*=\s*'
        . '(?:"([^"]*)"|\'([^\']*)\'|([^#\s].*?))?(?:\s+#.*)?\s*$~';

    /** @param array<string, string> $vars */
    public function __construct(private array $vars = []) {}

    public function get(string $key, ?string $default = null): ?string { return $this->vars[$key] ?? $default; }

    public function require(string $key): string
    {
        $value = $this->vars[$key] ?? '';
        return $value !== '' ? $value : throw new \LogicException("falta $key en .env o en el entorno");
    }

    /** @return array<string, string> vacío si el archivo no existe; cada línea inválida va a error_log */
    public static function read(string $file): array
    {
        $vars = [];
        foreach ((is_file($file) ? file($file, FILE_IGNORE_NEW_LINES) : false) ?: [] as $n => $line) {
            if (preg_match(self::LINE, $line, $m, PREG_UNMATCHED_AS_NULL) === 1) {
                $vars[$m[1]] = $m[2] ?? $m[3] ?? $m[4] ?? '';
            } elseif (trim($line) !== '' && !str_starts_with(ltrim($line), '#')) {
                error_log(sprintf('Dot\Env: línea %d de %s no válida', $n + 1, $file));
            }
        }
        return $vars;
    }
}
