<?php

declare(strict_types=1);

namespace Dot;

use Dot\Auth\Authenticate;
use Dot\Auth\Groups;
use Dot\Auth\Jwt;
use Dot\Db\Db;
use Dot\Http\Request;
use Dot\Http\Response;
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
    ) {}

    /**
     * Crea `env` ("$root/.env" + entorno real, que gana), `db` (DATABASE_URL), `jwt` (JWT_SECRET) y los grupos
     * (config/groups.php); los $services inyectados ganan.
     *
     * @param array<string, object> $services
     */
    public static function boot(string $root, bool $debug = false, array $services = []): self
    {
        $env = $services['env'] ?? null;
        $env = $env instanceof Env ? $env : new Env([...Env::read("$root/.env"), ...getenv()]);
        $db = $services['db'] ?? null;
        $db = $db instanceof Db ? $db : Db::fromUrl($env->get('DATABASE_URL'), $root);
        $groups = $services['groups'] ?? null;
        $groups = $groups instanceof Groups ? $groups : Groups::fromFile("$root/config/groups.php");
        $jwt = $services['jwt'] ?? null;
        $secret = ($env->get('JWT_SECRET') ?? '') !== '';
        $jwt = $jwt instanceof Jwt ? $jwt : ($secret ? Jwt::fromEnv($env, $debug) : null);
        $services = ['env' => $env, 'db' => $db, ...($jwt === null ? [] : ['jwt' => $jwt]), ...$services];
        $validator = new Validator($db->rules(), Db::ARITY);
        $compile = fn (Endpoint $e): Endpoint => $groups->apply($e->compile($validator, array_keys($services)));
        $router = Router::fromDirectory("$root/endpoints", "$root/var/cache/routes.php", $debug, $compile, $services);
        if ($jwt === null && ($route = $router->firstAuthenticated()) !== null) {
            throw new \LogicException("$route requiere JWT_SECRET (o ->group('public'))");
        }
        return new self($router, $validator, $debug, $jwt === null ? [] : [new Authenticate($jwt)], $services);
    }

    public function handle(Request $request): Response
    {
        try {
            [$endpoint, $params] = $this->router->match($request->method, $request->path);
            $request = $request->withParams($params);
            $response = $this->pipeline($endpoint)($request);
        } catch (Fail $e) {
            $cause = $this->debug ? $e->getPrevious()?->getMessage() : null;
            $details = $cause === null ? $e->details : [...$e->details, 'cause' => $cause];
            $response = Response::error($e->status, $e->error, $e->getMessage(), $details, $e->headers);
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
        $layers = $this->stages;
        foreach ($endpoint->middleware as $middleware) {
            $layers[] = is_string($middleware) ? $this->instance($middleware) : $middleware;
        }
        $layers[] = $this->validator;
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
        return function (Request $r) use ($handler): Response {
            $input = $r->attribute('dot.input');
            if (is_string($handler)) {
                return self::response($this->instance($handler)($input, $r->attribute('user')));
            }
            return self::response($handler($input, $r));
        };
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

    private static function response(mixed $result): Response
    {
        if ($result instanceof Response) {
            return $result;
        }
        return $result === null ? Response::noContent() : Response::json($result);
    }

    /** @return array<string, mixed> */
    private static function debug(\Throwable $e): array
    {
        $trace = array_slice(explode("\n", $e->getTraceAsString()), 0, 20);
        $where = ['file' => $e->getFile(), 'line' => $e->getLine()];
        return ['exception' => $e::class, 'message' => $e->getMessage(), ...$where, 'trace' => $trace];
    }
}
