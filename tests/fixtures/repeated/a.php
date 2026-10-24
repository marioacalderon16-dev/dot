<?php

declare(strict_types=1);

use Dot\Endpoint;

return Endpoint::get('/a/{id}/b/{id}', fn () => 1);
