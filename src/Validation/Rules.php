<?php

declare(strict_types=1);

namespace Dot\Validation;

/**
 * Reglas objeto para la lista de reglas. Uso: `$flow = Rules::transition('orders', $steps, 'status');` en el archivo,
 * `->expects(['status' => ['required', 'string', $flow]])` y, en el handler, `$flow->apply($db, $id, $to)`, que hace
 * el cambio atómico (409 si otra petición cambió el estado entre la validación y el UPDATE).
 */
final class Rules
{
    /**
     * @param array<mixed> $steps estado => list de estados siguientes; [] = final
     * @param string $column columna en la tabla ('status' como en Point; '' = el nombre del campo)
     * @param string $idField campo de la entrada con el id de la fila
     */
    public static function transition(
        string $table, array $steps, string $column = 'status', string $key = 'id', string $idField = 'id'): Transition
    {
        return new Transition($table, $steps, $column, $key, $idField);
    }
}
