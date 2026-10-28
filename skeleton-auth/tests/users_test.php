<?php

declare(strict_types=1);

use App\Auth\Users;
use Dot\Cli\Testing\T;
use Dot\Db\Db;
use Dot\Db\Migrator;

require_once __DIR__ . '/support.php';

return [
    'un usuario normal en /users da 403; un admin, 200 paginado y con filtro exacto por email' => function (): void {
        [$app, $db] = authApp();
        [, $user] = register($app, 'ana@example.com');
        $admin = admin($app, $db, 'root@example.com');
        T::same(403, call($app, 'GET', '/users', token: $user)->status);
        $r = call($app, 'GET', '/users?per=1', token: $admin);
        T::same(200, $r->status, $r->body);
        T::same([2, 1, 1], [data($r, 'total'), data($r, 'per_page'), count((array) data($r, 'data'))]);
        $r = call($app, 'GET', '/users?email=ANA@example.com', token: $admin);
        T::same([1, 'ana@example.com'], [data($r, 'total'), data($r, 'data', '0', 'email')]);
        T::same(0, data(call($app, 'GET', '/users?email=an@example.com', token: $admin), 'total'));
    },
    'degradar a un admin le quita el acceso al instante; al último, 409' => function (): void {
        [$app, $db] = authApp();
        $root = admin($app, $db, 'root@example.com');
        $other = admin($app, $db, 'otro@example.com');
        $ids = array_map(text(...), array_column($db->raw('SELECT id, email FROM users'), 'id', 'email'));
        T::same(200, call($app, 'GET', '/users', token: $other)->status);
        $r = call($app, 'PATCH', "/users/{$ids['otro@example.com']}", ['roles' => ['user']], $root);
        T::same([200, ['user']], [$r->status, data($r, 'roles')], $r->body);
        T::same(403, call($app, 'GET', '/users', token: $other)->status);
        $self = "/users/{$ids['root@example.com']}";
        T::same(409, call($app, 'PATCH', $self, ['roles' => ['user']], $root)->status);
        T::same(422, call($app, 'PATCH', $self, ['roles' => ['dios']], $root)->status);
        T::same(404, call($app, 'GET', '/users/nada', token: $root)->status);
    },
    'el usuario borrado da 401; borrarse a sí mismo, 409' => function (): void {
        [$app, $db] = authApp();
        $root = admin($app, $db, 'root@example.com');
        [$id, $token] = register($app, 'ana@example.com');
        T::same(204, call($app, 'DELETE', "/users/$id", token: $root)->status);
        T::same(401, call($app, 'GET', '/me', token: $token)->status);
        $me = text(data(call($app, 'GET', '/me', token: $root), 'user', 'id'));
        T::same(409, call($app, 'DELETE', "/users/$me", token: $root)->status);
    },
    'revoke: 204 y los tokens del usuario dejan de valer; 404 si no existe; solo admin' => function (): void {
        [$app, $db] = authApp();
        $root = admin($app, $db, 'root@example.com');
        [$id, $token] = register($app, 'ana@example.com');
        T::same(403, call($app, 'POST', "/users/$id/revoke", token: $token)->status);
        T::same(204, call($app, 'POST', "/users/$id/revoke", token: $root)->status);
        T::same(401, call($app, 'GET', '/me', token: $token)->status);
        T::same(404, call($app, 'POST', '/users/nada/revoke', token: $root)->status);
    },
    'ninguna respuesta lleva el hash de la contraseña' => function (): void {
        [$app, $db] = authApp();
        $root = admin($app, $db, 'root@example.com');
        [$id, $token] = register($app, 'ana@example.com');
        // call() ya falla si el cuerpo contiene password_hash, $argon2 o $2y$
        call($app, 'GET', '/users', token: $root);
        call($app, 'GET', "/users/$id", token: $root);
        call($app, 'PATCH', "/users/$id", ['name' => 'Ana'], $root);
        call($app, 'GET', '/me', token: $token);
        $change = ['password' => 'nueva-clave-larga', 'current_password' => 'secreto-largo-1'];
        call($app, 'PATCH', '/me', $change, $token);
        call($app, 'POST', '/auth/login', ['email' => 'ana@example.com', 'password' => 'nueva-clave-larga']);
        T::true(true);
    },
    'bin/admin.php: crea con STDIN; si existe, solo con --promote, nueva contraseña y bump' => function (): void {
        $file = sys_get_temp_dir() . '/dot-admin-' . bin2hex(random_bytes(4)) . '.sqlite';
        try {
            $db = Db::fromUrl("sqlite:$file");
            new Migrator($db, dirname(__DIR__) . '/database/migrations')->run();
            $users = new Users($db);
            $users->create('ana@example.com', 'Ana', 'secreto-largo-1');
            /** @return array{int, string} código y salida */
            $run = function (string $stdin, string ...$args) use ($file): array {
                $cmd = [PHP_BINARY, dirname(__DIR__) . '/bin/admin.php', ...array_values($args)];
                $env = [...getenv(), 'DATABASE_URL' => "sqlite:$file"];
                $proc = proc_open($cmd, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, $env);
                is_resource($proc) || throw new RuntimeException('proc_open falló');
                fwrite($pipes[0], $stdin);
                fclose($pipes[0]);
                $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
                return [proc_close($proc), $out];
            };
            $before = $users->byEmailWithHash('ana@example.com');
            [$code, $out] = $run("otra-clave-larga\n", 'ana@example.com');
            T::true($code === 1 && str_contains($out, '--promote'), $out);
            T::same($before, $users->byEmailWithHash('ana@example.com'));
            [$code, $out] = $run("corta\n", 'ana@example.com', '--promote');
            T::true($code === 1 && str_contains($out, 'al menos 12') && !str_contains($out, '#0'), $out);
            T::same(0, $run("otra-clave-larga\n", 'ana@example.com', '--promote')[0]);
            $after = $users->byEmailWithHash('ana@example.com');
            T::same([['user', 'admin'], ($before['tv'] ?? 0) + 1], [$after['roles'] ?? null, $after['tv'] ?? null]);
            T::true(App\Auth\Passwords::verify('otra-clave-larga', $after['hash'] ?? null));
            T::same(0, $run("clave-larga-nueva\n", 'nuevo@example.com', 'Nuevo')[0]);
            T::same(['user', 'admin'], $users->byEmailWithHash('nuevo@example.com')['roles'] ?? null);
        } finally {
            is_file($file) && unlink($file);
        }
    },
    'MCP: el admin ve y usa las herramientas de usuarios; un usuario normal no ve ninguna' => function (): void {
        [$app, $db] = authApp();
        [, $user] = register($app, 'ana@example.com');
        $admin = admin($app, $db, 'root@example.com');
        $rpc = fn (string $token, string $method, array $params = []) => call(
            $app, 'POST', '/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], $token,
        );
        T::same([], data($rpc($user, 'tools/list'), 'result', 'tools'));
        $tools = array_column((array) data($rpc($admin, 'tools/list'), 'result', 'tools'), 'name');
        sort($tools);
        T::same(['get_users', 'get_users_by_id', 'patch_users_by_id', 'post_users_by_id_revoke'], $tools);
        $r = $rpc($admin, 'tools/call', ['name' => 'get_users', 'arguments' => ['email' => 'ana@example.com']]);
        T::true(data($r, 'result', 'isError') !== true, $r->body);
        T::true(str_contains(text(data($r, 'result', 'content', '0', 'text')), 'ana@example.com'), $r->body);
    },
    'bin/admin.php --token: token de asistente con los roles del usuario, revocable' => function (): void {
        $file = sys_get_temp_dir() . '/dot-agent-' . bin2hex(random_bytes(4)) . '.sqlite';
        $secret = bin2hex(random_bytes(32));
        try {
            $db = Db::fromUrl("sqlite:$file");
            new Migrator($db, dirname(__DIR__) . '/database/migrations')->run();
            $id = (new Users($db))->create('root@example.com', 'Root', 'secreto-largo-1', ['user', 'admin'], true);
            $run = function (string ...$args) use ($file, $secret): array {
                $cmd = [PHP_BINARY, dirname(__DIR__) . '/bin/admin.php', ...array_values($args)];
                $env = [...getenv(), 'DATABASE_URL' => "sqlite:$file", 'JWT_SECRET' => $secret];
                $proc = proc_open($cmd, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, $env);
                is_resource($proc) || throw new RuntimeException('proc_open falló');
                fclose($pipes[0]);
                $out = trim((string) stream_get_contents($pipes[1]));
                $err = (string) stream_get_contents($pipes[2]);
                return [proc_close($proc), $out, $err];
            };
            T::same(1, $run('nadie@example.com', '--token')[0]);
            T::same(2, $run('root@example.com', '--token', '--days=91')[0]);
            [$code, $token, $err] = $run('root@example.com', '--token', '--days=7');
            T::same(0, $code, $err);
            $vars = ['JWT_SECRET' => $secret, 'AUTH_VERIFY_URL' => 'https://x.test/#t={token}'];
            $vars += ['AUTH_RESET_URL' => $vars['AUTH_VERIFY_URL'], 'AUTH_EMAIL_URL' => $vars['AUTH_VERIFY_URL']];
            $services = ['env' => new Dot\Env($vars), 'db' => $db, 'mailer' => authApp()[2]];
            $app = Dot\Kernel::boot(dirname(__DIR__), services: $services, freshRoutes: true, cache: false);
            T::same(200, call($app, 'GET', '/users', token: $token)->status);
            T::same(204, call($app, 'POST', "/users/$id/revoke", token: $token)->status);
            T::same(401, call($app, 'GET', '/users', token: $token)->status);
        } finally {
            is_file($file) && unlink($file);
        }
    },
];
