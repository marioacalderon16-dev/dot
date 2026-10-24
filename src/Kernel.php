<?php

declare(strict_types=1);

namespace Dot;

use Dot\Http\Request;
use Dot\Http\Response;
use Dot\Routing\Router;

/** Convierte una Request en una Response sin lanzar nunca; sin estado por petición. */
final readonly class Kernel
{
    public function __construct(private Router $router, private bool $debug = false) {}

    public static function boot(string $root, bool $debug = false): self
    {
        return new self(Router::fromDirectory("$root/endpoints", "$root/var/cache/routes.php", $debug), $debug);
    }

    public function handle(Request $request): Response
    {
        try {
            [$endpoint, $params] = $this->router->match($request->method, $request->path);
            $request = $request->withParams($params);
            $result = ($endpoint->handler)($request->input(), $request);
            $response = $result instanceof Response ? $result : ($result === null ? Response::noContent() : Response::json($result));
        } catch (Fail $e) {
            $response = $e->toResponse();
        } catch (\Throwable $e) {
            error_log((string) $e);
            $response = Response::error(500, 'internal_error', 'Internal Server Error', $this->debug ? self::debug($e) : []);
        }
        return $request->method === 'HEAD' ? new Response($response->status, $response->headers) : $response;
    }

    /** @return array<string, mixed> */
    private static function debug(\Throwable $e): array
    {
        $trace = array_slice(explode("\n", $e->getTraceAsString()), 0, 20);
        return ['exception' => $e::class, 'message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine(), 'trace' => $trace];
    }
}
