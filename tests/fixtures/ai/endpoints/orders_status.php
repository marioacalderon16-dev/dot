<?php

declare(strict_types=1);

use Dot\Db\Db;
use Dot\Endpoint;
use Dot\Validation\Rules;

$flow = Rules::transition('orders', ['pending' => ['paid', 'cancelled'], 'paid' => ['shipped'],
    'shipped' => ['delivered'], 'delivered' => [], 'cancelled' => []], 'status');
/** @var Db $db */
$handler = function (array $in) use ($db, $flow): array {
    [$id, $to] = [$in['id'] ?? null, $in['status'] ?? null];
    if (!is_int($id) || !is_string($to)) {
        throw new LogicException('la ruta y expects garantizan id entero y status texto');
    }
    return $flow->apply($db, $id, $to);
};
return Endpoint::patch('/orders/{id}', $handler)
    ->group('public')
    ->expects(['id' => 'required|integer', 'status' => ['required', 'string', $flow]]);
