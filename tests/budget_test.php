<?php

declare(strict_types=1);

use Dot\Cli\Testing\T;

/*
 * Presupuesto del framework (PLAN.md, sección 2): el núcleo no crece sin decidirlo.
 */

/*
 * Línea de lógica: no vacía, no comentario ni docblock, y no solo llaves o cierres (`{`, `}`, `);`, `],`).
 * Es la métrica del presupuesto (decidido el 2026-10-24); el formato legible no se castiga.
 */
$logic = static fn (string $file): int => count(array_filter(
    file($file) ?: [],
    fn (string $line) => preg_match('~^\s*(?:$|//|#|/\*|\*|[\]\)\}\{]+[;,]?\s*$)~', $line) !== 1,
));

/** @return array<string, int> líneas físicas por archivo PHP bajo $dir */
$lines = static function (string $dir): array {
    if (!is_dir($dir)) {
        return [];
    }
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
            $out[$file->getPathname()] = count(file($file->getPathname()) ?: []);
        }
    }
    return $out;
};

$root = dirname(__DIR__);

return [
    'el núcleo cabe en 2.000 líneas de lógica' => function () use ($lines, $logic, $root): void {
        $total = array_sum(array_map($logic, array_keys($lines("$root/src"))));
        T::true($total <= 2000, "src/ tiene $total líneas de lógica (máximo 2.000)");
    },

    'ningún archivo del núcleo pasa de 250 líneas' => function () use ($lines, $root): void {
        $big = array_filter($lines("$root/src"), fn (int $n) => $n > 250);
        T::same([], $big, 'archivos demasiado largos');
    },

    'ninguna línea del núcleo pasa de 120 caracteres' => function () use ($lines, $root): void {
        $long = [];
        foreach (array_keys($lines("$root/src")) as $file) {
            foreach (file($file) ?: [] as $n => $line) {
                mb_strlen(rtrim($line, "\n")) > 120 && $long[] = basename($file) . ':' . ($n + 1);
            }
        }
        T::same([], $long, 'líneas demasiado largas');
    },

    'la CLI cabe en 650 líneas de lógica' => function () use ($lines, $logic, $root): void {
        $total = array_sum(array_map($logic, array_keys($lines("$root/cli"))));
        T::true($total <= 650, "cli/ tiene $total líneas de lógica (máximo 650)");
    },

    'sin dependencias en producción' => function () use ($root): void {
        $composer = json_decode((string) file_get_contents("$root/composer.json"), true, flags: JSON_THROW_ON_ERROR);
        $require = is_array($composer) ? ($composer['require'] ?? null) : null;
        if (!is_array($require)) {
            throw new Dot\Cli\Testing\Failure('composer.json sin "require"');
        }
        $extra = array_filter(
            array_keys($require),
            fn (int|string $pkg) => $pkg !== 'php' && !str_starts_with((string) $pkg, 'ext-'),
        );
        T::same([], array_values($extra), 'dependencias no permitidas');
    },

    'sin estado estático mutable en el núcleo' => function () use ($lines, $root): void {
        $found = [];
        foreach (array_keys($lines("$root/src")) as $file) {
            $code = (string) file_get_contents($file);
            // Propiedades static (con o sin tipo) y variables static en funciones; constantes y métodos no cuentan.
            if (preg_match('/\bstatic\s+(?:[?\w\\\\|]+\s+)?\$\w+/', $code) === 1) {
                $found[] = substr($file, strlen($root) + 1);
            }
        }
        T::same([], $found, 'archivos con estado estático');
    },
];
