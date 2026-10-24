<?php

declare(strict_types=1);

use Dot\Endpoint;

return Endpoint::post('/tags', fn (array $input) => $input)->group('public')->expects(['slug' => 'required|slug']);
