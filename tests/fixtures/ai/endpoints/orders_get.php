<?php

declare(strict_types=1);

use Dot\Endpoint;

return Endpoint::get('/orders/{id}', fn (array $in) => ['id' => $in['id']])->group('public')->mcp('Lee un pedido');
