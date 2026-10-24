<?php

declare(strict_types=1);

use Dot\Endpoint;

return Endpoint::post('/users', fn () => null)->expects(['name' => 'required|nope']);
