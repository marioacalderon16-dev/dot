<?php

declare(strict_types=1);

use Dot\Auth\Jwt;
use Dot\Db\Db;
use Dot\Db\DbRules;
use Dot\Endpoint;
use Dot\Env;
use Dot\Fail;
use Dot\Http\Idempotency;
use Dot\Http\Request;
use Dot\Http\Response;
use Dot\Kernel;
use Dot\Routing\Router;
use Dot\Cli\Testing\T;
use Dot\Validation\JsonSchema;
use Dot\Validation\Rules;
use Dot\Validation\Validator;

ini_set('error_log', '/dev/null');

/** @param array<string, string>|string $files endpoints (nombre => código tras `use Dot\Endpoint;`) o un fixture */
function aiRoot(array|string $files): string
{
    $root = sys_get_temp_dir() . '/dot-ai-' . bin2hex(random_bytes(4));
    register_shutdown_function(fn () => exec('rm -rf ' . escapeshellarg($root)));
    mkdir($root);
    if (is_string($files)) {
        symlink(__DIR__ . "/fixtures/$files/endpoints", "$root/endpoints");
        return $root;
    }
    mkdir("$root/endpoints");
    foreach ($files as $name => $code) {
        file_put_contents("$root/endpoints/$name.php", "<?php\n\nuse Dot\\Endpoint;\n\n$code\n");
    }
    return $root;
}

/**
 * @param array<string, string> $env
 * @return array{Kernel, Db}
 */
function aiBoot(array $env = []): array
{
    $db = Db::memory();
    $db->exec("CREATE TABLE hits (n INT); CREATE TABLE orders (id INTEGER PRIMARY KEY, status TEXT);
        INSERT INTO orders VALUES (1, 'pending'), (2, 'delivered')");
    $env = new Env(['JWT_SECRET' => 'una-clave-de-pruebas-de-32-bytes!', 'MCP_ORIGINS' => 'https://ok.test', ...$env]);
    $jwt = new Jwt('una-clave-de-pruebas-de-32-bytes!');
    return [Kernel::boot(aiRoot('ai'), false, ['env' => $env, 'jwt' => $jwt, 'db' => $db]), $db];
}

/**
 * @param array<mixed> $params
 * @param array<string, string> $headers
 */
function aiRpc(Kernel $k, string $method, array $params = [], array $headers = []): mixed
{
    $msg = ['jsonrpc' => '2.0', 'id' => 7, 'method' => $method, 'params' => $params === [] ? new stdClass() : $params];
    return json_decode($k->handle(Request::create('POST', '/mcp', $msg, $headers))->body, true);
}

/**
 * @param list<string> $roles
 * @param array<string, mixed> $extra
 * @return array<string, string>
 */
function aiBearer(array $roles = [], array $extra = [], string $sub = 'u1'): array
{
    return ['Authorization' => 'Bearer ' . new Jwt('una-clave-de-pruebas-de-32-bytes!')->issue($sub, $roles, $extra)];
}

/**
 * @param array<mixed> $json
 * @param array<string, string> $headers sin ellos va con el token de u1 (->idempotent() exige auth)
 */
function aiPost(Kernel $k, string $uri, array $json, string $key, array $headers = []): Response
{
    return $k->handle(Request::create('POST', $uri, $json, ['Idempotency-Key' => $key, ...($headers ?: aiBearer())]));
}

/** Navega un valor decodificado sin romper si falta algo. */
$at = function (mixed $v, int|string ...$keys): mixed {
    foreach ($keys as $k) {
        $v = is_array($v) ? $v[$k] ?? null : null;
    }
    return $v;
};
$hits = fn (Db $db): int => $db->table('hits')->count();
/** apply(): permitido, denegado (409 con current), carrera, 404, 422 y $extra con la columna de estado */
$applies = function (Db $db) use ($at): void {
    $db->exec("DROP TABLE IF EXISTS dot_orders; CREATE TABLE dot_orders (id INT PRIMARY KEY, status TEXT, note TEXT);
        INSERT INTO dot_orders VALUES (1, 'pending', NULL), (2, 'pending', NULL), (3, 'delivered', NULL)");
    $flow = Rules::transition('dot_orders', ['pending' => ['paid', 'cancelled'], 'paid' => ['shipped'],
        'shipped' => ['delivered'], 'delivered' => [], 'cancelled' => []], 'status');
    $fail = fn (Closure $fn): Fail => ($e = T::throws(Fail::class, $fn)) instanceof Fail ? $e : throw new LogicException();
    T::same(['id' => 1, 'status' => 'paid', 'note' => 'ok'], $flow->apply($db, 1, 'paid', ['note' => 'ok']));
    T::same('paid', $at($flow->apply($db, 1, 'paid'), 'status'), 'mismo estado = sin cambio');
    $denied = $fail(fn () => $flow->apply($db, 3, 'paid'));
    T::same([409, "El estado cambió a 'delivered': no se puede pasar a 'paid'.", ['current' => 'delivered', 'to' => 'paid']],
        [$denied->status, $denied->getMessage(), $denied->details]);
    T::same([null, null], [$flow->check($db, 'paid', 'status', ['id' => 2]), $flow->check($db, 'cancelled', 'status', ['id' => 2])]);
    T::same('paid', $at($flow->apply($db, 2, 'paid'), 'status'), 'la primera gana');
    $race = $fail(fn () => $flow->apply($db, 2, 'cancelled'));
    T::same([409, ['current' => 'paid', 'to' => 'cancelled']], [$race->status, $race->details]);
    T::same('paid', $db->table('dot_orders')->find(2)['status'] ?? null);
    T::same(404, $fail(fn () => $flow->apply($db, 99, 'paid'))->status);
    $bad = $fail(fn () => $flow->apply($db, 1, 'lost'));
    T::same([422, ['status']], [$bad->status, array_keys($bad->details)]);
    T::throws(LogicException::class, fn () => $flow->apply($db, 1, 'shipped', ['status' => 'delivered']));
    T::throws(LogicException::class, fn () => $flow->apply($db, 1, 'shipped', ['id' => 5]));
    T::throws(LogicException::class, fn () => Rules::transition('dot_orders', ['a' => []], '')->apply($db, 1, 'a'));
    T::same('paid', $db->table('dot_orders')->find(1)['status'] ?? null, 'nada cambió tras los fallos');
    $db->exec('DROP TABLE dot_orders');
};

return [
    'jsonschema: tipos, formatos, límites, regex, nullable, each, default y params' => function () use ($at): void {
        $schema = new Validator()->schema([
            'name' => 'required|string|min:2|max:20', 'age' => 'integer|between:1,99|default:5',
            'mail' => 'email|nullable', 'tags' => 'array|max:3|each:(string|in:a,b)', 'n' => 'numeric|in:1,2',
            'code' => ['regex:/^[A-Z]+$/u'], 'other' => ['string', 'regex:~^x$~'], 'ci' => ['string', 'regex:/x/i'], 'hash' => ['regex:#^a/b$#'], 'st' => 'nullable|string|in:a,b',
            'id' => 'integer',
        ]);
        $s = JsonSchema::object($schema, ['id', 'slug'], true);
        T::same(['type' => 'string', 'minLength' => 2, 'maxLength' => 20], $at($s, 'properties', 'name'));
        T::same(['type' => 'integer', 'minimum' => 1, 'maximum' => 99, 'default' => 5], $at($s, 'properties', 'age'));
        T::same(['type' => ['string', 'null'], 'format' => 'email'], $at($s, 'properties', 'mail'));
        $tags = ['type' => 'array', 'maxItems' => 3, 'items' => ['type' => 'string', 'enum' => ['a', 'b']]];
        T::same($tags, $at($s, 'properties', 'tags'));
        T::same(['type' => 'number', 'enum' => [1, 2]], $at($s, 'properties', 'n'));
        T::same(['pattern' => '^[A-Z]+$'], $at($s, 'properties', 'code'));
        T::same(['type' => 'string', 'pattern' => '^x$'], $at($s, 'properties', 'other'));
        T::same(['pattern' => '^a/b$'], $at($s, 'properties', 'hash'));
        T::same(['type' => ['string', 'null'], 'enum' => ['a', 'b', null]], $at($s, 'properties', 'st'));
        T::same(['type' => 'string'], $at($s, 'properties', 'ci'));
        T::same(['type' => 'integer'], $at($s, 'properties', 'id'), 'el schema manda sobre el param');
        T::same(['type' => 'string'], $at($s, 'properties', 'slug'));
        T::same(['id', 'slug', 'name'], $s['required'] ?? null);
        T::same(false, $s['additionalProperties'] ?? null);
        T::true(is_array($at($s, 'properties', 'idempotency_key')));
        T::same('{"type":"object","properties":{},"additionalProperties":false}', json_encode(JsonSchema::object(null)));
    },
    'herramientas: nombre derivado, repetido y sin descripción fallan al cargar' => function (): void {
        $e = Endpoint::get('/orders/{id}/lines-x', fn () => null)->mcp('Lee');
        T::same('get_orders_by_id_lines_x', $e->tool['name'] ?? null);
        T::same('get', Endpoint::get('/', fn () => null)->mcp('Raíz')->tool['name'] ?? null);
        $one = "return Endpoint::get('/a', fn () => 1)->mcp('A', name: 'x');";
        $router = Router::fromDirectory(aiRoot(['a' => $one]) . '/endpoints');
        T::same(['x' => 0], $router->tools());
        $two = ['a' => $one, 'b' => "return Endpoint::get('/b', fn () => 1)->mcp('B', name: 'x');"];
        $m = T::throws(LogicException::class, fn () => Router::fromDirectory(aiRoot($two) . '/endpoints'))->getMessage();
        T::true(str_contains($m, '«x» repetida'), $m);
        $m = T::throws(LogicException::class, fn () => Endpoint::get('/a', fn () => 1)->mcp(' '))->getMessage();
        T::true(str_contains($m, 'necesita descripción'), $m);
        T::throws(LogicException::class, fn () => Endpoint::get('/a', fn () => 1)->mcp('A', name: 'a b'));
    },
    'mcp: sin herramientas no hay /mcp' => function (): void {
        $k = Kernel::boot(aiRoot('authpublic'), false, ['env' => new Env()]);
        T::same(404, $k->handle(Request::create('POST', '/mcp', ['method' => 'ping', 'id' => 1]))->status);
    },
    'mcp: initialize, ping, notificación, parse error, lote, GET y Origin' => function () use ($at): void {
        [$k] = aiBoot(['APP_NAME' => 'tienda']);
        $init = aiRpc($k, 'initialize', ['protocolVersion' => '2025-03-26']);
        T::same('2025-03-26', $at($init, 'result', 'protocolVersion'));
        T::same(['name' => 'tienda', 'version' => '0.5.0'], $at($init, 'result', 'serverInfo'));
        T::same(false, $at($init, 'result', 'capabilities', 'tools', 'listChanged'));
        T::same('2025-06-18', $at(aiRpc($k, 'initialize', ['protocolVersion' => '1999']), 'result', 'protocolVersion'));
        T::same(['jsonrpc' => '2.0', 'id' => 7, 'result' => []], aiRpc($k, 'ping'));
        $note = $k->handle(Request::create('POST', '/mcp', ['jsonrpc' => '2.0', 'method' => 'notifications/initialized']));
        T::same([202, ''], [$note->status, $note->body]);
        $raw = fn (string $body) => json_decode($k->handle(new Request('POST', '/mcp', body: $body))->body, true);
        T::same(-32700, $at($raw('{bad'), 'error', 'code'));
        T::same(-32600, $at($raw('[{"jsonrpc":"2.0","id":1,"method":"ping"}]'), 'error', 'code'));
        T::same(-32600, $at($raw('{"id":1}'), 'error', 'code'));
        T::same(-32600, $at($raw('{"id":1,"method":"ping"}'), 'error', 'code'), 'sin jsonrpc');
        T::same(-32600, $at($raw('{"jsonrpc":"1.0","id":1,"method":"ping"}'), 'error', 'code'));
        foreach (['{"a":1}', '[1]', '1.5', 'true'] as $id) {
            $r = $raw('{"jsonrpc":"2.0","id":' . $id . ',"method":"ping"}');
            T::same([-32600, null], [$at($r, 'error', 'code'), $at($r, 'id')], "id $id");
        }
        T::same('a', $at($raw('{"jsonrpc":"2.0","id":"a","method":"ping"}'), 'id'));
        T::same(-32601, $at(aiRpc($k, 'nope'), 'error', 'code'));
        T::same(405, $k->handle(Request::create('GET', '/mcp'))->status);
        $evil = Request::create('POST', '/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['Origin' => 'https://evil.test']);
        T::same(403, $k->handle($evil)->status);
        $ok = Request::create('POST', '/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['Origin' => 'https://ok.test']);
        T::same(200, $k->handle($ok)->status);
    },
    'mcp: list filtra por token y rol; oculta = desconocida' => function () use ($at): void {
        [$k] = aiBoot();
        $names = fn (mixed $r): array => array_column(is_array($t = $at($r, 'result', 'tools')) ? $t : [], 'name');
        T::same(['post_items', 'get_orders_by_id'], $names(aiRpc($k, 'tools/list')));
        T::same(['post_guarded', 'post_items', 'create_order', 'get_orders_by_id'], $names(aiRpc($k, 'tools/list', [], aiBearer())));
        T::true(in_array('get_admin_stats', $names(aiRpc($k, 'tools/list', [], aiBearer(['admin']))), true));
        $tool = $at(aiRpc($k, 'tools/list', [], aiBearer()), 'result', 'tools', 2);
        T::same(['Crear', 'Crea un pedido'], [$at($tool, 'title'), $at($tool, 'description')]);
        T::same(['qty'], $at($tool, 'inputSchema', 'required'));
        T::true(is_array($at($tool, 'inputSchema', 'properties', 'idempotency_key')));
        $hidden = aiRpc($k, 'tools/call', ['name' => 'get_admin_stats'], aiBearer());
        $unknown = aiRpc($k, 'tools/call', ['name' => 'nope']);
        T::same([-32602, 'Unknown tool: get_admin_stats'], [$at($hidden, 'error', 'code'), $at($hidden, 'error', 'message')]);
        T::same('Unknown tool: nope', $at($unknown, 'error', 'message'));
        T::same(401, $k->handle(Request::create('POST', '/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['Authorization' => 'Bearer x']))->status);
        $bad = fn (string $tool): Response => $k->handle(Request::create('POST', '/mcp', ['jsonrpc' => '2.0', 'id' => 1,
            'method' => 'tools/call', 'params' => ['name' => $tool]], ['Authorization' => 'Bearer x']));
        T::same([401, $bad('nope')->body], [$bad('get_admin_stats')->status, $bad('get_admin_stats')->body]);
        $big = new Request('POST', '/mcp', [], ['content-type' => 'application/json'], str_repeat(' ', (1 << 20) + 1) . '{}');
        T::same(413, $k->handle($big)->status);
    },
    'mcp: call pasa por guard, through y Validator; 2xx en texto; params codificados' => function () use ($at): void {
        [$k] = aiBoot();
        $call = fn (string $name, array $args = [], ?string $sub = null, bool $ok = false) => $at(aiRpc(
            $k, 'tools/call', ['name' => $name, 'arguments' => $args], $sub === null ? [] : aiBearer([], ['ok' => $ok], $sub),
        ), 'result');
        $text = fn (mixed $r): mixed => json_decode(is_string($t = $at($r, 'content', 0, 'text')) ? $t : '', true);
        $denied = $call('post_guarded', [], 'u1');
        T::same([true, 'forbidden'], [$at($denied, 'isError'), $at($text($denied), 'error', 'code')]);
        T::same(418, $at($text($call('post_guarded', [], 'u1', true)), 'error', 'status'));
        $invalid = $call('post_items');
        T::same([true, 'invalid'], [$at($invalid, 'isError'), $at($text($invalid), 'error', 'code')]);
        T::true(is_array($at($text($invalid), 'error', 'details', 'name')));
        $ok = $call('post_items', ['name' => 'x']);
        T::same([null, '{"name":"x"}', ['name' => 'x']], [$at($ok, 'isError'), $at($ok, 'content', 0, 'text'), $at($ok, 'structuredContent')]);
        T::same(['id' => '../x'], $at($call('get_orders_by_id', ['id' => '../x']), 'structuredContent'));
        T::same('invalid', $at($text($call('get_orders_by_id')), 'error', 'code'), 'param que falta');
        $diverted = aiRpc($k, 'tools/call', ['name' => 'get_orders_by_id', 'arguments' => ['id' => 'export']]);
        T::same([-32602, 'Unknown tool: get_orders_by_id'], [$at($diverted, 'error', 'code'), $at($diverted, 'error', 'message')]);
    },
    'mcp: la auditoría lleva herramienta, estado y HMAC, nunca valores' => function (): void {
        [$k] = aiBoot();
        $log = tempnam(sys_get_temp_dir(), 'dot-log') ?: '';
        $old = ini_set('error_log', $log);
        aiRpc($k, 'tools/call', ['name' => 'post_items', 'arguments' => ['name' => 'secreto-123']]);
        ini_set('error_log', $old === false ? '' : $old);
        $line = (string) file_get_contents($log);
        unlink($log);
        T::true(preg_match('~dot\.mcp tool=post_items status=200 ms=[\d.]+ args=[0-9a-f]{16}$~m', $line) === 1, $line);
        T::true(!str_contains($line, 'secreto'), $line);
        $log = tempnam(sys_get_temp_dir(), 'dot-log') ?: '';
        ini_set('error_log', $log);
        [$k] = aiBoot(['JWT_SECRET' => '']);
        aiRpc($k, 'tools/call', ['name' => 'post_items', 'arguments' => ['name' => 'x']]);
        aiRpc($k, 'tools/call', ['name' => "x\ny"]);
        ini_set('error_log', $old === false ? '' : $old);
        $line = (string) file_get_contents($log);
        unlink($log);
        T::true(str_contains($line, 'define APP_KEY') && str_contains($line, 'status=200 ms='), $line);
        T::true(preg_match('~args=-$~m', $line) === 1 && str_contains($line, 'dot.mcp denied tool=x_y'), $line);
    },
    'idempotencia: sin cabecera, replay, mismatch, por usuario y vía MCP' => function () use ($hits, $at): void {
        [$k, $db] = aiBoot();
        $k->handle(Request::create('POST', '/orders', ['qty' => 1], aiBearer()));
        $k->handle(Request::create('POST', '/orders', ['qty' => 1], aiBearer()));
        T::same(2, $hits($db));
        $first = aiPost($k, '/orders', ['qty' => 2], 'k1');
        $again = aiPost($k, '/orders', ['qty' => 2], 'k1');
        T::same([201, 3, $first->body, 'true', '/orders/9'], [$again->status, $hits($db), $again->body,
            $again->header('idempotent-replayed'), $again->header('location')]);
        T::same(null, $first->header('idempotent-replayed'));
        $bad = aiPost($k, '/orders', ['qty' => 3], 'k1');
        T::same([422, 'idempotency_mismatch'], [$bad->status, $at($bad->data(), 'error', 'code')]);
        T::same(400, aiPost($k, '/orders', ['qty' => 2], "k\n")->status);
        T::same([422, 422], [aiPost($k, '/orders', ['qty' => 0], 'k4')->status, aiPost($k, '/orders', ['qty' => 0], 'k4')->status]);
        T::same(null, aiPost($k, '/orders', ['qty' => 0], 'k4')->header('idempotent-replayed'), 'un 4xx no se guarda');
        T::same(201, aiPost($k, '/orders', ['qty' => 5], 'k4')->status, 'la clave quedó libre');
        T::same(4, $hits($db));
        $cart = fn (int $id): mixed => $at(aiPost($k, "/carts/$id/lines", [], 'same')->data(), 'cart');
        T::same(['1', '2', 2], [$cart(1), $cart(2), $hits($db) - 4], 'la clave usa el path real');
        T::same(400, aiPost($k, '/orders', ['qty' => 2], str_repeat('k', 256))->status);
        aiPost($k, '/notes', [], 'n', aiBearer(sub: 'a'));
        $b = aiPost($k, '/notes', [], 'n', aiBearer(sub: 'b'));
        T::same(['user' => 'b', 'n' => 8], $b->data());
        T::same('true', aiPost($k, '/notes', [], 'n', aiBearer(sub: 'b'))->header('idempotent-replayed'));
        $args = ['qty' => 4, 'idempotency_key' => 'mcp-1'];
        aiRpc($k, 'tools/call', ['name' => 'create_order', 'arguments' => $args], aiBearer());
        $r = aiRpc($k, 'tools/call', ['name' => 'create_order', 'arguments' => $args], aiBearer());
        T::same([9, 4], [$hits($db), $at($r, 'result', 'structuredContent', 'qty')]);
    },
    'idempotencia: en curso 409, reserva colgada se recupera, 5xx no se guarda' => function () use ($hits): void {
        [$k, $db] = aiBoot();
        aiPost($k, '/orders', ['qty' => 1], 'warm');
        $id = hash('sha256', Idempotency::canonical(['POST', '/orders', 'u1', 'busy']));
        $fp = hash('sha256', Idempotency::canonical(['qty' => 1]));
        $db->run('INSERT INTO dot_idempotency ("key", fp, status, created, expires) VALUES (?, ?, 0, ?, ?)', [$id, $fp, time(), time() + 99]);
        $busy = aiPost($k, '/orders', ['qty' => 1], 'busy');
        T::same([409, 1, '1'], [$busy->status, $hits($db), $busy->header('retry-after')]);
        $db->run('UPDATE dot_idempotency SET created = ? WHERE "key" = ?', [time() - 61, $id]);
        T::same([201, 2], [aiPost($k, '/orders', ['qty' => 1], 'busy')->status, $hits($db)]);
        T::same(500, aiPost($k, '/boom', [], 'b')->status);
        T::same(500, aiPost($k, '/boom', [], 'b')->status);
        T::same(4, $hits($db), 'el 5xx no se repite: se vuelve a ejecutar');
    },
    'idempotencia: en GET falla al cargar' => function (): void {
        $m = T::throws(LogicException::class, fn () => Endpoint::get('/x', fn () => 1)->idempotent()->compile(new Validator()));
        T::true(str_contains($m->getMessage(), 'solo vale en POST y PATCH'));
    },
    'idempotencia: en una ruta pública falla al cargar' => function (): void {
        $root = aiRoot(['p' => "return Endpoint::post('/p', fn () => 1)->group('public')->idempotent();"]);
        $env = new Env(['JWT_SECRET' => 'una-clave-de-pruebas-de-32-bytes!']);
        $m = T::throws(LogicException::class, fn () => Kernel::boot($root, true, ['env' => $env, 'db' => Db::memory()]))->getMessage();
        T::true(str_contains($m, '->idempotent() necesita una ruta con auth: los anónimos compartirían las claves'), $m);
    },
    'idempotencia: Postgres (DATABASE_URL_TEST)' => function (): void {
        $url = getenv('DATABASE_URL_TEST');
        if (!is_string($url) || $url === '' || !extension_loaded('pdo_pgsql')) {
            return;
        }
        $db = Db::fromUrl($url);
        $db->exec('DROP TABLE IF EXISTS dot_idempotency');
        $stage = new Idempotency($db);
        $e = Endpoint::post('/p', fn () => 1)->idempotent();
        $n = 0;
        $next = function () use (&$n): Response { $n++; return Response::json(['n' => $n]); };
        $r = Request::create('POST', '/p', ['a' => 1], ['Idempotency-Key' => 'pg']);
        $stage($r, $e, $next);
        T::same(['true', 1], [$stage($r, $e, $next)->header('idempotent-replayed'), $n]);
        $db->exec('DROP TABLE dot_idempotency');
    },
    'transition: permitida, denegada, final, sin fila y mapa malo' => function () use ($at): void {
        [$k] = aiBoot();
        $patch = fn (int $id, string $to): Response => $k->handle(Request::create('PATCH', "/orders/$id", ['status' => $to]));
        $denied = $patch(1, 'shipped');
        T::same(["No se puede pasar de 'pending' a 'shipped'. Permitidos: paid, cancelled."], $at($denied->data(), 'error', 'details', 'status'));
        $paid = $patch(1, 'paid');
        T::same([200, 'paid'], [$paid->status, $at($paid->data(), 'status')], 'el handler aplica el cambio');
        T::same(["'delivered' es un estado final: no admite cambios."], $at($patch(2, 'paid')->data(), 'error', 'details', 'status'));
        T::same(200, $patch(2, 'delivered')->status, 'mismo estado');
        T::same(404, $patch(99, 'shipped')->status, 'sin fila la regla no decide; apply da 404');
        $bad = [['a' => ['b']], ['a' => ['a'], 'b' => []], ['a' => ['b'], 'b' => ['a']], ['a' => 'b', 'b' => []]];
        foreach ($bad as $steps) {
            T::throws(LogicException::class, fn () => Rules::transition('orders', $steps));
        }
        T::throws(LogicException::class, fn () => Rules::transition('orders; drop', ['a' => []]));
        $db = Db::memory();
        $schema = new Validator(new DbRules($db)->rules(), DbRules::ARITY, new DbRules($db)->compile())->schema(['s' => ['string', Rules::transition('t', ['a' => ['b'], 'b' => []])]]);
        T::same(['type' => 'string', 'enum' => ['a', 'b']], $at(JsonSchema::object($schema), 'properties', 's'));
        T::throws(LogicException::class, fn () => new Validator(new DbRules($db)->rules(), DbRules::ARITY, new DbRules($db)->compile())->schema(['s' => 'transition:x']));
        $m = T::throws(LogicException::class, fn () => new Validator()->schema(['s' => [Rules::transition('t', ['a' => []])]]))->getMessage();
        T::true(str_contains($m, 'DbRules'), $m);
        $rule = new DbRules($db)->rules()['transition'];
        T::throws(LogicException::class, fn () => $rule('a', ['no'], 's', []));
    },
    'transition: apply atómico en SQLite' => fn () => $applies(Db::memory()),
    'transition: apply atómico en Postgres (DATABASE_URL_TEST)' => function () use ($applies): void {
        $url = getenv('DATABASE_URL_TEST');
        if (is_string($url) && $url !== '' && extension_loaded('pdo_pgsql')) {
            $applies(Db::fromUrl($url));
        }
    },
];
