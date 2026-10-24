<?php

declare(strict_types=1);

// Uso: composer test [-- filtro]. El runner vive en cli/Testing para que también lo usen los proyectos.
require __DIR__ . '/../vendor/autoload.php';
exit(Dot\Cli\Testing\Runner::run(glob(__DIR__ . '/*_test.php') ?: [], $argv[1] ?? '', Dot\Cli\Io::std()));
