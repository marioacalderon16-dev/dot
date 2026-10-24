<?php

declare(strict_types=1);

namespace Dot\Validation;

/** Reglas objeto para la lista de reglas: ['status' => ['required', 'string', Rules::transition(...)]]. */
final class Rules
{
    /**
     * @param array<mixed> $steps estado => list de estados siguientes; [] = final
     * @param string $column columna en la tabla ('' = el nombre del campo)
     * @param string $idField campo de la entrada con el id de la fila
     */
    public static function transition(
        string $table, array $steps, string $column = '', string $key = 'id', string $idField = 'id'): Transition
    {
        return new Transition($table, $steps, $column, $key, $idField);
    }
}
