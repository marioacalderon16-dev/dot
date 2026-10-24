<?php

declare(strict_types=1);

use Dot\Endpoint;

return Endpoint::post('/items', fn (array $in) => $in)->group('public')->mcp('Crea un item')
    ->expects(['name' => 'required|string']);
