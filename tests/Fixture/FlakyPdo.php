<?php

declare(strict_types=1);

namespace Dot\Tests\Fixture;

/** PDO que simula una conexión perdida en cada prepare(). */
final class FlakyPdo extends \PDO
{
    public int $calls = 0;

    public function __construct() { parent::__construct('sqlite::memory:'); }

    /** @param array<mixed> $options */
    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        $this->calls++;
        throw new \PDOException('SQLSTATE[HY000]: General error: 7 server closed the connection unexpectedly');
    }
}
