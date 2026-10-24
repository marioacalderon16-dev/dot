<?php

declare(strict_types=1);

namespace Dot;

use Dot\Http\Request;
use Dot\Http\Response;
use Dot\Routing\Router;
use Dot\Validation\Validator;

/**
 * Convierte una Request en una Response sin lanzar nunca; sin estado por petición.
 * Orden de cada petición: stages → through() del endpoint → Validator → handler.
 *
 * @phpstan-type Stage callable(Request, Endpoint, \Closure(Request): Response): Response
 */
final readonly class Kernel
{
    /** @param list<Stage> $stages comunes a todas las rutas, antes del through() de cada una (auth en la fase 4) */
    public function __construct(
        private Router $router,
        private Validator $validator,
        private bool $debug = false,
        private array $stages = [],
    ) {}

    public static function boot(string $root, bool $debug = false): self
    {
        $validator = new Validator();
        $compile = fn (Endpoint $e): Endpoint => $e->compile($validator);
        $router = Router::fromDirectory("$root/endpoints", "$root/var/cache/routes.php", $debug, $compile);
        return new self($router, $validator, $debug);
    }

    public function handle(Request $request): Response
    {
        try {
            [$endpoint, $params] = $this->router->match($request->method, $request->path);
            $request = $request->withParams($params);
            $response = $this->pipeline($endpoint)($request);
        } catch (Fail $e) {
            $response = $e->toResponse();
        } catch (\Throwable $e) {
            error_log((string) $e);
            $details = $this->debug ? self::debug($e) : [];
            $response = Response::error(500, 'internal_error', 'Internal Server Error', $details);
        }
        return $request->method === 'HEAD' ? new Response($response->status, $response->headers) : $response;
    }

    /** @return \Closure(Request): Response las capas alrededor del handler, nuevas en cada petición */
    private function pipeline(Endpoint $endpoint): \Closure
    {
        $layers = $this->stages;
        foreach ($endpoint->middleware as $middleware) {
            $layers[] = is_string($middleware) ? self::instance($middleware) : $middleware;
        }
        $layers[] = $this->validator;
        $next = self::terminal($endpoint);
        foreach (array_reverse($layers) as $layer) {
            $next = fn (Request $r): Response => self::response($layer($r, $endpoint, $next));
        }
        return $next;
    }

    /** @return \Closure(Request): Response */
    private static function terminal(Endpoint $endpoint): \Closure
    {
        $handler = $endpoint->handler;
        return function (Request $r) use ($handler): Response {
            $input = $r->attribute('dot.input');
            if (is_string($handler)) {
                return self::response(self::instance($handler)($input, $r->attribute('user')));
            }
            return self::response($handler($input, $r));
        };
    }

    /** @param class-string $class */
    private static function instance(string $class): callable
    {
        $object = new $class();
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
