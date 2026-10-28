<?php

declare(strict_types=1);

namespace Dot\Mcp;

use Dot\Auth\Authenticate;
use Dot\Auth\User;
use Dot\Fail;
use Dot\Http\Idempotency;
use Dot\Http\Request;
use Dot\Http\Response;
use Dot\Kernel;
use Dot\Routing\Router;
use Dot\Validation\JsonSchema;

/**
 * MCP por HTTP (POST /mcp, JSON-RPC 2.0 sin lotes): cada ->mcp() es una herramienta y tools/call
 * ejecuta la ruta con la pipeline completa (auth, guard, through, Validator). Solo audita un HMAC de los argumentos.
 *
 * @phpstan-import-type Route from Router
 */
final readonly class Server
{
    public const array VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];
    public const string VERSION = '0.5.0';
    private const int MAX_BODY = 1 << 20;

    /** @param list<string> $origins orígenes permitidos en la cabecera Origin (sin ella, se acepta) */
    public function __construct(
        private Router $router,
        private ?Authenticate $auth,
        #[\SensitiveParameter] private string $secret = '',
        private array $origins = [],
        private string $name = 'dot',
    ) {}

    public function handle(Request $r, Kernel $k): Response
    {
        if (($origin = $r->header('origin')) !== null && !in_array($origin, $this->origins, true)) {
            throw Fail::forbidden('Origin not allowed');
        }
        if ($r->method !== 'POST') {
            throw Fail::methodNotAllowed(['POST']);
        }
        if (strlen($r->body) > self::MAX_BODY) {
            throw Fail::with(413, 'Payload Too Large');
        }
        $msg = json_decode($r->body, true);
        if (!is_array($msg) || array_is_list($msg) || !is_string($method = $msg['method'] ?? null)) {
            $parse = json_last_error() !== JSON_ERROR_NONE;
            return self::reply(null, ['error' => $parse ? [-32700, 'Parse error'] : [-32600, 'Invalid Request']]);
        }
        $id = $msg['id'] ?? null;
        if (($msg['jsonrpc'] ?? null) !== '2.0' || !(is_int($id) || is_string($id) || $id === null)) {
            return self::reply(null, ['error' => [-32600, 'Invalid Request']]);
        }
        if (!array_key_exists('id', $msg)) {
            return new Response(202);
        }
        $params = is_array($msg['params'] ?? null) ? $msg['params'] : [];
        try {
            return self::reply($id, ['result' => match ($method) {
                'initialize' => [
                    'protocolVersion' => in_array($v = $params['protocolVersion'] ?? null, self::VERSIONS, true)
                        ? $v : self::VERSIONS[0],
                    'capabilities' => ['tools' => ['listChanged' => false]],
                    'serverInfo' => ['name' => $this->name, 'version' => self::VERSION],
                ],
                'ping' => new \stdClass(),
                'tools/list' => ['tools' => $this->list($r)],
                'tools/call' => $this->call($r, $k, $params),
                default => throw new \OutOfBoundsException('Method not found', -32601),
            }]);
        } catch (\OutOfBoundsException $x) {
            return self::reply($id, ['error' => [$x->getCode(), $x->getMessage()]]);
        }
    }

    /** @return list<array<string, mixed>> las herramientas que el usuario (o el anónimo) puede usar */
    private function list(Request $r): array
    {
        $user = $this->auth?->identify($r);
        $tools = [];
        foreach ($this->router->tools() as $idx) {
            if ($this->visible($user, $idx)) {
                $route = $this->router->routes()[$idx];
                $e = $this->router->endpoint($idx);
                $input = JsonSchema::object($e->schema, $route['params'], isset($e->meta['idempotent']));
                $tools[] = array_filter([...$route['tool'] ?? [], 'inputSchema' => $input]);
            }
        }
        return $tools;
    }

    /**
     * Oculta, desconocida o desviada a otra ruta dan el mismo -32602; el token se valida antes de buscarla.
     *
     * @param array<mixed> $params
     * @return array<string, mixed>
     */
    private function call(Request $r, Kernel $k, array $params): array
    {
        $user = $this->auth?->identify($r);
        $name = is_string($params['name'] ?? null) ? $params['name'] : '';
        $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        $idx = $this->router->tools()[$name] ?? null;
        $route = $idx !== null && $this->visible($user, $idx) ? $this->router->routes()[$idx] : null;
        $missing = array_filter($route['params'] ?? [], fn (string $p) => self::text($args[$p] ?? null) === '');
        $inner = $route === null || $missing !== [] ? null : $this->inner($r, $route, $args);
        $diverted = $inner !== null && ($this->router->find($inner->method, $inner->path)[0] ?? null) !== $idx;
        if ($route === null || $diverted) {
            error_log('dot.mcp denied tool=' . substr(preg_replace('~[^\w-]~', '_', $name) ?? '', 0, 64));
            throw new \OutOfBoundsException("Unknown tool: $name", -32602);
        }
        $start = hrtime(true);
        $res = $inner === null
            ? Fail::invalid(array_fill_keys($missing, ['Este parámetro de la ruta es obligatorio']))->toResponse()
            : $k->handle($inner);
        $res->runAfter(); // la respuesta MCP es otra: las tareas de la herramienta van antes de contestar
        $ms = (hrtime(true) - $start) / 1e6;
        error_log(sprintf('dot.mcp tool=%s status=%d ms=%.1f args=%s', $name, $res->status, $ms, $this->hmac($args)));
        $data = json_decode($res->body, true);
        $content = ['content' => [['type' => 'text', 'text' => $res->body]]];
        if ($res->status >= 400) {
            return [...$content, 'isError' => true];
        }
        return $content + (is_array($data) && !array_is_list($data) ? ['structuredContent' => $data] : []);
    }

    /**
     * @param Route $route
     * @param array<mixed> $args los {param} van codificados en la ruta; el resto, en la query o el cuerpo
     */
    private function inner(Request $r, array $route, array $args): Request
    {
        $path = $route['path'];
        foreach ($route['params'] as $p) {
            $path = str_replace("{{$p}}", rawurlencode(self::text($args[$p] ?? null)), $path);
        }
        $rest = array_diff_key($args, array_flip(['idempotency_key', ...$route['params']]));
        $key = $args['idempotency_key'] ?? null;
        $headers = ['authorization' => $r->header('authorization'), 'idempotency-key' => $key];
        $headers = array_filter($headers, is_string(...));
        $get = $route['method'] === 'GET' || $route['method'] === 'DELETE';
        $query = $get && $rest !== [] ? '?' . http_build_query($rest) : '';
        return Request::create($route['method'], $path . $query, $get ? null : $rest, $headers);
    }

    private function visible(?User $user, int $idx): bool
    {
        return Authenticate::allows($user, $this->router->routes()[$idx]['roles']);
    }

    /**
     * HMAC truncado con una subclave propia; '-' sin secreto estable (define APP_KEY). Nunca registra valores.
     *
     * @param array<mixed> $args
     */
    private function hmac(array $args): string
    {
        $key = hash_hmac('sha256', 'dot.mcp', $this->secret);
        return $this->secret === '' ? '-' : substr(hash_hmac('sha256', Idempotency::canonical($args), $key), 0, 16);
    }

    private static function text(mixed $v): string { return is_scalar($v) && !is_bool($v) ? (string) $v : ''; }

    /** @param array{result: mixed}|array{error: array{int, string}} $body */
    private static function reply(int|string|null $id, array $body): Response
    {
        [$code, $message] = $body['error'] ?? [0, ''];
        $error = isset($body['error']) ? ['error' => ['code' => $code, 'message' => $message]] : $body;
        return Response::json(['jsonrpc' => '2.0', 'id' => $id, ...$error]);
    }
}
