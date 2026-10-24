<?php

declare(strict_types=1);

namespace Dot\Tests\Fixture;

use Dot\Endpoint;
use Dot\Http\Request;
use Dot\Http\Response;

/** Middleware de clase: anota su paso en el atributo `trace`. */
final class Stamp
{
    public function __construct(private string $tag = 'stamp') {}

    public static function push(Request $r, string $tag): Request
    {
        $trace = $r->attribute('trace');
        return $r->withAttribute('trace', [...is_array($trace) ? $trace : [], $tag]);
    }

    /** @param \Closure(Request): Response $next */
    public function __invoke(Request $r, Endpoint $e, \Closure $next): Response { return $next(self::push($r, $this->tag)); }
}
