<?php

declare(strict_types=1);

use Dot\Auth\Jwt;
use Dot\Env;
use Dot\Http\Request;
use Dot\Http\Response;
use Dot\Kernel;
use Dot\Cli\Testing\T;

ini_set('error_log', '/dev/null');
$fixtures = __DIR__ . '/fixtures';
$authJwt = new Jwt('una-clave-de-pruebas-de-32-bytes!');
/** Raíz temporal con endpoints/ y config/ del fixture enlazados; se borra al terminar el proceso. */
$authRoot = function (string $fixture) use ($fixtures): string {
    $root = sys_get_temp_dir() . '/dot-auth-' . bin2hex(random_bytes(4));
    register_shutdown_function(fn () => exec('rm -rf ' . escapeshellarg($root)));
    mkdir($root);
    foreach (['endpoints', 'config'] as $dir) {
        is_dir("$fixtures/$fixture/$dir") && symlink("$fixtures/$fixture/$dir", "$root/$dir");
    }
    return $root;
};
$authBoot = function (string $fixture, ?Jwt $jwt = null, bool $debug = false, ?string $root = null, ?Env $env = null) use ($authRoot): Kernel {
    $services = ['env' => $env ?? new Env(), ...($jwt === null ? [] : ['jwt' => $jwt])];
    return Kernel::boot($root ?? $authRoot($fixture), $debug, $services);
};
$app = $authBoot('auth', $authJwt);

/**
 * @param list<string>|null $roles null = sin cabecera Authorization
 * @param array<string, mixed> $extra
 * @param array<mixed>|null $json
 */
function authCall(
    Kernel $app, Jwt $jwt, string $method, string $uri, ?array $roles = null, array $extra = [], ?array $json = null,
    int|string $sub = 'u1',
): Response {
    $headers = $roles === null ? [] : ['Authorization' => 'bearer ' . $jwt->issue($sub, $roles, $extra)];
    return $app->handle(Request::create($method, $uri, $json, $headers));
}
/** @return array<mixed> */
$body = fn (Response $r): array => is_array($d = json_decode($r->body, true)) ? $d : [];
$code = fn (Response $r): mixed => is_array($e = $body($r)['error'] ?? null) ? $e['code'] ?? null : null;

return [
    'ruta pública sin token; 401 sin token con WWW-Authenticate' => function () use ($app, $authJwt, $code): void {
        T::same(200, authCall($app, $authJwt, 'GET', '/public')->status);
        $r = authCall($app, $authJwt, 'GET', '/me');
        T::same([401, 'unauthorized', 'Bearer'], [$r->status, $code($r), $r->headers['www-authenticate'] ?? null]);
    },
    'token inválido: sin motivo para el cliente, visible en debug' => function () use ($app, $authBoot, $authJwt): void {
        $bad = Request::create('GET', '/me', headers: ['Authorization' => 'Bearer a.b.c']);
        $r = $app->handle($bad);
        T::true($r->status === 401 && !str_contains($r->body, 'details'), $r->body);
        $debug = $authBoot('auth', $authJwt, true)->handle($bad);
        T::true(str_contains($debug->body, '"cause":') && str_contains($debug->body, 'segmento no v'), $debug->body);
    },
    'roles: admin 403, staff con editor pasa, grupo propio' => function () use ($app, $authJwt): void {
        T::same(403, authCall($app, $authJwt, 'GET', '/admin', ['editor'])->status);
        T::same(200, authCall($app, $authJwt, 'GET', '/admin', ['admin'])->status);
        T::same(200, authCall($app, $authJwt, 'GET', '/staff', ['editor'])->status);
        T::same(403, authCall($app, $authJwt, 'GET', '/billing', ['editor'])->status);
        T::same(200, authCall($app, $authJwt, 'GET', '/billing', ['finance'])->status);
    },
    'guard: false da 403 antes del Validator; auth antes de through' => function () use ($app, $authJwt): void {
        T::same(401, authCall($app, $authJwt, 'POST', '/guarded', null, [], [])->status);
        T::same(403, authCall($app, $authJwt, 'POST', '/guarded', [], ['ok' => false], [])->status);
        T::same(403, authCall($app, $authJwt, 'POST', '/guarded', [], ['ok' => 1], ['name' => 'x'])->status);
        T::same(418, authCall($app, $authJwt, 'POST', '/guarded', [], ['ok' => true], [])->status);
    },
    'la acción recibe el User y la closure usa $req->user()' => function () use ($app, $authJwt, $body): void {
        $user = $body(authCall($app, $authJwt, 'POST', '/action', ['a'], [], ['name' => 'x']))['user'] ?? null;
        T::true(is_array($user) && $user['id'] === 'u1' && $user['roles'] === ['a']);
        T::same(['id' => '42'], $body(authCall($app, $authJwt, 'GET', '/me', [], sub: 42)));
    },
    'sin secreto la carga falla; solo públicas funciona; guard en pública falla' => function () use ($authBoot): void {
        $m = T::throws(LogicException::class, fn () => $authBoot('auth', debug: true))->getMessage();
        T::true(str_contains($m, "requiere JWT_SECRET (o ->group('public'))"), $m);
        T::same(200, $authBoot('authpublic')->handle(Request::create('GET', '/public'))->status);
        $m = T::throws(LogicException::class, fn () => $authBoot('authguard', debug: true))->getMessage();
        T::true(str_contains($m, 'ruta pública'), $m);
    },
    'con caché de rutas y sin secreto falla en boot; JWT_SECRET del entorno basta' => function () use ($authBoot, $authRoot): void {
        $root = $authRoot('auth');
        $env = new Env(['JWT_SECRET' => 'una-clave-de-pruebas-de-32-bytes!']);
        T::same(200, $authBoot('auth', root: $root, env: $env)->handle(Request::create('GET', '/public'))->status);
        T::true(is_file("$root/var/cache/routes.php"));
        $m = T::throws(LogicException::class, fn () => $authBoot('auth', root: $root))->getMessage();
        T::same("POST /action requiere JWT_SECRET (o ->group('public'))", $m);
    },
    'modo worker: la segunda petición sin token da 401' => function () use ($app, $authJwt): void {
        T::same(200, authCall($app, $authJwt, 'GET', '/me', [])->status);
        T::same(401, authCall($app, $authJwt, 'GET', '/me')->status);
    },
    'token sin sub da 401; 403 con cause solo en debug' => function () use ($app, $authBoot, $authJwt, $code): void {
        $noSub = new Jwt('una-clave-de-pruebas-de-32-bytes!');
        $b64 = fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $data = $b64('{"alg":"HS256"}') . '.' . $b64('{"exp":' . (time() + 60) . '}');
        $token = "$data." . $b64(hash_hmac('sha256', $data, 'una-clave-de-pruebas-de-32-bytes!', true));
        $r = $app->handle(Request::create('GET', '/me', headers: ['Authorization' => "Bearer $token"]));
        T::same([401, 'unauthorized'], [$r->status, $code($r)]);
        T::true($noSub->decode($noSub->issue(1)) !== []);
        $debug = $authBoot('auth', $authJwt, true);
        T::true(str_contains(authCall($debug, $authJwt, 'GET', '/staff', ['x'])->body, '"cause":"roles: admin, editor"'));
        T::true(str_contains(authCall($debug, $authJwt, 'POST', '/guarded', [], [], [])->body, '"cause":"guard"'));
        T::true(!str_contains(authCall($app, $authJwt, 'GET', '/staff', ['x'])->body, 'cause'));
    },
    'config/auth.php: verify null da 401 y su User manda' => function () use ($authBoot, $authJwt): void {
        $app = $authBoot('auth_verify', $authJwt, env: new Env(['REVOKED' => 'u2', 'ROLES' => 'admin']));
        T::same(401, authCall($app, $authJwt, 'GET', '/me', ['user'], sub: 'u2')->status);
        $r = authCall($app, $authJwt, 'GET', '/me', ['user']);
        T::same([200, ['roles' => ['admin']]], [$r->status, $r->data()]);
        T::same(200, authCall($app, $authJwt, 'GET', '/admin', ['user'])->status);
        $app = $authBoot('auth_verify', $authJwt, env: new Env(['ROLES' => 'user']));
        T::same(403, authCall($app, $authJwt, 'GET', '/admin', ['admin'])->status);
    },
    'config/auth.php malformado: LogicException al arrancar' => function () use ($authBoot, $authJwt): void {
        foreach (["['verify' => 'strtolower']", "fn () => null", "['verify' => fn (\$u) => \$u, 'x' => 1]"] as $bad) {
            $root = sys_get_temp_dir() . '/dot-authconf-' . bin2hex(random_bytes(4));
            mkdir("$root/config", 0o777, true);
            file_put_contents("$root/config/auth.php", "<?php return $bad;");
            try {
                $e = T::throws(LogicException::class, fn () => $authBoot('auth', $authJwt, root: $root));
                T::true(str_contains($e->getMessage(), "['verify' => fn (User \$u): ?User]"), $e->getMessage());
            } finally {
                exec('rm -rf ' . escapeshellarg($root));
            }
        }
    },
    'la acción recibe la Request como tercer argumento; clientIp con TRUST_PROXY_HOPS' => function () use ($authBoot, $authJwt): void {
        $app = $authBoot('auth_verify', $authJwt, env: new Env(['TRUST_PROXY_HOPS' => '1']));
        $r = new Request('GET', '/who', headers: ['x-forwarded-for' => '6.6.6.6, 203.0.113.9'], remote: '10.0.0.1');
        T::same(['path' => '/who', 'ip' => '203.0.113.9'], $app->handle($r)->data());
        T::throws(LogicException::class, fn () => $authBoot('auth_verify', $authJwt, env: new Env(['TRUST_PROXY_HOPS' => 'x'])));
    },
    'CORS: preflight 204 antes de auth, Allow-Origin solo para la lista, Vary siempre' => function () use ($authBoot, $authJwt): void {
        $env = new Env(['CORS_ORIGINS' => 'https://app.example.com, http://localhost:5173']);
        $app = $authBoot('auth', $authJwt, env: $env);
        $pre = fn (string $origin) => $app->handle(new Request('OPTIONS', '/me', headers: [
            'origin' => $origin, 'access-control-request-method' => 'GET',
            'access-control-request-headers' => 'authorization']));
        $ok = $pre('https://app.example.com');
        T::same([204, 'https://app.example.com', 'Origin'], [$ok->status, $ok->header('access-control-allow-origin'),
            $ok->header('vary')]);
        T::true(str_contains((string) $ok->header('access-control-allow-headers'), 'Authorization'));
        T::true(str_contains((string) $ok->header('access-control-allow-methods'), 'PATCH'));
        T::same('600', $ok->header('access-control-max-age'));
        T::same(null, $ok->header('access-control-allow-credentials'));
        $evil = $pre('https://evil.example');
        T::same([204, null, null], [$evil->status, $evil->header('access-control-allow-origin'),
            $evil->header('access-control-allow-methods')]);
        $get = fn (string $origin) => $app->handle(new Request('GET', '/me', headers: ['origin' => $origin]));
        T::same([401, 'http://localhost:5173', 'Origin'], [$get('http://localhost:5173')->status,
            $get('http://localhost:5173')->header('access-control-allow-origin'), $get('http://x.test')->header('vary')]);
        T::same(null, $get('http://x.test')->header('access-control-allow-origin'));
        $plain = $authBoot('auth', $authJwt)->handle(new Request('GET', '/public', headers: ['origin' => 'http://x.test']));
        T::same([null, null], [$plain->header('vary'), $plain->header('access-control-allow-origin')]);
        foreach (['*', 'https://a.com/', 'a.com'] as $bad) {
            T::throws(LogicException::class, fn () => $authBoot('auth', $authJwt, env: new Env(['CORS_ORIGINS' => $bad])));
        }
    },
    'la tabla de la caché lleva roles y guard por ruta' => function () use ($authBoot, $authRoot, $authJwt): void {
        $root = $authRoot('auth');
        $authBoot('auth', $authJwt, root: $root);
        $table = require "$root/var/cache/routes.php";
        $routes = [];
        foreach (is_array($table) && is_array($table['routes'] ?? null) ? $table['routes'] : [] as $route) {
            is_array($route) && $routes[] = [$route['method'], $route['path'], $route['roles'], $route['guard']];
        }
        T::true(in_array(['GET', '/public', null, false], $routes, true));
        T::true(in_array(['GET', '/staff', ['admin', 'editor'], false], $routes, true));
        T::true(in_array(['POST', '/guarded', [], true], $routes, true));
        T::true(in_array(['GET', '/billing', ['admin', 'finance'], false], $routes, true));
    },
];
