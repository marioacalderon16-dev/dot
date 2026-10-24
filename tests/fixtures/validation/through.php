<?php

declare(strict_types=1);

use Dot\Endpoint;
use Dot\Http\Request;
use Dot\Tests\Fixture\Stamp;

$stamp = fn (Request $r, Endpoint $e, Closure $next) => $next(Stamp::push($r, 'closure'));

return Endpoint::post('/through', fn (mixed $in, Request $r) => ['trace' => $r->attribute('trace'), 'input' => $in])
    ->expects(['name' => 'required|string|trim'])
    ->through($stamp, Stamp::class);
