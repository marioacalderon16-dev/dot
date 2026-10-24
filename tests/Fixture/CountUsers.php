<?php

declare(strict_types=1);

namespace Dot\Tests\Fixture;

use Dot\Db\Db;

/** Acción con la Db inyectada por nombre de parámetro. */
final readonly class CountUsers
{
    public function __construct(private Db $db) {}

    /** @return array{users: int} */
    public function __invoke(): array { return ['users' => $this->db->table('users')->count()]; }
}
