<?php

declare(strict_types=1);

namespace Dot\Tests\Fixture;

use Dot\Db\Db;

/** Acción inválida: pide un parámetro que no es un servicio. */
final readonly class NeedsUnknown
{
    public function __construct(public Db $db, public string $mailer) {}

    public function __invoke(): null { return null; }
}
