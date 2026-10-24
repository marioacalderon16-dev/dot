<?php

declare(strict_types=1);

use Dot\Endpoint;

return Endpoint::get('/admin/stats', fn () => ['ok' => true])->group('admin')->mcp('Estadísticas');
