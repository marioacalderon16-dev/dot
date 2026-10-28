<?php

declare(strict_types=1);

namespace Dot;

use Dot\Auth\Authenticate;
use Dot\Auth\Groups;
use Dot\Auth\Jwt;
use Dot\Db\Db;
use Dot\Db\DbRules;
use Dot\Http\ClientIp;
use Dot\Http\Cors;
use Dot\Http\Idempotency;
use Dot\Http\Request;
use Dot\Http\Response;
use Dot\Mcp\Server;
use Dot\Routing\Router;
use Dot\Validation\Validator;

/**
 * Convierte una Request en una Response sin lanzar nunca; sin estado por petición.
 * Orden de cada petición: stages (auth 401, roles y guard 403) → through() del endpoint → Validator → handler.
 *
 * @phpstan-type Stage callable(Request, Endpoint, \Closure(Request): Response): Response
 */
final readonly class Kernel
{
    /**
     * @param list<Stage> $stages comunes a todas las rutas, antes del through() de cada una (auth en la fase 4)
     * @param array<string, object> $services se inyectan por nombre de parámetro en los constructores
     */
    public function __construct(
        private Router $router,
        private Validator $validator,
        private bool $debug = false,
        private array $stages = [],
        private array $services = [],
        private ?Server $mcp = null,
        private ?Cors $cors = null,
    ) {}

    /**
     * Crea `env` ("$root/.env" + entorno real, que gana), `db` (DATABASE_URL), `jwt` (JWT_SECRET) y los grupos
     * (config/groups.php); luego los de los plugins, y los $services inyectados ganan a todos. Con alguna ruta
     * ->mcp(), sirve POST /mcp.
     *
     * @param array<string, object> $services
     * @param list<Plugin>|null $plugins null carga config/plugins.php
     * @param bool|null $freshRoutes reconstruye la caché de rutas; por defecto, solo en debug
     * @param bool $cache false compila en memoria sin leer ni escribir var/cache/routes.php
     */
    public static function boot(
        string $root, bool $debug = false, array $services = [], ?bool $freshRoutes = null, bool $cache = true,
        ?array $plugins = null,
    ): self {
        $plugins = $plugins === null ? Plugins::load("$root/config/plugins.php") : new Plugins($plugins);
        $env = $services['env'] ?? null;
        $env = $env instanceof Env ? $env : new Env([...Env::read("$root/.env"), ...getenv()]);
        $db = $services['db'] ?? null;
        $db = $db instanceof Db ? $db : Db::fromUrl($env->get('DATABASE_URL'), $root);
        $groups = $services['groups'] ?? null;
        $groups = $groups instanceof Groups ? $groups : Groups::fromFile("$root/config/groups.php");
        $jwt = $services['jwt'] ?? null;
        $secret = ($env->get('JWT_SECRET') ?? '') !== '';
        $jwt = $jwt instanceof Jwt ? $jwt : ($secret ? Jwt::fromEnv($env, $debug) : null);
        $base = ['env' => $env, 'db' => $db, 'clientIp' => ClientIp::fromEnv($env)];
        $core = [...$base, ...($jwt === null ? [] : ['jwt' => $jwt])];
        $services = [...$core, ...$plugins->services($env, $core, $services, $root), ...$services];
        $dbRules = new DbRules($db);
        $app = self::rules("$root/config/rules.php", $dbRules->rules());
        $rules = Plugins::merge('regla', ['núcleo' => $dbRules->rules(), 'app' => $app, ...$plugins->rules()]);
        $validator = new Validator($rules, DbRules::ARITY, $dbRules->compile());
        $compile = fn (Endpoint $e): Endpoint => $groups->apply($e->compile($validator, array_keys($services)));
        $file = $cache ? "$root/var/cache/routes.php" : null;
        $dirs = $plugins->dirs("$root/endpoints", 'endpoints');
        $router = Router::fromDirectories($dirs, $file, $freshRoutes ?? $debug, $compile, $services);
        if ($jwt === null && ($route = $router->firstAuthenticated()) !== null) {
            throw new \LogicException("$route requiere JWT_SECRET (o ->group('public'))");
        }
        $verify = self::verifier("$root/config/auth.php", $services);
        $auth = $jwt === null ? null : new Authenticate($jwt, $verify);
        // La auditoría MCP firma los argumentos con una subclave derivada de JWT_SECRET o APP_KEY (Server::hmac).
        $key = $env->get('JWT_SECRET') ?: $env->get('APP_KEY') ?: '';
        $origins = array_values(array_filter(array_map(trim(...), explode(',', $env->get('MCP_ORIGINS') ?? ''))));
        $name = $env->get('APP_NAME') ?: 'dot';
        $mcp = $router->tools() === [] ? null : new Server($router, $auth, $key, $origins, $name);
        $warn = 'Dot\\Mcp: define APP_KEY para que la auditoría lleve el HMAC de los argumentos (ahora args=-)';
        $mcp !== null && $key === '' && error_log($warn);
        $stages = [...array_filter([$auth]), ...$plugins->stages($services), new Idempotency($db)];
        return new self($router, $validator, $debug, $stages, $services, $mcp, Cors::fromEnv($env));
    }

    /** el router compilado (comandos routes, tools, openapi) */
    public function router(): Router { return $this->router; }

    /** con CORS_ORIGINS, el preflight se responde antes de rutas y auth, y toda respuesta lleva Vary: Origin */
    public function handle(Request $request): Response
    {
        $response = $this->cors?->preflight($request) ?? $this->dispatch($request);
        return $this->cors?->decorate($request, $response) ?? $response;
    }

    private function dispatch(Request $request): Response
    {
        try {
            if ($this->mcp !== null && $request->path === '/mcp') {
                return $this->mcp->handle($request, $this);
            }
            [$endpoint, $params] = $this->router->match($request->method, $request->path);
            $request = $request->withParams($params);
            $response = $this->pipeline($endpoint)($request);
        } catch (Fail $e) {
            $response = $e->toResponse($this->debug);
        } catch (\Throwable $e) {
            error_log((string) $e);
            $details = $this->debug ? self::debug($e) : [];
            $response = Response::error(500, 'internal_error', 'Internal Server Error', $details);
        } finally {
            $db = $this->services['db'] ?? null;
            $db instanceof Db && $db->reset();
        }
        return $request->method === 'HEAD' ? new Response($response->status, $response->headers) : $response;
    }

    /** @return \Closure(Request): Response las capas alrededor del handler, nuevas en cada petición */
    private function pipeline(Endpoint $endpoint): \Closure
    {
        $middleware = array_map(fn ($m) => is_string($m) ? $this->instance($m) : $m, $endpoint->middleware);
        $layers = [...$this->stages, ...$middleware, $this->validator];
        $next = $this->terminal($endpoint);
        foreach (array_reverse($layers) as $layer) {
            $next = fn (Request $r): Response => self::response($layer($r, $endpoint, $next));
        }
        return $next;
    }

    /** @return \Closure(Request): Response */
    private function terminal(Endpoint $endpoint): \Closure
    {
        $handler = $endpoint->handler;
        return fn (Request $r): Response => self::response(is_string($handler)
            ? $this->instance($handler)($r->attribute('dot.input'), $r->attribute('user'), $r)
            : $handler($r->attribute('dot.input'), $r));
    }

    /** @param class-string $class el constructor recibe los servicios por nombre de parámetro */
    private function instance(string $class): callable
    {
        $params = new \ReflectionClass($class)->getConstructor()?->getParameters() ?? [];
        $args = array_intersect_key($this->services, array_flip(array_map(fn ($p) => $p->name, $params)));
        $object = new $class(...$args);
        if (!is_callable($object)) {
            throw new \LogicException("$class no es invocable");
        }
        return $object;
    }

    /**
     * Reglas propias de la app: config/rules.php devuelve ['slug' => fn ($valor, $args, $campo, $datos): ?string].
     *
     * @param array<string, mixed> $builtin reglas de la DB, que no se pueden redefinir
     * @return array<string, \Closure>
     */
    private static function rules(string $file, array $builtin): array
    {
        $rules = is_file($file) ? require $file : [];
        $bad = new \LogicException("$file debe devolver ['nombre' => fn (\$valor, \$args, \$campo, \$datos): ?string]"
            . ' sin redefinir ' . implode(', ', array_keys($builtin)));
        $out = [];
        foreach (is_array($rules) ? $rules : throw $bad as $name => $rule) {
            if (!is_string($name) || !$rule instanceof \Closure || isset($builtin[$name])) {
                throw $bad;
            }
            $out[$name] = $rule;
        }
        return $out;
    }

    /**
     * config/auth.php, con los servicios en el ámbito como los endpoints, devuelve ['verify' => fn (User $u): ?User].
     *
     * @param array<string, object> $services
     */
    private static function verifier(string $file, array $services): ?\Closure
    {
        if (!is_file($file)) {
            return null;
        }
        $conf = (static function (string $__f, array $__s): mixed {
            extract($__s, EXTR_SKIP);
            return require $__f;
        })($file, $services);
        $ok = is_array($conf) && array_keys($conf) === ['verify'] && $conf['verify'] instanceof \Closure;
        $bad = "$file debe devolver ['verify' => fn (User \$u): ?User] (claves admitidas: verify)";
        return $ok ? $conf['verify'] : throw new \LogicException($bad);
    }

    private static function response(mixed $result): Response
    {
        return match (true) {
            $result instanceof Response => $result,
            $result === null => Response::noContent(),
            default => Response::json($result),
        };
    }

    /** @return array<string, mixed> */
    private static function debug(\Throwable $e): array
    {
        $trace = array_slice(explode("\n", $e->getTraceAsString()), 0, 20);
        $where = ['file' => $e->getFile(), 'line' => $e->getLine()];
        return ['exception' => $e::class, 'message' => $e->getMessage(), ...$where, 'trace' => $trace];
    }
}
