<?php

declare(strict_types=1);

use Dot\Env;
use Dot\Http\Request;
use Dot\Kernel;
use Dot\Cli\Testing\T;

$tmp = function (string $env): string {
    $root = sys_get_temp_dir() . '/dot-env-' . bin2hex(random_bytes(4));
    register_shutdown_function(fn () => exec('rm -rf ' . escapeshellarg($root)));
    mkdir($root);
    file_put_contents("$root/.env", $env);
    return $root;
};

return [
    'comentarios, comillas, export y # dentro del valor' => function () use ($tmp): void {
        $root = $tmp(implode("\n", [
            '# comentario', '', 'A=1', 'B = dos palabras  # cola', 'export C="con # dentro"', "D='simple'",
            'E=', 'no es una línea', '  export F = x', 'P=p#ss', 'G= # vacío',
        ]));
        $log = (string) tempnam(sys_get_temp_dir(), 'dot');
        ini_set('error_log', $log);
        $vars = Env::read("$root/.env");
        ini_set('error_log', '/dev/null');
        T::same(['A' => '1', 'B' => 'dos palabras', 'C' => 'con # dentro', 'D' => 'simple', 'E' => '', 'F' => 'x',
            'P' => 'p#ss', 'G' => ''], $vars);
        $logged = (string) file_get_contents($log);
        unlink($log);
        T::true(str_contains($logged, 'línea 8 de') && substr_count($logged, 'Dot\Env') === 1, $logged);
        T::same([], Env::read("$root/no-existe"));
        T::same(false, getenv('A'));
    },
    'Env::get y require' => function (): void {
        $env = new Env(['A' => '1', 'E' => '']);
        T::same(['1', null, 'd'], [$env->get('A'), $env->get('X'), $env->get('X', 'd')]);
        T::same('1', $env->require('A'));
        $m = T::throws(LogicException::class, fn () => $env->require('E'))->getMessage();
        T::same('falta E en .env o en el entorno', $m);
    },
    'Kernel lee .env, el entorno real gana y una URL mala falla al usarse' => function () use ($tmp): void {
        if (getenv('DATABASE_URL') !== false) {
            return;
        }
        $root = $tmp("DATABASE_URL=mysql://u:p@h/d\n");
        $data = Kernel::boot($root, true)->handle(Request::create('GET', '/x'))->status;
        T::same(404, $data);
        putenv('DATABASE_URL=sqlite::memory:');
        try {
            $env = new ReflectionProperty(Kernel::class, 'services')->getValue(Kernel::boot($root));
            T::true(is_array($env) && $env['env'] instanceof Env && $env['env']->get('DATABASE_URL') === 'sqlite::memory:');
        } finally {
            putenv('DATABASE_URL');
        }
        $custom = new Env(['X' => 'y']);
        $services = new ReflectionProperty(Kernel::class, 'services')->getValue(Kernel::boot($root, services: ['env' => $custom]));
        T::true(is_array($services) && $services['env'] === $custom);
    },
];
