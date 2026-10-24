<?php

declare(strict_types=1);

namespace Dot\Tests\Fixture;

/** Acción inválida: rules() no devuelve un array. */
final class RulesNotArray
{
    public static function rules(): int { return 42; }

    public function __invoke(): null { return null; }
}
