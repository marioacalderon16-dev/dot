<?php

declare(strict_types=1);

use Dot\Endpoint;

return Endpoint::post('/a', fn () => null)->expects(['email' => 'unique:users']);
