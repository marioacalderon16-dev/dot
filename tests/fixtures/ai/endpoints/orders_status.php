<?php

declare(strict_types=1);

use Dot\Endpoint;
use Dot\Validation\Rules;

$steps = ['pending' => ['paid', 'cancelled'], 'paid' => ['shipped'], 'shipped' => ['delivered'], 'delivered' => [],
    'cancelled' => []];
return Endpoint::patch('/orders/{id}', fn (array $in) => $in)->group('public')
    ->expects(['status' => ['required', 'string', Rules::transition('orders', $steps)]]);
