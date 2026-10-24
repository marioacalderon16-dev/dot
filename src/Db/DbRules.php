<?php

declare(strict_types=1);

namespace Dot\Db;

use Dot\Validation\Transition;

/**
 * Reglas que consultan la base: unique:tabla,columna[,param], exists:tabla,columna y transition (Rules).
 *
 * @phpstan-type Rule \Closure(mixed, list<mixed>, string, array<mixed>): ?string
 * @phpstan-type Compile \Closure(list<string>, list<string>): ?string
 */
final readonly class DbRules
{
    public const array ARITY = ['unique' => [2, 3], 'exists' => [2, 2], 'transition' => [1, 1]]; // [mín, máx]

    public function __construct(private Db $db) {}

    /** @return array<string, Rule> */
    public function rules(): array
    {
        return [
            'unique' => fn (mixed $v, array $a, string $f, array $d): ?string
                => $this->found($a, $f, $v, $d) ? 'El campo :field ya está en uso' : null,
            'exists' => fn (mixed $v, array $a, string $f): ?string
                => $this->found($a, $f, $v) ? null : 'El campo :field no existe',
            'transition' => function (mixed $v, array $a, string $f, array $d): ?string {
                $t = $a[0] ?? null;
                if (!$t instanceof Transition) {
                    throw new \LogicException('la regla transition se declara con Rules::transition()');
                }
                return $t->check($this->db, $v, $f, $d);
            },
        ];
    }

    /**
     * Comprobaciones al cargar el archivo: identificadores válidos y, en unique, la columna excluida
     * es un {param} de la ruta (en la entrada ganan los params: el cliente no puede cambiarla).
     *
     * @return array<string, Compile>
     */
    public function compile(): array
    {
        return ['unique' => $this->unique(...), 'exists' => self::idents(...)];
    }

    /**
     * @param list<string> $args
     * @param list<string> $params
     */
    private function unique(array $args, array $params): ?string
    {
        $except = $args[2] ?? null;
        if ($except !== null && !in_array($except, $params, true)) {
            $route = implode(', ', $params) ?: 'ninguno';
            return "unique: «{$except}» debe ser un {param} de la ruta (params: $route), "
                . 'p. ej. PATCH /users/{id} con unique:users,email,id';
        }
        return self::idents($args);
    }

    /** @param list<string> $args */
    private static function idents(array $args): ?string
    {
        $bad = array_filter($args, fn (string $a) => !Query::isIdent($a));
        return $bad === [] ? null : 'identificador inválido «' . implode(', ', $bad) . '»';
    }

    /**
     * @param array<mixed> $args tabla, columna y {param} cuyo valor en $data se excluye (la propia fila)
     * @param array<mixed> $data
     */
    private function found(array $args, string $field, mixed $value, array $data = []): bool
    {
        [$table, $col, $except] = [$args[0] ?? '', $args[1] ?? $field, $args[2] ?? null];
        $q = $this->db->table(is_string($table) ? $table : '')->where(is_string($col) ? $col : $field, $value);
        return (is_string($except) && isset($data[$except]) ? $q->where($except, '!=', $data[$except]) : $q)->exists();
    }
}
