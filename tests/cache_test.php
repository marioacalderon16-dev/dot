<?php

declare(strict_types=1);

use Dot\Routing\Router;
use Dot\Tests\Loaded;
use Dot\Cli\Testing\T;

$dir = __DIR__ . '/fixtures/endpoints';
$tmp = sys_get_temp_dir() . '/dot-cache-' . bin2hex(random_bytes(6));
$file = "$tmp/sub/routes.php";
$cleanup = function () use ($tmp): void {
    array_map(unlink(...), glob("$tmp/*/*") ?: []);
    array_map(rmdir(...), glob("$tmp/*") ?: []);
    is_dir($tmp) && rmdir($tmp);
};
register_shutdown_function($cleanup);

return [
    'la tabla es exportable sin Closure' => function () use ($dir, $file): void {
        Router::fromDirectory($dir, $file, fresh: true);
        $code = (string) file_get_contents($file);
        T::true(!str_contains($code, 'Closure'), 'la tabla contiene closures');
        T::same(require $file, eval('?>' . $code));
    },
    'ida y vuelta da los mismos matches' => function () use ($dir, $file): void {
        $fresh = Router::fromDirectory($dir, $file, fresh: true);
        $cached = Router::fromDirectory($dir, $file);
        foreach (['GET /', 'GET /users/me', 'GET /users/7', 'GET /posts/1/comments/2', 'POST /users'] as $req) {
            [$m, $p] = explode(' ', $req);
            [$a, $pa] = $fresh->match($m, $p);
            [$b, $pb] = $cached->match($m, $p);
            T::same([$a->method, $a->path, $pa], [$b->method, $b->path, $pb], $req);
        }
    },
    'con caché solo se requiere el archivo que casa' => function () use ($dir, $file): void {
        Router::fromDirectory($dir, $file, fresh: true);
        Loaded::$files = [];
        Router::fromDirectory($dir, $file)->match('GET', '/users/42');
        T::same(['show.php'], Loaded::$files);
    },
    'caché obsoleta lanza con instrucciones' => function () use ($tmp): void {
        mkdir("$tmp/endpoints", 0o777, true);
        file_put_contents("$tmp/endpoints/x.php", "<?php return Dot\\Endpoint::get('/x', fn () => 1);");
        Router::fromDirectory("$tmp/endpoints", "$tmp/var/routes.php", fresh: true);
        unlink("$tmp/endpoints/x.php");
        $e = T::throws(LogicException::class, fn () => Router::fromDirectory("$tmp/endpoints", "$tmp/var/routes.php")->match('GET', '/x'));
        T::same("caché de rutas obsoleta (falta endpoints/x.php): borra $tmp/var/routes.php", $e->getMessage());
    },
    'escritura atómica' => function () use ($dir, $file, $cleanup): void {
        $table = require $file;
        Router::fromDirectory($dir, $file, fresh: true);
        T::same([$file], glob(dirname($file) . '/*'), 'quedan temporales');
        T::same($table, require $file);
        $cleanup();
        T::true(!is_dir(dirname($file)));
    },
];
