<?php

declare(strict_types=1);

namespace App\Auth;

use Dot\Endpoint;
use Dot\Env;
use Dot\Fail;
use Dot\Http\Request;
use Dot\Http\Response;

/** Middleware de POST /auth/register: con AUTH_REGISTRATION=0 responde 403 antes de validar nada. */
final readonly class RegistrationOpen
{
    public function __construct(private Env $env) {}

    /** @param \Closure(Request): Response $next */
    public function __invoke(Request $r, Endpoint $e, \Closure $next): Response
    {
        if (($this->env->get('AUTH_REGISTRATION') ?? '1') === '0') {
            throw new Fail(403, 'registration_disabled', 'El registro está desactivado');
        }
        return $next($r);
    }
}
