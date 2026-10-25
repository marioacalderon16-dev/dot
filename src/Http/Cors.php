<?php

declare(strict_types=1);

namespace Dot\Http;

use Dot\Env;

/**
 * CORS para una lista explícita de orígenes (CORS_ORIGINS), sin credenciales: la auth va por Bearer.
 * El Kernel responde el preflight antes de rutas y auth, y decora todas las respuestas.
 */
final readonly class Cors
{
    private const string METHODS = 'GET, POST, PUT, PATCH, DELETE, OPTIONS';
    private const string HEADERS = 'Authorization, Content-Type, Idempotency-Key';
    private const string ORIGIN = '~^https?://[a-z0-9.-]+(:\d{1,5})?$~';

    /** @param list<string> $origins en minúsculas, sin barra final */
    public function __construct(private array $origins, private int $maxAge = 600) {}

    /** null si CORS_ORIGINS está vacía; «*» o un origen mal escrito lanzan al arrancar */
    public static function fromEnv(Env $env): ?self
    {
        $origins = array_values(array_filter(array_map(
            fn (string $o) => strtolower(trim($o)), explode(',', $env->get('CORS_ORIGINS') ?? ''),
        )));
        foreach ($origins as $o) {
            preg_match(self::ORIGIN, $o) === 1 || throw new \LogicException(
                "CORS_ORIGINS: «{$o}» no es un origen como https://app.example.com («*» no se admite)",
            );
        }
        return $origins === [] ? null : new self($origins);
    }

    /** OPTIONS con Access-Control-Request-Method: 204, con los Allow-* solo para un origen de la lista */
    public function preflight(Request $r): ?Response
    {
        if ($r->method !== 'OPTIONS' || $r->header('access-control-request-method') === null) {
            return null;
        }
        $allow = ['access-control-allow-methods' => self::METHODS, 'access-control-allow-headers' => self::HEADERS,
            'access-control-max-age' => (string) $this->maxAge];
        return new Response(204, $this->allowed($r) ? $allow : []);
    }

    public function decorate(Request $r, Response $res): Response
    {
        $vary = $res->header('vary');
        $res = $res->withHeader('vary', $vary === null ? 'Origin' : "$vary, Origin");
        $origin = (string) $r->header('origin');
        return !$this->allowed($r) ? $res : $res->withHeader('access-control-allow-origin', $origin)
            ->withHeader('access-control-expose-headers', 'Retry-After');
    }

    private function allowed(Request $r): bool { return in_array($r->header('origin'), $this->origins, true); }
}
