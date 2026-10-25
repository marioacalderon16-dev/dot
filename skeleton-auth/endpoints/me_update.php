<?php

declare(strict_types=1);

use App\Actions\UpdateMe;
use Dot\Endpoint;

return Endpoint::patch('/me', UpdateMe::class);
