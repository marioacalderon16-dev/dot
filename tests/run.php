<?php

declare(strict_types=1);

/*
 * Runner de tests sin dependencias. Cada archivo tests/*_test.php devuelve
 * ['descripción' => fn () => ...]. Solo imprime fallos y un resumen.
 * Uso: composer test [-- filtro]  (filtra por nombre de archivo o descripción)
 */

use Dot\Tests\Failure;

require __DIR__ . '/../vendor/autoload.php';

$filter = $argv[1] ?? '';
$files = glob(__DIR__ . '/*_test.php') ?: [];
sort($files);

$passed = 0;
$failed = [];
$start = hrtime(true);

foreach ($files as $file) {
    $tests = require $file;
    if (!is_array($tests)) {
        $failed[] = basename($file) . ': no devuelve un array de tests';
        continue;
    }
    foreach ($tests as $name => $test) {
        $label = basename($file, '_test.php') . ' › ' . $name;
        if ($filter !== '' && !str_contains($label, $filter)) {
            continue;
        }
        if (!is_callable($test)) {
            $failed[] = "$label: no es invocable";
            continue;
        }
        try {
            $test();
            $passed++;
        } catch (Failure $e) {
            $failed[] = "$label: {$e->getMessage()}";
        } catch (\Throwable $e) {
            $failed[] = "$label: " . $e::class . ": {$e->getMessage()} ({$e->getFile()}:{$e->getLine()})";
        }
    }
}

foreach ($failed as $line) {
    echo "✗ $line\n";
}
$ms = round((hrtime(true) - $start) / 1e6);
printf("%s %d ok, %d fallos (%d ms)\n", $failed === [] ? '✓' : '✗', $passed, count($failed), $ms);
exit($failed === [] ? 0 : 1);
