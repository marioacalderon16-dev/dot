<?php

declare(strict_types=1);

use Dot\Db\Db;
use Dot\Db\DbRules;
use Dot\Db\Migrator;
use Dot\Endpoint;
use Dot\Fail;
use Dot\Http\Request;
use Dot\Kernel;
use Dot\Cli\Testing\Failure;
use Dot\Tests\Fixture\FlakyPdo;
use Dot\Cli\Testing\T;
use Dot\Validation\Validator;

ini_set('error_log', '/dev/null');
$fixtures = __DIR__ . '/fixtures';
$migrated = function () use ($fixtures): Db {
    $db = Db::memory();
    new Migrator($db, "$fixtures/migrations/ok")->run();
    return $db;
};
$seeded = function () use ($migrated): Db {
    $db = $migrated();
    foreach (['ana', 'bea', 'carla'] as $i => $name) {
        $db->table('users')->insert(['email' => "$name@x.co", 'name' => $i === 2 ? null : $name]);
    }
    return $db;
};
/** Kernel sobre un directorio temporal (la caché de rutas no ensucia el repo); en debug carga todo y se borra. */
$boot = function (string $fixture, ?Db $db = null, bool $debug = true) use ($fixtures): Kernel {
    $root = sys_get_temp_dir() . '/dot-db-' . bin2hex(random_bytes(4));
    mkdir($root);
    symlink("$fixtures/$fixture/endpoints", "$root/endpoints");
    try {
        return Kernel::boot($root, $debug, $db === null ? [] : ['db' => $db]);
    } finally {
        exec('rm -rf ' . escapeshellarg($root));
    }
};
$fail = function (callable $fn): Fail {
    $e = T::throws(Fail::class, $fn);
    return $e instanceof Fail ? $e : throw new Failure('se esperaba Fail');
};
$prop = fn (Db $db, string $name): mixed => new ReflectionProperty(Db::class, $name)->getValue($db);
$code = fn (mixed $data): mixed => is_array($data) && is_array($data['error'] ?? null) ? $data['error']['code'] ?? null : null;

$tests = [
    'construir no conecta; un DSN inválido da 503 al consultar' => function () use ($fail, $prop): void {
        $db = new Db('sqlite:/no/existe/dot.db');
        T::same(null, $prop($db, 'pdo'));
        $e = $fail(fn () => $db->raw('SELECT 1'));
        T::same([503, 'database_unavailable', 'Database unavailable'], [$e->status, $e->error, $e->getMessage()]);
        T::same(503, $fail(fn () => Db::fromUrl(null)->table('users')->count())->status);
    },
    'parseo de URLs' => function () use ($prop, $fail): void {
        $pg = Db::fromUrl('postgres://us%40r:p%3Ass@db.local:6543/app?sslmode=require');
        T::same(['pgsql:host=db.local;port=6543;dbname=app;sslmode=require', 'us@r', 'p:ss'],
            [$prop($pg, 'dsn'), $prop($pg, 'user'), $prop($pg, 'pass')]);
        T::same('pgsql:host=h;port=5432;dbname=d', $prop(Db::fromUrl('postgresql://h/d'), 'dsn'));
        T::same(['sqlite:/r/var/app.db', 'sqlite::memory:', 'sqlite:/abs.db'], [
            $prop(Db::fromUrl('sqlite:var/app.db', '/r'), 'dsn'),
            $prop(Db::fromUrl('sqlite::memory:', '/r'), 'dsn'),
            $prop(Db::fromUrl('sqlite:/abs.db', '/r'), 'dsn'),
        ]);
        T::same(['pgsql', 'sqlite'], [Db::fromUrl('postgres://h/d')->driver(), Db::memory()->driver()]);
        $cause = fn (string $url): ?string => $fail(fn () => Db::fromUrl($url)->raw('SELECT 1'))->getPrevious()?->getMessage();
        T::same('DATABASE_URL con esquema no soportado «mysql»: usa postgres:// o sqlite:', $cause('mysql://u:p@h/d'));
        T::same('falta host en DATABASE_URL', $cause('postgres:///db'));
        T::same(['driver' => 'pgsql', 'host' => 'db.local'], $pg->__debugInfo());
        T::true(!str_contains(print_r($pg, true), 'p:ss'));
    },
    'el 503 no contiene la contraseña' => function () use ($fail): void {
        $log = tempnam(sys_get_temp_dir(), 'dot');
        ini_set('error_log', (string) $log);
        $e = $fail(fn () => Db::fromUrl('postgres://u:s3cr3t@127.0.0.1:1/db?connect_timeout=1')->raw('SELECT 1'));
        ini_set('error_log', '/dev/null');
        $logged = (string) file_get_contents((string) $log);
        unlink((string) $log);
        T::true(str_contains($logged, 'host 127.0.0.1') && !str_contains($logged, 's3cr3t'), $logged);
        T::true(!str_contains($e->toResponse()->body . $e->getMessage(), 's3cr3t'));
    },
    'reconexión: un reintento fuera de transacción' => function (): void {
        $db = Db::memory();
        $flaky = new FlakyPdo();
        new ReflectionProperty(Db::class, 'pdo')->setValue($db, $flaky);
        T::same([['x' => 1]], $db->raw('SELECT 1 AS x'));
        T::same(1, $flaky->calls);
        $dead = new Db('sqlite:/no/existe/dot.db');
        new ReflectionProperty(Db::class, 'pdo')->setValue($dead, new FlakyPdo());
        T::same(503, T::throws(Fail::class, fn () => $dead->raw('SELECT 1'))->getCode());
    },
    'reconexión: 503 sin reintento dentro de una transacción' => function (): void {
        $db = Db::memory();
        $flaky = new FlakyPdo();
        $e = T::throws(Fail::class, fn () => $db->transaction(function (Db $db) use ($flaky): void {
            new ReflectionProperty(Db::class, 'pdo')->setValue($db, $flaky);
            $db->raw('SELECT 1');
        }));
        T::same([503, 1, 0], [$e->getCode(), $flaky->calls, new ReflectionProperty(Db::class, 'depth')->getValue($db)]);
    },
    'migraciones: orden, idempotencia y archivo roto' => function () use ($fixtures): void {
        $db = Db::memory();
        $m = new Migrator($db, "$fixtures/migrations/ok");
        T::same(['001_users.sql', '002_posts.sql', '010_tags.sql'], $m->pending());
        T::same(['001_users.sql', '002_posts.sql', '010_tags.sql'], $m->run());
        T::same([[], []], [$m->run(), $m->pending()]);
        T::same(3, $db->table('dot_migrations')->count());
        $broken = new Migrator($db, "$fixtures/migrations/broken");
        $e = T::throws(RuntimeException::class, fn () => $broken->run());
        T::true(str_starts_with($e->getMessage(), '002_b.sql: ') && $e->getPrevious() instanceof PDOException, $e->getMessage());
        $m = T::throws(LogicException::class, fn () => new Migrator($db, "$fixtures/migrations/badname")->pending())->getMessage();
        T::true(str_contains($m, '1-x.sql'), $m);
        T::same(['002_b.sql'], $broken->pending());
        T::same(null, $db->rawFirst("SELECT name FROM sqlite_master WHERE name = 'b'"));
        T::same(['x' => 0], $db->rawFirst('SELECT COUNT(*) AS x FROM a'));
    },
    'where, null y whereIn vacío' => function () use ($seeded): void {
        $users = $seeded()->table('users');
        T::same(['ana', 'bea'], array_column($users->where('name', '!=', null)->orderBy('name')->get('name'), 'name'));
        T::same('carla@x.co', $users->where('name', null)->value('email'));
        T::same(['bea@x.co'], array_column($users->where(['name' => 'bea', 'id' => 2])->get('email'), 'email'));
        T::same(['bea', 'ana'], array_column($users->where('name', 'like', '%a')->orderBy('id', 'desc')->get(), 'name'));
        T::same(['bea', 'ana'], array_column($users->where('name', 'like', '%a')->orderBy('id', 'DESC')->get(), 'name'));
        T::same([1, 2], array_column($users->orderBy('id', 'Asc')->limit(2)->offset(0)->get('id'), 'id'));
        T::same(0, $users->whereIn('id', [])->count());
        T::same([1, 3], array_column($users->whereIn('users.id', [1, 3])->get('id'), 'id'));
        T::same(1, $users->whereNull('name')->count());
        T::same(2, $users->whereNull('name', not: true)->where('id', '>=', 1)->count());
        T::same([2], array_column($users->orderBy('id')->offset(1)->limit(1)->get('id'), 'id'));
        T::same([2, 3], array_column($users->orderBy('id')->offset(1)->get('id'), 'id'));
    },
    'identificadores maliciosos y operadores fuera de la lista lanzan' => function (): void {
        $db = Db::memory();
        foreach (['users; drop', 'a"b', '', '1a', 'a.b.c'] as $bad) {
            T::throws(LogicException::class, fn () => $db->table($bad));
            T::throws(LogicException::class, fn () => $db->table('t')->where($bad, 1));
            T::same(400, T::throws(Fail::class, fn () => $db->table('t')->insert([$bad => 1]))->getCode());
            T::same(400, T::throws(Fail::class, fn () => $db->table('t')->where('id', 1)->update([$bad => 1]))->getCode());
        }
        $m = T::throws(LogicException::class, fn () => $db->table('t')->where('a b', 1))->getMessage();
        T::same('t->where(): identificador inválido «a b»; usa col o tabla.col; para expresiones usa $db->raw()', $m);
        $m = T::throws(LogicException::class, fn () => $db->table('t')->where('id', '==', 1))->getMessage();
        T::true(str_contains($m, 'usa uno de: =, !=, <>, <, <=, >, >=, like, not like') && !str_contains($m, 'ilike'), $m);
        $m = T::throws(LogicException::class, fn () => $db->raw('SELECT ?', [[1]]))->getMessage();
        T::true(str_contains($m, 'usa json_encode()'), $m);
        T::throws(LogicException::class, fn () => $db->table('t')->get('id, a"b'));
        T::throws(LogicException::class, fn () => $db->table('t')->orderBy('id; drop'));
        $m = T::throws(LogicException::class, fn () => $db->table('t')->orderBy('id', 'sideways'))->getMessage();
        T::same('t->orderBy(id): dirección «sideways», usa asc o desc', $m);
        T::throws(LogicException::class, fn () => $db->table('t')->limit(-1));
        T::throws(LogicException::class, fn () => $db->table('t')->offset(-1));
        foreach (['==', 'or 1=1 --', 'ilike'] as $op) {
            T::throws(LogicException::class, fn () => $db->table('t')->where('id', $op, 1));
        }
    },
    'SQLite bloqueado por otra escritura: 409 reintentable, no 500' => function (): void {
        $file = sys_get_temp_dir() . '/dot-busy-' . bin2hex(random_bytes(4)) . '.sqlite';
        try {
            [$a, $b] = [Db::fromUrl("sqlite:$file"), Db::fromUrl("sqlite:$file")];
            $a->exec('CREATE TABLE t (n INTEGER)');
            $b->exec('PRAGMA busy_timeout = 0');
            $a->exec('BEGIN EXCLUSIVE');
            $e = T::throws(Fail::class, fn () => $b->table('t')->insert(['n' => 1]));
            T::same([409, '1'], [$e instanceof Fail ? $e->status : 0, $e instanceof Fail ? $e->headers['retry-after'] ?? null : null]);
            $a->exec('ROLLBACK');
        } finally {
            is_file($file) && unlink($file);
        }
    },
    'CRUD completo con find, value, count, exists y paginate' => function () use ($migrated): void {
        $users = $migrated()->table('users');
        T::same(['id' => 1, 'name' => 'Ana'], $users->insertReturning(['email' => 'a@x.co', 'name' => 'Ana'], 'id, name'));
        for ($i = 2; $i <= 25; $i++) {
            T::same(1, $users->insert(['email' => "u$i@x.co", 'name' => "U$i"]));
        }
        T::same(['id' => 1, 'email' => 'a@x.co', 'name' => 'Ana'], $users->find(1));
        T::same([null, 'Ana', 'U7'], [$users->find(99), $users->orderBy('id')->value('name'), $users->where('id', 7)->value('name')]);
        T::same([25, true, false], [$users->count(), $users->where('id', 25)->exists(), $users->where('id', 26)->exists()]);
        $page = $users->orderBy('id')->paginate(2, 10);
        T::same([10, 2, 10, 25, 11], [count($page['data']), $page['page'], $page['per_page'], $page['total'], $page['data'][0]['id']]);
        T::same([5, 1], [count($users->paginate(3, 10)['data']), $users->paginate(0)['page']]);
        T::same([100, 1, 10], [$users->paginate(1, 500)['per_page'], $users->paginate(1, 0)['per_page'], $users->paginate(1, 50, 10)['per_page']]);
        T::same([['id' => 1, 'name' => 'Ana']], $users->orderBy('id')->paginate(1, 1, cols: 'id, name')['data']);
        T::same(['correo' => 'a@x.co', 'n' => 'Ana'], $users->first('email AS correo, users.name as n'));
        T::same(1, $users->where('id', 1)->update(['name' => 'Ana B']));
        T::same('Ana B', $users->where('id', 1)->value('name'));
        T::same(1, $users->where('id', 1)->delete());
        T::same(24, $users->count());
    },
    'update/delete sin where lanzan; updateAll/deleteAll funcionan' => function () use ($seeded): void {
        $users = $seeded()->table('users');
        T::throws(LogicException::class, fn () => $users->update(['name' => 'x']));
        T::throws(LogicException::class, fn () => $users->delete());
        T::same(3, $users->updateAll(['name' => 'x']));
        T::same(3, $users->where('name', 'x')->count());
        T::same(3, $users->deleteAll());
        T::same(0, $users->count());
    },
    'transacciones: commit, rollback y anidada' => function () use ($seeded): void {
        $db = $seeded();
        T::same('ok', $db->transaction(fn (Db $db) => $db->table('users')->insert(['email' => 'd@x.co']) === 1 ? 'ok' : 'no'));
        T::throws(RuntimeException::class, fn () => $db->transaction(function (Db $db): void {
            $db->table('users')->insert(['email' => 'e@x.co']);
            throw new RuntimeException('falla');
        }));
        $db->transaction(function (Db $db): void {
            $db->table('users')->insert(['email' => 'f@x.co']);
            T::throws(RuntimeException::class, fn () => $db->transaction(function (Db $db): void {
                $db->table('users')->insert(['email' => 'g@x.co']);
                throw new RuntimeException('interna');
            }));
            $db->transaction(fn (Db $db) => $db->table('users')->insert(['email' => 'h@x.co']));
        });
        T::same(['d@x.co', 'f@x.co', 'h@x.co'], array_column($db->table('users')->where('id', '>', 3)->orderBy('id')->get('email'), 'email'));
        T::same(0, new ReflectionProperty(Db::class, 'depth')->getValue($db));
    },
    '409 por UNIQUE y por FK a través del Kernel' => function () use ($boot, $migrated, $code): void {
        $app = $boot('db', $migrated());
        T::same([200, ['inserted' => 1]], [($r = $app->handle(Request::create('POST', '/users/raw', ['email' => 'a@x.co'])))->status, $r->data()]);
        $dup = $app->handle(Request::create('POST', '/users/raw', ['email' => 'a@x.co']));
        T::same([409, 'conflict'], [$dup->status, $code($dup->data())]);
        T::true(!str_contains($dup->body, 'UNIQUE'), $dup->body);
        $fk = $app->handle(Request::create('POST', '/posts', ['user_id' => 99, 'title' => 'x']));
        T::same([409, 'conflict'], [$fk->status, $code($fk->data())]);
        T::same(200, $app->handle(Request::create('POST', '/posts', ['user_id' => 1, 'title' => 'x']))->status);
        $null = $app->handle(Request::create('POST', '/users/raw', ['name' => 'sin email']));
        T::same([422, 'invalid'], [$null->status, $code($null->data())]);
        T::true(!str_contains($null->body, 'NOT NULL') && !str_contains($null->body, 'sin email'), $null->body);
        T::same(400, $app->handle(Request::create('POST', '/users/raw', ['email; drop' => 'x']))->status);
    },
    'unique (con except) y exists aceptan y rechazan' => function () use ($boot, $migrated): void {
        $app = $boot('db', $migrated());
        $r = $app->handle(Request::create('POST', '/users', ['email' => 'a@x.co', 'name' => 'Ana']));
        T::same([201, ['id' => 1, 'name' => 'Ana']], [$r->status, $r->data()]);
        $app->handle(Request::create('POST', '/users', ['email' => 'b@x.co']));
        $dup = $app->handle(Request::create('POST', '/users', ['email' => 'a@x.co']))->data();
        T::same(['email' => ['El campo email ya está en uso']], is_array($dup) && is_array($dup['error']) ? $dup['error']['details'] : null);
        T::same(200, $app->handle(Request::create('PATCH', '/users/1', ['email' => 'a@x.co']))->status);
        T::same(422, $app->handle(Request::create('PATCH', '/users/1', ['email' => 'b@x.co']))->status);
        T::same(200, $app->handle(Request::create('POST', '/posts/checked', ['user_id' => 2]))->status);
        $missing = $app->handle(Request::create('POST', '/posts/checked', ['user_id' => 9]));
        T::same([422, ['user_id' => ['El campo user_id no existe']]], [$missing->status, is_array($d = $missing->data()) && is_array($d['error']) ? $d['error']['details'] : null]);
    },
    '$db en el ámbito del endpoint y acción con constructor Db' => function () use ($boot, $seeded): void {
        $app = $boot('db', $seeded());
        T::same(['users' => 3], $app->handle(Request::create('GET', '/count'))->data());
        T::same(201, $app->handle(Request::create('POST', '/users', ['email' => 'z@x.co']))->status);
        T::same(['users' => 4], $app->handle(Request::create('GET', '/count'))->data());
    },
    'constructor con parámetro desconocido falla al compilar' => function () use ($boot): void {
        $m = T::throws(LogicException::class, fn () => $boot('dbbad', Db::memory()))->getMessage();
        T::true(str_contains($m, 'pide $mailer, que no es un servicio (disponibles: env, db, clientIp)'), $m);
    },
    'sin DATABASE_URL arranca; 503 con la causa solo en debug' => function () use ($boot, $code): void {
        if (getenv('DATABASE_URL') !== false) {
            return;
        }
        $r = $boot('db')->handle(Request::create('GET', '/count'));
        $d = $r->data();
        T::same([503, 'database_unavailable'], [$r->status, $code($d)]);
        T::same(['cause' => 'DATABASE_URL no definida'], is_array($d) && is_array($d['error']) ? $d['error']['details'] : null);
        T::true(!str_contains($boot('db', debug: false)->handle(Request::create('GET', '/count'))->body, 'details'));
    },
    'argumentos de unique/exists comprobados al compilar' => function () use ($boot): void {
        $m = T::throws(LogicException::class, fn () => $boot('dbrules', Db::memory()))->getMessage();
        T::true(str_contains($m, 'unique'), $m);
    },
    'unique/exists: identificadores y except validados al cargar' => function (): void {
        $rules = new DbRules(Db::memory());
        $v = new Validator($rules->rules(), DbRules::ARITY, $rules->compile());
        $m = T::throws(LogicException::class, fn () => $v->schema(['email' => 'unique:users;drop,email']))->getMessage();
        T::true(str_contains($m, 'identificador inválido «users;drop»') && str_contains($m, '«email»'), $m);
        T::throws(LogicException::class, fn () => $v->schema(['u' => 'exists:users,"id"']));
        $m = T::throws(LogicException::class, fn () => $v->schema(['email' => 'unique:users,email,id']))->getMessage();
        T::true(str_contains($m, '«id» debe ser un {param} de la ruta'), $m);
        $body = Endpoint::patch('/users', fn () => null)->expects(['email' => 'unique:users,email,id']);
        T::throws(LogicException::class, fn () => $body->compile($v));
        $route = Endpoint::patch('/users/{id}', fn () => null)->expects(['email' => 'unique:users,email,id']);
        T::same([['unique', ['users', 'email', 'id']]], $route->compile($v)->schema?->fields['email']->checks);
    },
    'unique con except: el id del cuerpo no salta la unicidad' => function () use ($boot, $migrated): void {
        $app = $boot('db', $migrated());
        $app->handle(Request::create('POST', '/users', ['email' => 'a@x.co']));
        $app->handle(Request::create('POST', '/users', ['email' => 'b@x.co']));
        $r = $app->handle(Request::create('PATCH', '/users/1', ['id' => 2, 'email' => 'b@x.co']));
        T::same(422, $r->status, 'el {id} de la ruta gana al del cuerpo');
    },
    'una transacción abandonada no pasa a la siguiente petición' => function () use ($boot, $migrated, $prop): void {
        $db = $migrated();
        $app = $boot('db', $db);
        T::same(['inserted' => 1], $app->handle(Request::create('POST', '/tx'))->data());
        T::same(['users' => 0], $app->handle(Request::create('GET', '/count'))->data());
        T::same('ok', $db->transaction(fn () => 'ok'));
        $fresh = Db::memory();
        $fresh->reset();
        T::same(null, $prop($fresh, 'pdo'));
    },
];

$pg = getenv('DATABASE_URL_TEST');
if (is_string($pg) && $pg !== '') {
    $tests['pgsql: CRUD, ilike, 409 y transacción anidada'] = function () use ($pg): void {
        $db = Db::fromUrl($pg);
        $db->exec('DROP TABLE IF EXISTS dot_t; CREATE TABLE dot_t (id SERIAL PRIMARY KEY, email TEXT UNIQUE NOT NULL)');
        T::same(['id' => 1], $db->table('dot_t')->insertReturning(['email' => 'A@x.co'], 'id'));
        T::same(1, $db->table('dot_t')->where('email', 'ilike', 'a@%')->count());
        T::same(409, T::throws(Fail::class, fn () => $db->table('dot_t')->insert(['email' => 'A@x.co']))->getCode());
        $db->transaction(function (Db $db): void {
            T::throws(RuntimeException::class, fn () => $db->transaction(function (Db $db): void {
                $db->table('dot_t')->insert(['email' => 'b@x.co']);
                throw new RuntimeException('interna');
            }));
        });
        T::same(1, $db->table('dot_t')->count());
        $db->exec('DROP TABLE dot_t');
    };
}

return $tests;
