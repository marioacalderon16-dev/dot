<?php

declare(strict_types=1);

use Dot\Endpoint;
use Dot\Http\Request;

return Endpoint::get('/me', fn (array $input, Request $req) => ['roles' => $req->user()?->roles]);
