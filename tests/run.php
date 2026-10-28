<?php

declare(strict_types=1);

// Uso: composer test [-- filtro]. El runner vive en cli/Testing para que también lo usen los proyectos.
// También ejecuta los tests de cada plugin del repo (plugins/*/tests).
require __DIR__ . '/../vendor/autoload.php';
$files = [...glob(__DIR__ . '/*_test.php') ?: [], ...glob(dirname(__DIR__) . '/plugins/*/tests/*_test.php') ?: []];
exit(Dot\Cli\Testing\Runner::run($files, $argv[1] ?? '', Dot\Cli\Io::std()));
