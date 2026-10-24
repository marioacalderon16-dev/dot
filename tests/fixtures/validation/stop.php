<?php

declare(strict_types=1);

use Dot\Endpoint;
use Dot\Http\Request;
use Dot\Http\Response;

return Endpoint::get('/stop', fn () => throw new LogicException('no debe llegar'))
    ->expects(['name' => 'required'])
    ->through(fn (Request $r) => Response::json(['cortado' => true], 403));
