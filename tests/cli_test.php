<?php

declare(strict_types=1);

use Dot\Auth\Jwt;
use Dot\Cli\Console;
use Dot\Cli\Io;
use Dot\Cli\Project;
use Dot\Cli\Testing\T;

ini_set('error_log', '/dev/null');

/**
 * Ejecuta `dot …` en proceso sobre streams en memoria.
 *
 * @param list<string> $argv
 * @return array{int, string, string} código, stdout y stderr
 */
function dot(string $cwd, array $argv, string $stdin = ''): array
{
    [$out, $err, $in] = [fopen('php://memory', 'w+'), fopen('php://memory', 'w+'), fopen('php://memory', 'w+')];
    if ($out === false || $err === false || $in === false) {
        throw new RuntimeException('php://memory no disponible');
    }
    fwrite($in, $stdin);
    rewind($in);
    $code = Console::default()->run($argv, new Io($out, $err, $in), $cwd);
    rewind($out);
    rewind($err);
    return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
}

/**
 * Crea un proyecto temporal con `dot new --no-install`, ejecuta $test y lo borra.
 *
 * @param array<string, string> $files archivos extra (ruta relativa => contenido)
 */
function withProject(Closure $test, array $files = []): void
{
    $dir = sys_get_temp_dir() . '/dot-cli-' . bin2hex(random_bytes(4));
    try {
        [$code, , $err] = dot(sys_get_temp_dir(), ['new', $dir, '--no-install']);
        T::same(0, $code, $err);
        foreach ($files as $rel => $content) {
            is_dir(dirname("$dir/$rel")) || mkdir(dirname("$dir/$rel"), 0o777, true);
            file_put_contents("$dir/$rel", $content);
        }
        $test($dir);
    } finally {
        exec('rm -rf ' . escapeshellarg($dir));
    }
}

/** $v[$k1][$k2]… o null si falta algún nivel */
function dig(mixed $v, int|string ...$keys): mixed
{
    foreach ($keys as $k) {
        $v = is_array($v) ? ($v[$k] ?? null) : null;
    }
    return $v;
}

/** @return list<string> claves de $v[$k1]… como strings */
function keys(mixed $v, int|string ...$keys): array
{
    return is_array($v = dig($v, ...$keys)) ? array_map(strval(...), array_keys($v)) : [];
}

/** endpoint con la cabecera habitual */
function endpoint(string $code): string
{
    return "<?php\n\ndeclare(strict_types=1);\n\nuse Dot\\Endpoint;\n\nreturn $code;\n";
}

/**
 * Lanza bin/dot como proceso real.
 *
 * @param list<string> $argv
 * @return array{resource, array<int, resource>}
 */
function spawn(string $cwd, array $argv): array
{
    $io = [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']];
    $proc = proc_open([PHP_BINARY, dirname(__DIR__) . '/bin/dot', ...$argv], $io, $pipes, $cwd);
    return $proc === false ? throw new RuntimeException('proc_open falló') : [$proc, $pipes];
}

$autoload = dirname(__DIR__) . '/vendor/autoload.php';
$me = ['endpoints/me.php' => endpoint(
    "Endpoint::get('/me', fn (\$i, \$r) => ['id' => \$r->user()?->id])->group('authenticated')",
)];

return [
    'bin/dot dentro de otro proyecto PHP (vendor ajeno) usa el autoload de Dot' => function (): void {
        $dir = sys_get_temp_dir() . '/dot-foreign-' . bin2hex(random_bytes(4));
        mkdir("$dir/vendor", 0o777, true);
        file_put_contents("$dir/composer.json", '{}');
        file_put_contents("$dir/vendor/autoload.php", "<?php\n");
        try {
            [$proc, $pipes] = spawn($dir, ['--help']);
            fclose($pipes[0]);
            $out = (string) stream_get_contents($pipes[1]);
            $err = (string) stream_get_contents($pipes[2]);
            array_map(fclose(...), [$pipes[1], $pipes[2]]);
            T::same(0, proc_close($proc), $err);
            T::true(str_contains($out, 'routes'), 'la ayuda lista los comandos');
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    },

    'consola: sin argumentos lista los comandos y X --help muestra el uso' => function (): void {
        [$code, $out] = dot('/', []);
        T::same(0, $code);
        T::true(str_contains($out, 'routes') && str_contains($out, 'make:endpoint'), $out);
        [, $out] = dot('/', ['routes', '--help']);
        T::true(str_contains($out, 'Uso: dot routes [--json]') && str_contains($out, '--json'), $out);
    },

    'consola: una errata sugiere el comando y sale con 2' => function (): void {
        [$code, , $err] = dot('/', ['rout']);
        T::same(2, $code);
        T::same("Comando desconocido «rout». ¿Quisiste decir «routes»?\n", $err);
    },

    'consola: una opción desconocida sale con 2' => function (): void {
        [$code, , $err] = dot('/', ['routes', '--jsn']);
        T::same(2, $code);
        T::true(str_contains($err, 'Opción desconocida «--jsn». ¿Quisiste decir «--json»?'), $err);
    },

    'new: copia el esqueleto, composer.json con Dot de GitHub y .env con secretos 0600' => fn () => withProject(
        function (string $dir): void {
            T::true(is_file("$dir/endpoints/health.php") && is_file("$dir/tests/health_test.php"));
            T::true(is_file("$dir/database/migrations/.gitkeep") && is_dir("$dir/var"));
            T::true(!is_file("$dir/config/auth.php") && !is_dir("$dir/app/Auth"), 'sin --auth no copia skeleton-auth');
            $composer = json_decode((string) file_get_contents("$dir/composer.json"), true);
            T::same([['type' => 'vcs', 'url' => 'https://github.com/marioacalderon16-dev/dot']], dig($composer, 'repositories'));
            T::same('dev-main', dig($composer, 'require', 'dot/dot'));
            T::same(['dev', true], [dig($composer, 'minimum-stability'), dig($composer, 'prefer-stable')]);
            $env = (string) file_get_contents("$dir/.env");
            T::same(1, preg_match('~^JWT_SECRET=[\w-]{43}$~m', $env), $env);
            T::same(1, preg_match('~^APP_KEY=[\w-]{43}$~m', $env), $env);
            T::same(1, preg_match('~^APP_NAME=' . preg_quote(basename($dir), '~') . '$~m', $env), 'APP_NAME = carpeta');
            T::same(0o600, fileperms("$dir/.env") & 0o777);
        },
    ),

    'new --auth --local: copia skeleton-auth y enlaza este checkout' => function (): void {
        $dir = sys_get_temp_dir() . '/dot-cli-' . bin2hex(random_bytes(4));
        try {
            [$code, , $err] = dot(sys_get_temp_dir(), ['new', $dir, '--auth', '--local', '--no-install']);
            T::same(0, $code, $err);
            foreach (['config/auth.php', 'app/Auth/Users.php', 'bin/admin.php', 'endpoints/health.php'] as $f) {
                T::true(is_file("$dir/$f"), "falta $f");
            }
            T::same(file_get_contents(dirname(__DIR__) . '/skeleton-auth/config/groups.php'),
                file_get_contents("$dir/config/groups.php"));
            $env = (string) file_get_contents("$dir/.env");
            T::true(str_contains($env, 'TRUST_PROXY_HOPS=0') && str_contains($env, 'APP_DEBUG=0'), $env);
            T::same(1, preg_match('~^JWT_SECRET=[\w-]{43}$~m', $env), $env);
            $composer = json_decode((string) file_get_contents("$dir/composer.json"), true);
            T::same(['php' => '^8.5', 'dot/dot' => '*'], dig($composer, 'require'), 'el correo viene en dot/dot');
            T::same([['type' => 'path', 'url' => dirname(__DIR__)]], dig($composer, 'repositories'));
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    },

    'new: se niega si el destino no está vacío' => fn () => withProject(function (string $dir): void {
        [$code, , $err] = dot('/', ['new', $dir, '--no-install']);
        T::same(1, $code);
        T::true(str_contains($err, 'no está vacío'), $err);
    }),

    'routes: tabla con método, ruta, grupo, roles y archivo' => fn () => withProject(function (string $dir): void {
        [$code, $out] = dot($dir, ['routes']);
        T::same(0, $code);
        T::true(str_contains($out, 'Método') && str_contains($out, 'MCP'), $out);
        T::same(1, preg_match('~GET\s+/health\s+public\s+público\s+health\.php~', $out), $out);
        [, $json] = dot($dir, ['routes', '--json']);
        T::true(str_contains($json, '"group": "public"'), $json);
        T::true(!file_exists("$dir/var/cache/routes.php"), 'routes no debe persistir la caché');
    }),

    'routes --mcp: solo las herramientas, con sus roles' => fn () => withProject(function (string $dir): void {
        [$code, $out] = dot($dir, ['routes', '--mcp']);
        T::same(0, $code);
        T::same(1, preg_match('~GET\s+/users\s+admin\s+admin\s+users\.php\s+list_users~', $out), $out);
        T::true(!str_contains($out, '/health'), $out);
    }, ['endpoints/users.php' => endpoint(
        "Endpoint::get('/users', fn () => [])->group('admin')->mcp('Lista', name: 'list_users')",
    )]),

    'call: 200 con el JSON en stdout y el estado en stderr' => fn () => withProject(function (string $dir): void {
        [$code, $out, $err] = dot($dir, ['call', 'GET', '/health']);
        T::same([0, "{\"ok\":true}\n", "HTTP 200\n"], [$code, $out, $err]);
    }),

    'call: 401 sin token sale con 1; --token avisa' => fn () => withProject(function (string $dir): void {
        [$code, , $err] = dot($dir, ['call', 'GET', '/me']);
        T::same([1, "HTTP 401\n"], [$code, $err]);
        [, , $err] = dot($dir, ['call', 'GET', '/me', '--token=x', '--roles=admin']);
        T::true(str_contains($err, 'visible en ps') && str_contains($err, 'HTTP 401'), $err);
        T::true(str_contains($err, '--roles no tiene efecto sin --as'), $err);
    }, $me),

    'call: sin método ni ruta es un error de uso (2); --json da {status, body}' => fn () => withProject(
        function (string $dir): void {
            T::same(2, dot($dir, ['call'])[0]);
            T::same(2, dot($dir, ['call', 'GET', 'health'])[0]);
            [$code, $out] = dot($dir, ['call', 'GET', '/health', '--json']);
            T::same([0, ['status' => 200, 'body' => ['ok' => true]]], [$code, json_decode($out, true)]);
            [$code, $out] = dot($dir, ['call', 'GET', '/nada', '--json']);
            T::same([1, 404], [$code, dig(json_decode($out, true), 'status')]);
        },
    ),

    'fuera de un proyecto, los comandos con Kernel lo dicen' => function (): void {
        $dir = sys_get_temp_dir() . '/dot-vacio-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            [$code, , $err] = dot($dir, ['routes']);
            T::same(1, $code);
            T::true(str_contains($err, 'No es un proyecto Dot (falta composer.json + endpoints/); usa dot new'), $err);
        } finally {
            rmdir($dir);
        }
    },

    'call: el token de DOT_TOKEN autentica y nunca se imprime' => fn () => withProject(function (string $dir): void {
        $token = Jwt::fromEnv(new Project($dir)->env())->issue(42);
        putenv("DOT_TOKEN=$token");
        try {
            [$code, $out, $err] = dot($dir, ['call', 'GET', '/me']);
            [$both, $out2, $err2] = dot($dir, ['call', 'GET', '/me', '--token=otro']);
        } finally {
            putenv('DOT_TOKEN');
        }
        T::same([0, "{\"id\":\"42\"}\n"], [$code, $out], $err);
        T::true(!str_contains($out . $err, $token));
        T::same([0, $out], [$both, $out2]);
        T::true(str_contains($err2, 'DOT_TOKEN y --token a la vez; se usa DOT_TOKEN'), $err2);
    }, $me),

    'call: - lee el cuerpo de stdin' => fn () => withProject(function (string $dir): void {
        [$code, $out] = dot($dir, ['call', 'POST', '/echo', '-'], '{"a":1}');
        T::same([0, "{\"a\":1}\n"], [$code, $out]);
        [$code, , $err] = dot($dir, ['call', 'POST', '/echo', '{mal']);
        T::same(2, $code, $err);
    }, ['endpoints/echo.php' => endpoint("Endpoint::post('/echo', fn (\$i, \$r) => \$r->json())->group('public')")]),

    'call: --as firma un JWT local solo con APP_DEBUG=1' => fn () => withProject(function (string $dir): void {
        [$code, $out, $err] = dot($dir, ['call', 'GET', '/me', '--as=7']);
        T::same([1, ''], [$code, $out]);
        T::true(str_contains($err, 'APP_DEBUG=1'), $err);
        $env = str_replace('APP_DEBUG=0', 'APP_DEBUG=1', (string) file_get_contents("$dir/.env"));
        file_put_contents("$dir/.env", $env);
        [$code, $out] = dot($dir, ['call', 'GET', '/me', '--as=7', '--roles=admin']);
        T::same([0, "{\"id\":\"7\"}\n"], [$code, $out]);
    }, $me),

    'make:endpoint: crea con grupo y mcp, y no sobrescribe' => fn () => withProject(function (string $dir): void {
        $argv = ['make:endpoint', 'posts/list', '--method=get', '--path=/posts', '--group=public', '--mcp=Lista posts'];
        T::same(0, dot($dir, $argv)[0]);
        $code = (string) file_get_contents("$dir/endpoints/posts/list.php");
        T::true(str_contains($code, '/** @var \Dot\Db\Db $db */') && str_contains($code, "->group('public')"), $code);
        T::true(str_contains($code, "->mcp('Lista posts')"), $code);
        [$status, $out] = dot($dir, ['call', 'GET', '/posts']);
        T::same([0, "{\"ok\":true}\n"], [$status, $out]);
        [$status, , $err] = dot($dir, $argv);
        T::same(1, $status);
        T::true(str_contains($err, 'ya existe'), $err);
    }),

    'make:endpoint: rechaza nombres, método, path y grupo malos' => fn () => withProject(function (string $dir): void {
        $ok = ['--method=GET', '--path=/x', '--group=public'];
        foreach (['../x', 'A b', 'x/../../y', ''] as $name) {
            [$code, , $err] = dot($dir, ['make:endpoint', $name, ...$ok]);
            T::true($code === 2 && str_contains($err, 'no válido'), "$name: $err");
        }
        T::same(2, dot($dir, ['make:endpoint', 'x', '--method=TRACE', '--path=/x', '--group=public'])[0]);
        T::same(2, dot($dir, ['make:endpoint', 'x', '--method=GET', '--path=x', '--group=public'])[0]);
        [$code, , $err] = dot($dir, ['make:endpoint', 'x', '--method=GET', '--path=/x', '--group=publik']);
        T::true($code === 2 && str_contains($err, "¿quisiste decir 'public'?"), $err);
        T::same(2, dot($dir, ['make:endpoint', 'x', '--method=GET', '--path=/x'])[0]);
        T::same(['health.php'], array_values(array_diff(scandir("$dir/endpoints") ?: [], ['.', '..'])));
        T::true(!file_exists(dirname($dir) . '/x.php'));
    }),

    'make:endpoint --action: crea la acción si no existe y no la sobrescribe' => fn () => withProject(
        function (string $dir): void {
            $argv = fn (string $name, string $action) => ['make:endpoint', $name, '--method=POST', "--path=/$name",
                '--group=public', "--action=$action"];
            T::same(0, dot($dir, $argv('posts', 'CreatePost'))[0]);
            $endpoint = (string) file_get_contents("$dir/endpoints/posts.php");
            T::true(str_contains($endpoint, '\App\Actions\CreatePost::class'), $endpoint);
            $code = (string) file_get_contents("$dir/app/Actions/CreatePost.php");
            T::true(str_contains($code, 'final class CreatePost'), $code);
            T::true(str_contains($code, 'public static function rules(): array'), $code);
            T::true(str_contains($code, 'public function __invoke(array $data, ?User $user): mixed'), $code);
            exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg("$dir/app/Actions/CreatePost.php"), $o, $lint);
            T::same(0, $lint);
            file_put_contents("$dir/app/Actions/CreatePost.php", '<?php // mía');
            [$status, $out] = dot($dir, $argv('posts2', 'CreatePost'));
            T::same([0, "Creado endpoints/posts2.php\n"], [$status, $out]);
            T::same('<?php // mía', file_get_contents("$dir/app/Actions/CreatePost.php"));
            T::same(2, dot($dir, $argv('a', 'create-post'))[0]);
            foreach (['List', 'Print', 'Static', 'Default'] as $reserved) {
                [$status, , $err] = dot($dir, $argv('b', $reserved));
                T::true($status === 2 && str_contains($err, 'palabra reservada de PHP'), "$reserved: $err");
            }
            T::true(!is_file("$dir/endpoints/a.php") && !is_file("$dir/endpoints/b.php"));
        },
    ),

    'key:generate: no imprime el secreto, 0600 y se niega sin --force' => fn () => withProject(
        function (string $dir): void {
            [$code, , $err] = dot($dir, ['key:generate']);
            T::true($code === 1 && str_contains($err, '--force'), $err);
            $before = (string) file_get_contents("$dir/.env");
            [$code, $out] = dot($dir, ['key:generate', '--key=APP_KEY', '--force']);
            T::same([0, "APP_KEY escrito en .env\n"], [$code, $out]);
            $env = (string) file_get_contents("$dir/.env");
            preg_match('~^APP_KEY=(.+)$~m', $env, $m);
            T::true(isset($m[1]) && !str_contains($before, $m[1]) && !str_contains($out, $m[1]));
            T::same(1, substr_count($env, 'APP_KEY='));
            T::same(0o600, fileperms("$dir/.env") & 0o777);
            T::same(2, dot($dir, ['key:generate', '--key=OTRA'])[0]);
        },
    ),

    'key:generate: CRLF vacío cuenta como vacío y export no duplica la línea' => fn () => withProject(
        function (string $dir): void {
            file_put_contents("$dir/.env", "APP_NAME=x\r\nexport JWT_SECRET=\r\nAPP_KEY=\r\n");
            T::same(0, dot($dir, ['key:generate'])[0]);
            $env = (string) file_get_contents("$dir/.env");
            T::same(1, preg_match('~^APP_NAME=x\r\nexport JWT_SECRET=[\w-]{43}\r\nAPP_KEY=\r\n$~', $env), $env);
            T::same(1, dot($dir, ['key:generate'])[0]);
            T::same(0o600, fileperms("$dir/.env") & 0o777);
            T::same([], array_values(preg_grep('~\.tmp$~', scandir($dir) ?: []) ?: []));
        },
    ),

    'Project::write: 0600 aunque el umask sea 0, y chmod antes de escribir el contenido' => function (): void {
        $dir = sys_get_temp_dir() . '/dot-write-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $old = umask(0);
        try {
            new Project($dir)->write('secreto', 's3cr3t', 0o600);
            T::same([0o600, 's3cr3t'], [fileperms("$dir/secreto") & 0o777, file_get_contents("$dir/secreto")]);
            T::same(['secreto'], array_values(array_diff(scandir($dir) ?: [], ['.', '..'])));
        } finally {
            umask($old);
            exec('rm -rf ' . escapeshellarg($dir));
        }
        $source = (string) file_get_contents(dirname(__DIR__) . '/cli/Project.php');
        $body = (string) strstr((string) strstr($source, 'public function write('), 'private function inside(', true);
        $open = strpos($body, "fopen(\$tmp, 'x')");
        [$chmod, $fwrite] = [strpos($body, 'chmod($tmp'), strpos($body, 'fwrite(')];
        T::true($open !== false && $chmod !== false && $fwrite !== false && $open < $chmod && $chmod < $fwrite, $body);
    },

    'migrate: la segunda vez no aplica nada; --status marca ✓ y · (y --json)' => fn () => withProject(
        function (string $dir): void {
            [$code, $out] = dot($dir, ['migrate']);
            T::same([0, "✓ 001_posts.sql\n1 migraciones aplicadas\n"], [$code, $out]);
            T::same([0, "Nada que migrar\n"], array_slice(dot($dir, ['migrate']), 0, 2));
            file_put_contents("$dir/database/migrations/002_tags.sql", 'CREATE TABLE tags (id INTEGER PRIMARY KEY);');
            T::same("✓ 001_posts.sql\n· 002_tags.sql\n", dot($dir, ['migrate', '--status'])[1]);
            $json = json_decode(dot($dir, ['migrate', '--status', '--json'])[1], true);
            $expected = [['name' => '001_posts.sql', 'applied' => true],
                ['name' => '002_tags.sql', 'applied' => false]];
            T::same($expected, $json);
            T::same(['ran' => ['002_tags.sql']], json_decode(dot($dir, ['migrate', '--json'])[1], true));
        },
        ['database/migrations/001_posts.sql' => 'CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT);'],
    ),

    'openapi: parámetros de ruta, query en GET, cuerpo en POST y security' => fn () => withProject(
        function (string $dir): void {
            [$code, $out] = dot($dir, ['openapi', '--out=public/openapi.json']);
            T::same([0, "OpenAPI escrito en public/openapi.json\n"], [$code, $out]);
            $doc = json_decode((string) file_get_contents("$dir/public/openapi.json"), true);
            T::same('3.1.0', dig($doc, 'openapi'));
            $bearer = ['type' => 'http', 'scheme' => 'bearer', 'bearerFormat' => 'JWT'];
            T::same($bearer, dig($doc, 'components', 'securitySchemes', 'bearer'));
            $get = dig($doc, 'paths', '/posts/{id}', 'get');
            $id = ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']];
            T::same($id, dig($get, 'parameters', 0));
            $q = ['name' => 'q', 'in' => 'query', 'required' => false,
                'schema' => ['type' => 'string', 'maxLength' => 10]];
            T::same($q, dig($get, 'parameters', 1));
            T::same([[['bearer' => []]], ['admin']], [dig($get, 'security'), dig($get, 'x-roles')]);
            T::same(['200', '401', '403', '422'], keys($get, 'responses'));
            $health = dig($doc, 'paths', '/health', 'get');
            T::same([[], ['200']], [dig($health, 'security'), keys($health, 'responses')]);
            T::same(['get_health', ['public']], [dig($health, 'operationId'), dig($health, 'tags')]);
            $post = dig($doc, 'paths', '/posts', 'post');
            T::same(['title'], dig($post, 'requestBody', 'content', 'application/json', 'schema', 'required'));
            T::same(null, dig($post, 'parameters'));
        },
        [
            'endpoints/show.php' => endpoint("Endpoint::get('/posts/{id}', fn (\$i) => \$i)"
                . "->expects(['q' => 'string|max:10'])->group('admin')"),
            'endpoints/store.php' => endpoint("Endpoint::post('/posts', fn (\$i) => \$i)"
                . "->expects(['title' => 'required|string'])->group('public')"),
        ],
    ),

    'caché: cache la reconstruye y cache --clear la borra' => fn () => withProject(function (string $dir): void {
        $cache = "$dir/var/cache/routes.php";
        [$code, $out] = dot($dir, ['cache']);
        T::same([0, "Caché de rutas escrita en var/cache/routes.php (1 rutas)\n"], [$code, $out]);
        file_put_contents("$dir/endpoints/ping.php", endpoint("Endpoint::get('/ping', fn () => [])->group('public')"));
        T::true(!str_contains((string) file_get_contents($cache), '/ping'));
        dot($dir, ['cache']);
        T::true(str_contains((string) file_get_contents($cache), '/ping'));
        T::same([0, "Caché de rutas borrada\n"], array_slice(dot($dir, ['cache', '--clear']), 0, 2));
        T::true(!is_file($cache) && is_dir("$dir/var/cache"));
        T::same("No había caché de rutas\n", dot($dir, ['cache', '--clear'])[1]);
        file_put_contents("$dir/.env", "JWT_SECRET=corto\n");
        T::same(1, dot($dir, ['cache'])[0]);
    }),

    'cache: falla con 1 si una ruta con roles no tiene secreto' => fn () => withProject(function (string $dir): void {
        file_put_contents("$dir/.env", "APP_DEBUG=0\nJWT_SECRET=\n");
        [$code, , $err] = dot($dir, ['cache']);
        T::same(1, $code);
        T::true(str_contains($err, 'GET /me requiere JWT_SECRET'), $err);
        T::true(!file_exists("$dir/var/cache/routes.php"), 'no debe quedar una caché inválida');
    }, $me),

    'test --smoke: un GET público que lanza hace fallar' => fn () => withProject(function (string $dir): void {
        [$code, $out] = dot($dir, ['test', '--smoke']);
        T::same([1, "✗ GET /boom → 500 (boom.php)\n✗ smoke: 1 rutas con 5xx\n"], [$code, $out]);
        unlink("$dir/endpoints/boom.php");
        T::same([0, "✓ smoke sin errores 5xx\n"], array_slice(dot($dir, ['test', '--smoke']), 0, 2));
    }, [
        'endpoints/boom.php' => endpoint("Endpoint::get('/boom', fn () => throw new RuntimeException('x'))"
            . "->group('public')"),
        'endpoints/count.php' => endpoint("Endpoint::get('/count', fn () => \$db->raw('SELECT COUNT(*) n FROM posts'))"
            . "->group('public')"),
        'database/migrations/001_posts.sql' => 'CREATE TABLE posts (id INTEGER PRIMARY KEY);',
    ]),

    'test: ejecuta los tests del proyecto' => fn () => withProject(function (string $dir): void {
        [$code, $out] = dot($dir, ['test']);
        T::same(0, $code, $out);
        T::same(1, preg_match('~^✓ 1 ok, 0 fallos~', $out), $out);
        T::same([0, '✓ 0 ok'], [dot($dir, ['test', 'nada'])[0], substr(dot($dir, ['test', 'nada'])[1], 0, 8)]);
    }),

    'mcp stdio: una línea por respuesta, nada para notificaciones, -32700 y stdout limpio' => fn () => withProject(
        function (string $dir): void {
            [$proc, $pipes] = spawn($dir, ['mcp']);
            fwrite($pipes[0], implode("\n", [
                '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18"}}',
                '{"jsonrpc":"2.0","method":"notifications/initialized"}',
                'basura',
                '{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"ruidosa","arguments":{}}}',
                '{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"eco","arguments":{}}}',
            ]) . "\n");
            fclose($pipes[0]);
            [$out, $err] = [(string) stream_get_contents($pipes[1]), (string) stream_get_contents($pipes[2])];
            proc_close($proc);
            $lines = explode("\n", rtrim($out, "\n"));
            T::same(4, count($lines), $out . $err);
            $msgs = array_map(fn (string $l) => json_decode($l, true, flags: JSON_THROW_ON_ERROR), $lines);
            T::same([1, '2025-06-18'], [dig($msgs, 0, 'id'), dig($msgs, 0, 'result', 'protocolVersion')]);
            T::same('{"jsonrpc":"2.0","id":null,"error":{"code":-32700,"message":"Parse error"}}', $lines[1]);
            T::same([2, null], [dig($msgs, 2, 'id'), dig($msgs, 2, 'error')], $lines[2]);
            T::same([3, null], [dig($msgs, 3, 'id'), dig($msgs, 3, 'error')], $lines[3]);
            T::true(str_contains($err, 'aviso ruidoso') && str_contains($err, 'texto suelto'), $err);
        },
        [
            'endpoints/noisy.php' => endpoint(
                "Endpoint::get('/noisy', fn () => [trigger_error('aviso ruidoso', E_USER_WARNING)])->group('public')"
                . "->mcp('Hace ruido', name: 'ruidosa')",
            ),
            'endpoints/echo.php' => endpoint(
                "Endpoint::get('/echo', function () { echo 'texto suelto'; return []; })->group('public')"
                . "->mcp('Hace echo', name: 'eco')",
            ),
        ],
    ),

    'mcp stdio: DOT_TOKEN de .env da acceso a las herramientas protegidas' => fn () => withProject(
        function (string $dir): void {
            $secret = (string) (Dot\Env::read("$dir/.env")['JWT_SECRET'] ?? '');
            $token = new Dot\Auth\Jwt($secret)->issue('u1');
            file_put_contents("$dir/.env", "DOT_TOKEN=$token\n", FILE_APPEND);
            [$proc, $pipes] = spawn($dir, ['mcp']);
            fwrite($pipes[0], '{"jsonrpc":"2.0","id":1,"method":"tools/list"}' . "\n");
            fclose($pipes[0]);
            [$out, $err] = [(string) stream_get_contents($pipes[1]), (string) stream_get_contents($pipes[2])];
            proc_close($proc);
            $msg = json_decode(rtrim($out, "\n"), true, flags: JSON_THROW_ON_ERROR);
            T::same('privada', dig($msg, 'result', 'tools', 0, 'name'), $out . $err);
        },
        ['endpoints/private.php' => endpoint(
            "Endpoint::get('/private', fn () => ['ok' => true])->group('authenticated')->mcp('Privada', name: 'privada')",
        )],
    ),

    'serve: GET /health responde 200 en un puerto libre' => fn () => withProject(function (string $dir): void {
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $name = $sock === false ? '' : (string) stream_socket_get_name($sock, false);
        $port = (int) substr((string) strrchr($name, ':'), 1);
        $sock === false || fclose($sock);
        [$proc, $pipes] = spawn($dir, ['serve', "--port=$port"]);
        try {
            $body = false;
            for ($i = 0; $i < 50 && $body === false; $i++) {
                usleep(100_000);
                $body = @file_get_contents("http://127.0.0.1:$port/health");
            }
            T::same('{"ok":true}', $body);
            T::true(str_contains(implode("\n", http_get_last_response_headers() ?? []), ' 200 '));
        } finally {
            proc_terminate($proc);
            array_map(fclose(...), $pipes);
            proc_close($proc);
        }
    }, ['vendor/autoload.php' => "<?php return require " . var_export($autoload, true) . ";\n"]),

    'plugins: sus comandos salen en la ayuda y se ejecutan; un choque falla con los dos orígenes' => fn () => withProject(
        function (string $dir): void {
            [$code, $out] = dot($dir, ['--help']);
            T::true($code === 0 && str_contains($out, 'fake:hello') && str_contains($out, 'Saluda desde un plugin'), $out);
            T::same([0, "hola desde el plugin\n"], array_slice(dot($dir, ['fake:hello']), 0, 2));
            [, $out] = dot(sys_get_temp_dir(), ['--help']);
            T::true(!str_contains($out, 'fake:hello'), 'fuera del proyecto no hay plugins');
            $plugins = "<?php\nreturn [new Dot\\Tests\\Fixture\\FakePlugin('p', commands: "
                . "[new Dot\\Tests\\Fixture\\HelloCommand('routes')])];\n";
            file_put_contents("$dir/config/plugins.php", $plugins);
            [$code, $out, $err] = dot($dir, ['--help']);
            T::same([1, "Error en los plugins: comando «routes»: núcleo y p\n"], [$code, $err]);
            T::true(str_contains($out, 'routes'), 'lista los integrados');
            T::same([1, '', "Error: comando «routes»: núcleo y p\n"], dot($dir, ['routes']));
        },
        ['config/plugins.php' => "<?php\nreturn [new Dot\\Tests\\Fixture\\FakePlugin('p', commands: "
            . "[new Dot\\Tests\\Fixture\\HelloCommand()])];\n"],
    ),

    'plugins: migrate aplica las del plugin con prefijo' => fn () => withProject(
        function (string $dir): void {
            [$code, $out, $err] = dot($dir, ['migrate']);
            T::same(0, $code, $err);
            T::true(str_contains($out, 'p:001_p.sql'), $out);
        },
        ['config/plugins.php' => "<?php\nreturn [new Dot\\Tests\\Fixture\\FakePlugin('p', migrations: __DIR__ . '/../pm')];\n",
            'pm/001_p.sql' => 'CREATE TABLE p_t (id INTEGER);'],
    ),

    'plugins: con plugins.php roto, --help lista los integrados y muestra el error; el resto falla' => fn () => withProject(
        function (string $dir): void {
            [$code, $out, $err] = dot($dir, ['--help']);
            T::true($code === 1 && str_contains($out, 'routes') && str_contains($out, 'migrate'), $out);
            T::true(str_starts_with($err, 'Error en los plugins: ') && str_contains($err, 'lista de plugins'), $err);
            [$code, , $err] = dot($dir, ['routes']);
            T::true($code === 1 && str_starts_with($err, 'Error: ') && str_contains($err, 'lista de plugins'), $err);
        },
        ['config/plugins.php' => "<?php\nreturn 'nada';\n"],
    ),

    'plugins: config/plugins.php se carga una vez por proceso de CLI' => fn () => withProject(
        function (string $dir): void {
            T::same(0, dot($dir, ['routes'])[0]);
            T::same('x', file_get_contents("$dir/config/loads"));
        },
        ['config/plugins.php' => "<?php\nfile_put_contents(__DIR__ . '/loads', 'x', FILE_APPEND);\nreturn [];\n"],
    ),
];
