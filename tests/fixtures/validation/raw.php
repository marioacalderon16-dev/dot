<?php

declare(strict_types=1);

use Dot\Endpoint;

return Endpoint::get('/raw', fn (mixed $in) => $in);
