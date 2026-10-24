<?php

declare(strict_types=1);

use Dot\Endpoint;
use Dot\Http\Request;

return Endpoint::post('/signup', fn (mixed $in, Request $r) => ['input' => $in, 'path' => $r->path])
    ->expects(['email' => 'required|email', 'age' => 'integer|min:18']);
