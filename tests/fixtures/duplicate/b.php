<?php

declare(strict_types=1);

use Dot\Endpoint;

return Endpoint::get('/x/{name}', fn () => 2);
