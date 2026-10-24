<?php

declare(strict_types=1);

use Dot\Endpoint;
use Dot\Tests\Fixture\NeedsUnknown;

return Endpoint::get('/a', NeedsUnknown::class);
