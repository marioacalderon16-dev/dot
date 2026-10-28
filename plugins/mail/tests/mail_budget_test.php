<?php

declare(strict_types=1);

use Dot\Cli\Testing\T;

/*
 * Presupuesto del plugin de correo: misma métrica que tests/budget_test.php del framework.
 */
$logic = static fn (string $file): int => count(array_filter(
    file($file) ?: [],
    fn (string $line) => preg_match('~^\s*(?:$|//|#|/\*|\*|[\]\)\}\{]+[;,]?\s*$)~', $line) !== 1,
));

/** @return list<string> */
$files = static function (string $dir): array {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    $out = [];
    foreach ($it as $file) {
        $file instanceof SplFileInfo && $file->getExtension() === 'php' && $out[] = $file->getPathname();
    }
    return $out;
};

$src = dirname(__DIR__) . '/src';

return [
    'plugins/mail/src cabe en 350 líneas de lógica' => function () use ($logic, $files, $src): void {
        $total = array_sum(array_map($logic, $files($src)));
        T::true($total <= 350, "plugins/mail/src tiene $total líneas de lógica (máximo 350)");
    },

    'ningún archivo del plugin pasa de 250 líneas ni de 120 caracteres de ancho' => function () use ($files, $src): void {
        $bad = [];
        foreach ($files($src) as $file) {
            $lines = file($file) ?: [];
            count($lines) > 250 && $bad[] = basename($file);
            foreach ($lines as $n => $line) {
                mb_strlen(rtrim($line, "\n")) > 120 && $bad[] = basename($file) . ':' . ($n + 1);
            }
        }
        T::same([], $bad, 'archivos o líneas demasiado largos');
    },

    'sin estado estático mutable en el plugin' => function () use ($files, $src): void {
        $found = array_filter($files($src), fn (string $f) => preg_match(
            '/\bstatic\s+(?:[?\w\\\\|]+\s+)?\$\w+/',
            (string) file_get_contents($f),
        ) === 1);
        T::same([], array_values($found), 'archivos con estado estático');
    },
];
