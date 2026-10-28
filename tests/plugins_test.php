<?php

declare(strict_types=1);

use Dot\Auth\Authenticate;
use Dot\Cli\Testing\T;
use Dot\Db\Db;
use Dot\Endpoint;
use Dot\Env;
use Dot\Http\Idempotency;
use Dot\Http\Request;
use Dot\Http\Response;
use Dot\Kernel;
use Dot\Plugins;
use Dot\Tests\Fixture\FakePlugin;
use Dot\Tests\Fixture\HelloCommand;

ini_set('error_log', '/dev/null');

$secret = ['JWT_SECRET' => 'una-clave-de-pruebas-de-32-bytes!'];
$php = fn (string $code): string => "<?php\n\ndeclare(strict_types=1);\n\nuse Dot\\Endpoint;\n\nreturn $code;\n";
/**
 * Directorio temporal con $files, ejecuta $test y lo borra.
 *
 * @param array<string, string> $files
 */
$inTmp = function (array $files, Closure $test): void {
    $dir = sys_get_temp_dir() . '/dot-plugins-' . bin2hex(random_bytes(4));
    try {
        foreach ($files as $rel => $content) {
            is_dir(dirname("$dir/$rel")) || mkdir(dirname("$dir/$rel"), 0o777, true);
            file_put_contents("$dir/$rel", $content);
        }
        is_dir("$dir/endpoints") || mkdir("$dir/endpoints", 0o777, true);
        $test($dir);
    } finally {
        exec('rm -rf ' . escapeshellarg($dir));
    }
};
/**
 * Kernel sin debug sobre $root con la lista de plugins dada.
 *
 * @param list<Dot\Plugin> $plugins
 * @param array<string, string> $env
 * @param array<string, object> $services
 */
function pluginBoot(string $root, array $plugins, array $env = [], array $services = [], bool $cache = false): Kernel
{
    return Kernel::boot($root, false, ['env' => new Env($env), 'db' => Db::memory(), ...$services], false, $cache, $plugins);
}

$boot = pluginBoot(...);
$fails = fn (Closure $fn): string => T::throws(LogicException::class, $fn)->getMessage();
$stage = fn (string $tag): Closure => fn (Request $r, Endpoint $e, Closure $next): Response => Response::json([$tag]);

return [
    'stages: auth, los de los plugins en orden e Idempotency' => function () use ($inTmp, $boot, $secret, $stage): void {
        $inTmp([], function (string $root) use ($boot, $secret, $stage): void {
            [$a, $b] = [$stage('a'), $stage('b')];
            $k = $boot($root, [new FakePlugin('uno', stages: [$a]), new FakePlugin('dos', stages: [$b])], $secret);
            $stages = new ReflectionProperty(Kernel::class, 'stages')->getValue($k);
            $stages = is_array($stages) ? array_values($stages) : [];
            T::true(count($stages) === 4, 'cuatro stages');
            T::true($stages[0] instanceof Authenticate && $stages[3] instanceof Idempotency, 'auth primero, idempotencia última');
            T::true($stages[1] === $a && $stages[2] === $b, 'los de los plugins en el orden de la lista');
        });
    },

    'rutas: choque app/plugin y plugin/plugin nombrando los dos archivos' => function () use ($inTmp, $boot, $php, $fails): void {
        $ping = $php("Endpoint::get('/ping', fn () => [])->group('public')");
        $files = ['endpoints/ping.php' => $ping, 'p1/ping.php' => $ping, 'p2/otro.php' => $ping];
        $inTmp($files, function (string $root) use ($boot, $fails): void {
            $m = $fails(fn () => $boot($root, [new FakePlugin('p1', endpoints: "$root/p1")]));
            T::same('Rutas que chocan: endpoints/ping.php: GET /ping y p1:ping.php: GET /ping', $m);
            rename("$root/endpoints/ping.php", "$root/endpoints/_off.php");
            $two = [new FakePlugin('p1', endpoints: "$root/p1"), new FakePlugin('p2', endpoints: "$root/p2")];
            T::same('Rutas que chocan: p1:ping.php: GET /ping y p2:otro.php: GET /ping', $fails(fn () => $boot($root, $two)));
        });
    },

    'servicios: un plugin no repite uno del núcleo ni de otro plugin' => function () use ($inTmp, $boot, $fails): void {
        $inTmp([], function (string $root) use ($boot, $fails): void {
            $m = $fails(fn () => $boot($root, [new FakePlugin('p1', services: ['db' => new stdClass()])]));
            T::same('servicio «db»: núcleo y p1', $m);
            $two = [new FakePlugin('p1', ['x' => new stdClass()]), new FakePlugin('p2', ['x' => new stdClass()])];
            T::same('servicio «x»: p1 y p2', $fails(fn () => $boot($root, $two)));
        });
    },

    'servicios: el inyectado gana al del plugin y los plugins ven los anteriores' => function () use ($inTmp, $boot, $php): void {
        $files = ['endpoints/v.php' => $php("Endpoint::get('/v', fn () => ['v' => \$clock->v])->group('public')")];
        $inTmp($files, function (string $root) use ($boot): void {
            $plugin = new FakePlugin('p1', ['clock' => (object) ['v' => 'plugin']]);
            T::same(['v' => 'plugin'], $boot($root, [$plugin])->handle(Request::create('GET', '/v'))->data());
            $k = $boot($root, [$plugin], services: ['clock' => (object) ['v' => 'test']]);
            T::same(['v' => 'test'], $k->handle(Request::create('GET', '/v'))->data());
            $seen = new ArrayObject();
            $spy = new class ($seen) extends Dot\Plugin {
                /** @param ArrayObject<int, string> $seen */
                public function __construct(private ArrayObject $seen) {}
                public function name(): string { return 'espia'; }
                public function services(Env $env, array $services, string $root): array
                {
                    $this->seen->exchangeArray([...array_keys($services), $root]);
                    return [];
                }
            };
            new Plugins([$plugin, $spy])->services(new Env(), ['db' => Db::memory()], ['test' => new stdClass()], '/raiz');
            T::same(['db', 'clock', 'test', '/raiz'], $seen->getArrayCopy());
        });
    },

    'reglas: choque con las de la DB, la app y otro plugin' => function () use ($inTmp, $boot, $fails): void {
        $rule = fn (): ?string => null;
        $files = ['config/rules.php' => "<?php\nreturn ['slug' => fn () => null];\n"];
        $inTmp($files, function (string $root) use ($boot, $fails, $rule): void {
            T::same('regla «unique»: núcleo y p1', $fails(fn () => $boot($root, [new FakePlugin('p1', rules: ['unique' => $rule])])));
            T::same('regla «slug»: app y p1', $fails(fn () => $boot($root, [new FakePlugin('p1', rules: ['slug' => $rule])])));
            $two = [new FakePlugin('p1', rules: ['r' => $rule]), new FakePlugin('p2', rules: ['r' => $rule])];
            T::same('regla «r»: p1 y p2', $fails(fn () => $boot($root, $two)));
        });
    },

    'nombres de plugin inválidos, repetidos o plugins.php con otra forma' => function () use ($inTmp, $fails): void {
        foreach (['App', 'app', 'core', 'x_y', '1a', str_repeat('a', 33), ''] as $bad) {
            T::true(str_contains($fails(fn () => new Plugins([new FakePlugin($bad)])), 'no válido'), $bad);
        }
        new Plugins([new FakePlugin('mail'), new FakePlugin('a-1'), new FakePlugin(str_repeat('a', 32))]);
        T::true(str_contains($fails(fn () => new Plugins([new FakePlugin('a'), new FakePlugin('a')])), 'repetido'));
        $inTmp(['config/plugins.php' => "<?php\nreturn ['x' => 1];\n"], function (string $root) use ($fails): void {
            $m = $fails(fn () => Plugins::load("$root/config/plugins.php"));
            T::true(str_contains($m, 'debe devolver una lista de plugins: return [new'), $m);
        });
        T::same([], Plugins::load('/no/existe/plugins.php')->list);
    },

    'ruta de plugin protected por defecto (401) y public si lo declara' => function () use ($inTmp, $boot, $php, $secret): void {
        $files = ['p/priv.php' => $php("Endpoint::get('/priv', fn () => ['ok' => 1])"),
            'p/pub.php' => $php("Endpoint::get('/pub', fn () => ['ok' => 1])->group('public')")];
        $inTmp($files, function (string $root) use ($boot, $secret): void {
            $k = $boot($root, [new FakePlugin('p', endpoints: "$root/p")], $secret);
            T::same(401, $k->handle(Request::create('GET', '/priv'))->status);
            T::same(200, $k->handle(Request::create('GET', '/pub'))->status);
            $m = T::throws(LogicException::class, fn () => $boot($root, [new FakePlugin('p', endpoints: "$root/p")]));
            T::true(str_contains($m->getMessage(), 'GET /priv requiere JWT_SECRET'), $m->getMessage());
        });
    },

    'caché: sin rutas absolutas, con prefijo de origen y recompilada si cambian los plugins' => function () use ($inTmp, $boot, $php): void {
        $files = ['endpoints/a.php' => $php("Endpoint::get('/a', fn () => [])->group('public')"),
            'p/b.php' => $php("Endpoint::get('/b', fn () => [])->group('public')")];
        $inTmp($files, function (string $root) use ($boot): void {
            $boot($root, [new FakePlugin('p', endpoints: "$root/p")], cache: true);
            $code = (string) file_get_contents("$root/var/cache/routes.php");
            T::true(!str_contains($code, $root) && !str_contains($code, sys_get_temp_dir()), $code);
            $table = require "$root/var/cache/routes.php";
            T::same(['a.php', 'p:b.php'], array_column(is_array($table) && is_array($table['routes'] ?? null) ? $table['routes'] : [], 'file'));
            T::same(200, $boot($root, [new FakePlugin('p', endpoints: "$root/p")], cache: true)
                ->handle(Request::create('GET', '/b'))->status);
            T::same(404, $boot($root, [], cache: true)->handle(Request::create('GET', '/b'))->status);
            $again = require "$root/var/cache/routes.php";
            T::same([''], is_array($again) ? $again['origins'] ?? null : null);
        });
    },

    'migraciones: con prefijo, primero los plugins en orden, idempotentes' => function () use ($inTmp): void {
        $files = ['m/app/001_app.sql' => 'CREATE TABLE app_t (id INTEGER);',
            'm/app/010_app.sql' => 'CREATE TABLE app_u (id INTEGER);', 'm/app/2_app.sql' => 'CREATE TABLE app_v (id INTEGER);',
            'm/b/001_b.sql' => 'CREATE TABLE b_t (id INTEGER);', 'm/a/001_a.sql' => 'CREATE TABLE a_t (id INTEGER);'];
        $inTmp($files, function (string $root): void {
            $plugins = new Plugins([new FakePlugin('b', migrations: "$root/m/b"), new FakePlugin('a', migrations: "$root/m/a"),
                new FakePlugin('sin')]);
            $db = Db::memory();
            $migrator = $plugins->migrator($db, "$root/m/app");
            $expected = ['b:001_b.sql', 'a:001_a.sql', '001_app.sql', '2_app.sql', '010_app.sql'];
            T::same($expected, $migrator->pending());
            T::same($expected, $migrator->run());
            T::same([], $plugins->migrator($db, "$root/m/app")->run());
            $rows = $db->raw('SELECT name FROM dot_migrations ORDER BY rowid');
            T::same($expected, array_column($rows, 'name'));
        });
    },

    'modo worker: 100 peticiones sin volver a cargar plugins.php' => function () use ($inTmp, $php): void {
        $files = ['endpoints/x.php' => $php("Endpoint::get('/x', fn () => ['ok' => true])->group('public')"),
            'config/plugins.php' => "<?php\nfile_put_contents(__DIR__ . '/loads', 'x', FILE_APPEND);\n"
                . "return [new Dot\\Tests\\Fixture\\FakePlugin('p', ['clock' => new stdClass()])];\n"];
        $inTmp($files, function (string $root): void {
            $k = Kernel::boot($root, false, ['env' => new Env(), 'db' => Db::memory()], false, false);
            for ($i = 0; $i < 100; $i++) {
                T::same(200, $k->handle(Request::create('GET', '/x'))->status);
            }
            T::same('x', file_get_contents("$root/config/loads"));
        });
    },

    'Plugins::commands: valida el tipo y un nombre repetido nombra los dos orígenes' => function () use ($fails, $inTmp): void {
        $name = fn (HelloCommand $c): string => explode('  ', $c->summary())[0];
        $builtin = ['routes' => new HelloCommand('routes')];
        $all = new Plugins([new FakePlugin('p', commands: [new HelloCommand()])])->commands(HelloCommand::class, $builtin, $name);
        T::same(['routes', 'fake:hello'], array_keys($all));
        $clash = new Plugins([new FakePlugin('p', commands: [new HelloCommand('routes')])]);
        T::same('comando «routes»: núcleo y p', $fails(fn () => $clash->commands(HelloCommand::class, $builtin, $name)));
        $bad = new Plugins([new FakePlugin('p', commands: [new stdClass()])]);
        $m = $fails(fn () => $bad->commands(HelloCommand::class, [], $name));
        T::same('plugin p: commands() devuelve stdClass, que no es ' . HelloCommand::class, $m);
        $inTmp(['plugins.php' => "<?php\nreturn [new Dot\\Tests\\Fixture\\FakePlugin('p', commands: ['x'])];\n"],
            function (string $root) use ($fails, $name): void {
                $m = $fails(fn () => Plugins::load("$root/plugins.php")->commands(HelloCommand::class, [], $name));
                T::same('plugin p: commands() devuelve string, que no es ' . HelloCommand::class, $m);
            });
    },

    'endpoints() o migrations() que no son directorio lanzan con el nombre del plugin' => function () use ($fails): void {
        $p = new Plugins([new FakePlugin('p', endpoints: '/no/existe')]);
        T::same('plugin p: endpoints() devuelve /no/existe, que no es un directorio', $fails(fn () => $p->dirs('/app', 'endpoints')));
        $m = new Plugins([new FakePlugin('q', migrations: __FILE__)]);
        T::true(str_contains($fails(fn () => $m->migrator(Db::memory(), '/app')), 'plugin q: migrations()'));
    },
];
