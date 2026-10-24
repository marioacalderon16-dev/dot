<?php

declare(strict_types=1);

use Dot\Cli\Testing\T;
use Dot\Db\Db;
use Dot\Http\Request;
use Dot\Kernel;

/** Kernel sobre un directorio temporal con endpoints/ y config/ del fixture. */
$boot = function (string $fixture): Kernel {
    $root = sys_get_temp_dir() . '/dot-rules-' . bin2hex(random_bytes(4));
    mkdir($root);
    symlink(__DIR__ . "/fixtures/$fixture/config", "$root/config");
    symlink(__DIR__ . '/fixtures/rules/endpoints', "$root/endpoints");
    try {
        return Kernel::boot($root, true, ['db' => Db::memory()]);
    } finally {
        exec('rm -rf ' . escapeshellarg($root));
    }
};

return [
    'config/rules.php añade reglas propias al validador' => function () use ($boot): void {
        $k = $boot('rules');
        T::same(200, $k->handle(Request::create('POST', '/tags', ['slug' => 'hola-mundo']))->status);
        $bad = $k->handle(Request::create('POST', '/tags', ['slug' => 'Hola Mundo']));
        T::same(422, $bad->status);
        T::true(str_contains($bad->body, 'solo admite minúsculas'), 'mensaje de la regla propia');
    },

    'config/rules.php no puede redefinir unique' => function () use ($boot): void {
        $e = T::throws(LogicException::class, fn () => $boot('rulesbad'));
        T::true(str_contains($e->getMessage(), 'sin redefinir'), $e->getMessage());
    },
];
