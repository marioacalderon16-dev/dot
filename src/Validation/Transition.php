<?php

declare(strict_types=1);

namespace Dot\Validation;

use Dot\Db\Db;
use Dot\Fail;

/** Máquina de estados de una columna: estado => estados a los que puede pasar ([] = final). Ver Rules. */
final readonly class Transition
{
    private const string IDENT = '~^[A-Za-z_]\w{0,62}(\.[A-Za-z_]\w{0,62})?$~';

    /** @var array<string, list<string>> */
    public array $steps;

    /** @param array<mixed> $steps */
    public function __construct(
        public string $table, array $steps, public string $column = 'status', public string $key = 'id',
        public string $idField = 'id',
    ) {
        $where = "Rules::transition('$table'" . ($column === '' ? '' : ", columna '$column'") . ')';
        foreach (array_filter([$table, $column, $key]) as $id) {
            preg_match(self::IDENT, $id) === 1 || throw new \LogicException("$where: nombre inválido «{$id}»");
        }
        $valid = [];
        foreach ($steps as $from => $to) {
            $list = is_string($from) && is_array($to) && array_is_list($to) ? array_filter($to, is_string(...)) : null;
            $missing = implode(', ', array_diff($list ?? [], array_keys($steps)));
            $why = match (true) {
                $list === null || $list !== $to => 'debe llevar una lista de estados (strings)',
                in_array($from, $list, true) => 'no puede pasar a sí mismo',
                $missing !== '' => "pasa a «{$missing}», que falta en el mapa como clave",
                default => null,
            };
            $why === null || throw new \LogicException("$where: el estado «{$from}» $why");
            $valid[(string) $from] = $list;
        }
        in_array([], $valid, true) || throw new \LogicException("$where: hace falta un estado final (lista vacía)");
        $this->steps = $valid;
    }

    /** @param array<mixed> $data null si se permite o si no hay fila con la que comparar */
    public function check(Db $db, mixed $value, string $field, array $data): ?string
    {
        $id = $data[$this->idField] ?? null;
        $row = is_scalar($id) ? $db->table($this->table)->where($this->key, $id)->first() : null;
        $from = $row[$this->column === '' ? $field : $this->column] ?? null;
        $allowed = is_string($from) ? $this->steps[$from] ?? [] : [];
        if (!is_string($from) || $from === $value || in_array($value, $allowed, true)) {
            return null; // sin fila, mismo estado o paso permitido
        }
        $to = is_scalar($value) ? (string) $value : get_debug_type($value);
        return $allowed === [] ? "'$from' es un estado final: no admite cambios."
            : "No se puede pasar de '$from' a '$to'. Permitidos: " . implode(', ', $allowed) . '.';
    }

    /**
     * Cambio atómico: UPDATE … WHERE clave = ? AND columna IN (estados que pueden pasar a $to, y el propio $to).
     * 422 si $to no es un estado, 404 si no hay fila y 409 si el estado ya no lo permite (otra petición ganó).
     *
     * @param array<string, mixed> $extra otras columnas a fijar en el mismo UPDATE
     * @return array<string, mixed> la fila actualizada
     */
    public function apply(Db $db, int|string $id, string $to, array $extra = []): array
    {
        [$col, $table] = [$this->column, $this->table];
        if ($col === '') {
            throw new \LogicException("Rules::transition('$table'): apply() necesita la columna (tercer argumento)");
        }
        if (array_key_exists($col, $extra) || array_key_exists($this->key, $extra)) {
            throw new \LogicException("apply() en $table: \$extra no puede llevar «{$col}» ni «{$this->key}»");
        }
        if (!isset($this->steps[$to])) {
            $states = implode(', ', array_keys($this->steps));
            throw Fail::invalid([$col => ["'$to' no es un estado; usa uno de: $states"]]);
        }
        $from = [...array_keys(array_filter($this->steps, fn (array $next) => in_array($to, $next, true))), $to];
        $rows = $db->table($table)->where($this->key, $id)->whereIn($col, $from);
        if ($rows->update([...$extra, $col => $to]) === 0) {
            $row = $db->table($table)->find($id, $this->key) ?? throw Fail::notFound();
            $current = $row[$col] ?? null;
            $now = is_scalar($current) ? (string) $current : get_debug_type($current);
            $message = "El estado cambió a '$now': no se puede pasar a '$to'.";
            throw Fail::conflict($message, ['current' => $current, 'to' => $to]);
        }
        return $db->table($table)->find($id, $this->key) ?? throw Fail::notFound();
    }
}
