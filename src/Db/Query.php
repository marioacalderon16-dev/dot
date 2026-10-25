<?php

declare(strict_types=1);

namespace Dot\Db;

use Dot\Fail;

/**
 * Consulta inmutable sobre una tabla: identificadores validados y citados, operadores en lista blanca
 * y todos los valores como bindings posicionales.
 *
 * @phpstan-import-type Row from Db
 */
final readonly class Query
{
    private const string IDENT = '~^[A-Za-z_][A-Za-z0-9_]{0,62}(\.[A-Za-z_][A-Za-z0-9_]{0,62})?$~';
    private const array OPS = ['=', '!=', '<>', '<', '<=', '>', '>=', 'like', 'not like', 'ilike'];

    private string $from;

    /**
     * @internal se crea con Db::table(); el resto del estado lo cambian los métodos fluidos
     * @param list<string> $wheres
     * @param list<mixed> $bindings
     * @param list<string> $orders
     */
    public function __construct(
        private Db $db,
        private string $table,
        private array $wheres = [],
        private array $bindings = [],
        private array $orders = [],
        private ?int $limit = null,
        private ?int $offset = null,
    ) {
        $this->from = $this->id($table, 'table');
    }

    /** @param string|array<string, mixed> $col columna o mapa columna => valor (todos con =) */
    #[\NoDiscard] public function where(string|array $col, mixed $opOrVal = null, mixed $val = null): self
    {
        if (is_array($col)) {
            $q = $this;
            foreach ($col as $c => $v) {
                $q = $q->where($c, $v);
            }
            return $q;
        }
        [$op, $val] = func_num_args() < 3 ? ['=', $opOrVal] : [is_string($opOrVal) ? $opOrVal : '', $val];
        $op = strtolower($op);
        $ops = $this->db->driver() === 'pgsql' ? self::OPS : array_diff(self::OPS, ['ilike']);
        if (!in_array($op, $ops, true)) {
            $valid = implode(', ', $ops);
            throw new \LogicException("$this->table->where($col): operador «{$op}» no permitido; usa uno de: $valid");
        }
        if ($val === null && in_array($op, ['=', '!=', '<>'], true)) {
            return $this->whereNull($col, $op !== '=');
        }
        return $this->clause($this->id($col, 'where') . ' ' . strtoupper($op) . ' ?', [$val]);
    }

    /** @param list<mixed> $values vacío → ninguna fila */
    #[\NoDiscard] public function whereIn(string $col, array $values): self
    {
        $marks = implode(', ', array_fill(0, count($values), '?'));
        $sql = $values === [] ? '1 = 0' : $this->id($col, 'whereIn') . " IN ($marks)";
        return $this->clause($sql, $values);
    }

    #[\NoDiscard] public function whereNull(string $col, bool $not = false): self
    {
        return $this->clause($this->id($col, 'whereNull') . ($not ? ' IS NOT NULL' : ' IS NULL'), []);
    }

    /** @param string $dir asc o desc, sin distinguir mayúsculas */
    #[\NoDiscard] public function orderBy(string $col, string $dir = 'asc'): self
    {
        $upper = strtoupper($dir);
        if ($upper !== 'ASC' && $upper !== 'DESC') {
            throw new \LogicException("$this->table->orderBy($col): dirección «{$dir}», usa asc o desc");
        }
        return clone($this, ['orders' => [...$this->orders, $this->id($col, 'orderBy') . " $upper"]]);
    }

    #[\NoDiscard] public function limit(int $n): self { return clone($this, ['limit' => $this->natural($n, 'limit')]); }

    #[\NoDiscard] public function offset(int $n): self
    {
        return clone($this, ['offset' => $this->natural($n, 'offset')]);
    }

    /** Identificador válido para Query: col o tabla.col. */
    public static function isIdent(string $name): bool { return preg_match(self::IDENT, $name) === 1; }

    /** @return list<Row> $cols: `*`, `col`, `tabla.col` o `col AS alias`, separadas por comas */
    public function get(string $cols = '*'): array
    {
        $sql = 'SELECT ' . $this->cols($cols, 'get') . " FROM $this->from" . $this->filter();
        $sql .= $this->orders === [] ? '' : ' ORDER BY ' . implode(', ', $this->orders);
        $limit = $this->limit ?? ($this->offset === null ? null : ($this->db->driver() === 'pgsql' ? 'ALL' : -1));
        $sql .= ($limit === null ? '' : " LIMIT $limit") . ($this->offset === null ? '' : " OFFSET $this->offset");
        return $this->db->raw($sql, $this->bindings);
    }

    /** @return Row|null */
    public function first(string $cols = '*'): ?array { return $this->limit(1)->get($cols)[0] ?? null; }

    /** @return Row|null */
    public function find(int|string $id, string $key = 'id'): ?array { return $this->where($key, $id)->first(); }

    public function value(string $col): mixed { return array_values($this->first($col) ?? [])[0] ?? null; }

    public function count(): int
    {
        $n = $this->db->rawFirst("SELECT COUNT(*) AS n FROM $this->from" . $this->filter(), $this->bindings)['n'] ?? 0;
        return is_numeric($n) ? (int) $n : 0;
    }

    public function exists(): bool
    {
        $sql = "SELECT 1 FROM $this->from" . $this->filter() . ' LIMIT 1';
        return $this->db->rawFirst($sql, $this->bindings) !== null;
    }

    /** @return array{data: list<Row>, page: int, per_page: int, total: int} per en [1, $max]; $cols como get() */
    public function paginate(int $page, int $per = 20, int $max = 100, string $cols = '*'): array
    {
        [$page, $per] = [max(1, $page), min(max(1, $per), max(1, $max))];
        $data = $this->limit($per)->offset(($page - 1) * $per)->get($cols);
        return ['data' => $data, 'page' => $page, 'per_page' => $per, 'total' => $this->count()];
    }

    /** @param array<mixed> $row columna => valor; una clave inválida (viene del cliente) da 400 */
    public function insert(array $row): int { return $this->db->run(...$this->insertSql($row))->rowCount(); }

    /**
     * @param array<mixed> $row columna => valor
     * @return Row
     */
    public function insertReturning(array $row, string $cols = '*'): array
    {
        [$sql, $bindings] = $this->insertSql($row);
        return $this->db->rawFirst("$sql RETURNING " . $this->cols($cols, 'insertReturning'), $bindings) ?? [];
    }

    /** @param array<mixed> $set columna => valor */
    public function update(array $set): int
    {
        if ($this->wheres === []) {
            throw new \LogicException("update() sin where en $this->table: usa updateAll()");
        }
        return $this->updateAll($set);
    }

    /** @param array<mixed> $set columna => valor */
    public function updateAll(array $set): int
    {
        if ($set === []) {
            throw new \LogicException("$this->table->update(): sin columnas");
        }
        $sql = implode(', ', array_map(fn (int|string $c) => self::field($c) . ' = ?', array_keys($set)));
        $bindings = [...array_values($set), ...$this->bindings];
        return $this->db->run("UPDATE $this->from SET $sql" . $this->filter(), $bindings)->rowCount();
    }

    public function delete(): int
    {
        if ($this->wheres === []) {
            throw new \LogicException("delete() sin where en $this->table: usa deleteAll()");
        }
        return $this->deleteAll();
    }

    public function deleteAll(): int
    {
        return $this->db->run("DELETE FROM $this->from" . $this->filter(), $this->bindings)->rowCount();
    }

    /**
     * @param array<mixed> $row
     * @return array{string, list<mixed>}
     */
    private function insertSql(array $row): array
    {
        if ($row === []) {
            return ["INSERT INTO $this->from DEFAULT VALUES", []];
        }
        $cols = implode(', ', array_map(self::field(...), array_keys($row)));
        $marks = implode(', ', array_fill(0, count($row), '?'));
        return ["INSERT INTO $this->from ($cols) VALUES ($marks)", array_values($row)];
    }

    /** @param list<mixed> $bindings */
    private function clause(string $sql, array $bindings): self
    {
        return clone($this, ['wheres' => [...$this->wheres, $sql], 'bindings' => [...$this->bindings, ...$bindings]]);
    }

    private function filter(): string
    {
        return $this->wheres === [] ? '' : ' WHERE ' . implode(' AND ', $this->wheres);
    }

    private function cols(string $cols, string $method): string
    {
        $one = function (string $c) use ($method): string {
            if ($c === '*') {
                return '*';
            }
            $parts = preg_split('~\s+as\s+~i', $c, 2) ?: [$c];
            return implode(' AS ', array_map(fn (string $p) => $this->id($p, $method), $parts));
        };
        return implode(', ', array_map($one, array_map(trim(...), explode(',', $cols))));
    }

    private function natural(int $n, string $method): int
    {
        if ($n < 0) {
            throw new \LogicException("$this->table->$method($n): no puede ser negativo");
        }
        return $n;
    }

    /** Identificador escrito por el desarrollador: uno inválido es un bug (LogicException). */
    private function id(string $name, string $method): string
    {
        $hint = 'usa col o tabla.col; para expresiones usa $db->raw()';
        $where = $method === 'table' ? 'db' : $this->table;
        return self::quote($name)
            ?? throw new \LogicException("$where->$method(): identificador inválido «{$name}»; $hint");
    }

    /** Clave de datos (puede venir del cliente si no hay expects): una inválida es un 400. */
    private static function field(int|string $name): string
    {
        return self::quote($name) ?? throw Fail::badRequest("campo «{$name}» no válido");
    }

    private static function quote(int|string $name): ?string
    {
        $valid = is_string($name) && self::isIdent($name);
        return $valid ? '"' . str_replace('.', '"."', $name) . '"' : null;
    }
}
