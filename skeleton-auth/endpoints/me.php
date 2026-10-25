<?php

declare(strict_types=1);

use App\Actions\ShowMe;
use Dot\Endpoint;

return Endpoint::get('/me', ShowMe::class);
