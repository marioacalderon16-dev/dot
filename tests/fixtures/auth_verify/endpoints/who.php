<?php

declare(strict_types=1);

use Dot\Endpoint;
use Dot\Tests\Fixture\WhoAsks;

return Endpoint::get('/who', WhoAsks::class)->group('public');
