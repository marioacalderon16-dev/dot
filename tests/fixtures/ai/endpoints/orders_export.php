<?php

declare(strict_types=1);

use Dot\Endpoint;

return Endpoint::get('/orders/export', fn () => ['export' => true])->group('public');
