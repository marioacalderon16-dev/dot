<?php

declare(strict_types=1);

use Dot\Auth\Groups;
use Dot\Endpoint;
use Dot\Cli\Testing\T;

$message = fn (callable $fn): string => T::throws(LogicException::class, $fn)->getMessage();
$config = function (string $php): string {
    $f = sys_get_temp_dir() . '/dot-groups-' . bin2hex(random_bytes(4)) . '.php';
    file_put_contents($f, "<?php return $php;");
    register_shutdown_function(fn () => @unlink($f));
    return $f;
};

return [
    'integrados y sin archivo' => function (): void {
        $g = Groups::fromFile('/no/existe.php');
        T::same([null, [], [], ['admin'], ['admin', 'editor']], array_map($g->roles(...), ['public', 'protected', 'authenticated', 'admin', 'staff']));
    },
    'propios desde archivo; admin se puede redefinir' => function () use ($config): void {
        $g = Groups::fromFile($config("['billing' => ['admin', 'finance'], 'admin' => ['root']]"));
        T::same([['admin', 'finance'], ['root']], [$g->roles('billing'), $g->roles('admin')]);
    },
    'desconocido, con sugerencia por errata' => function () use ($message): void {
        $m = $message(fn () => new Groups()->roles('admn'));
        T::same("grupo 'admn' desconocido; ¿quisiste decir 'admin'? (disponibles: public, protected, authenticated, admin, staff)", $m);
        T::true(!str_contains($message(fn () => new Groups()->roles('zzzzzzzz')), 'quisiste'));
    },
    'redefinir integrados, roles malos y nombre malo lanzan' => function () use ($message, $config): void {
        T::same("grupo 'public': nombre no válido o integrado (public, protected…)", $message(fn () => new Groups(['public' => ['x']])));
        T::true(str_contains($message(fn () => new Groups(['authenticated' => ['x']])), 'integrado'));
        foreach ([[], ['a' => 'x'], ['ok', 3], 'admin', null] as $roles) {
            T::same("grupo 'billing': los roles deben ser una lista no vacía de strings", $message(fn () => new Groups(['billing' => $roles])));
        }
        T::true(str_contains($message(fn () => new Groups(['Billing' => ['x']])), 'no válido'));
        T::true(str_contains($message(fn () => Groups::fromFile($config("['billing' => ['roles' => ['x']]]"))), "grupo 'billing'"));
        T::true(str_contains($message(fn () => Groups::fromFile($config("'x'"))), 'debe devolver un array'));
    },
    'apply: por defecto protected, meta roles y errores con la solución (el Router añade archivo y ruta)' => function () use ($message): void {
        $g = new Groups();
        $e = $g->apply(Endpoint::get('/x', fn () => null));
        T::same(['protected', []], [$e->meta['group'], $e->meta['roles']]);
        T::same(['admin', 'editor'], $g->apply(Endpoint::get('/x', fn () => null)->group('staff'))->meta['roles']);
        T::same([], $g->apply(Endpoint::get('/x', fn () => null)->group('authenticated'))->meta['roles']);
        $public = $g->apply(Endpoint::get('/x', fn () => null)->group('public'));
        T::true(array_key_exists('roles', $public->meta) && $public->meta['roles'] === null);
        $guarded = Endpoint::get('/x', fn () => null)->group('public')->guard(fn () => true);
        T::same("->guard() en una ruta pública (grupo 'public'): usa un grupo con auth", $message(fn () => $g->apply($guarded)));
        T::same("el grupo debe ser un string, p. ej. ->group('admin')", $message(fn () => $g->apply(Endpoint::post('/y', fn () => null)->with('group', 1))));
    },
];
