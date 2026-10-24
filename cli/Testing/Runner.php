<?php

declare(strict_types=1);

namespace Dot\Cli\Testing;

use Dot\Cli\Io;

/**
 * Runner de tests sin dependencias. Cada archivo *_test.php devuelve ['descripción' => fn () => ...].
 * Solo imprime fallos y un resumen; el filtro casa con «archivo › descripción».
 */
final class Runner
{
    /**
     * @param list<string> $files
     * @return int 0 si todo pasa
     */
    public static function run(array $files, string $filter, Io $io): int
    {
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
                try {
                    is_callable($test) ? $test() : throw new Failure('no es invocable');
                    $passed++;
                } catch (Failure $e) {
                    $failed[] = "$label: {$e->getMessage()}";
                } catch (\Throwable $e) {
                    $failed[] = "$label: " . $e::class . ": {$e->getMessage()} ({$e->getFile()}:{$e->getLine()})";
                }
            }
        }
        array_map(fn (string $line) => $io->line("✗ $line"), $failed);
        $ms = round((hrtime(true) - $start) / 1e6);
        $io->line(sprintf('%s %d ok, %d fallos (%d ms)', $failed === [] ? '✓' : '✗', $passed, count($failed), $ms));
        return $failed === [] ? 0 : 1;
    }
}
