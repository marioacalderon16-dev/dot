<?php

declare(strict_types=1);

namespace Dot\Db;

use Dot\Fail;
use Dot\Validation\Transition;

/**
 * PDO perezoso (pgsql o sqlite). Conexión → 503 (causa en previous, visible en debug), UNIQUE/FK → 409,
 * NOT NULL/CHECK → 422; si se pierde la conexión fuera de una transacción, reintenta una vez.
 *
 * @phpstan-type Row array<string, mixed>
 * @phpstan-type Rule \Closure(mixed, list<mixed>, string, array<mixed>): ?string
 */
final class Db
{
    public const array ARITY = ['unique' => [2, 3], 'exists' => [2, 2], 'transition' => [1, 1]]; // [mín, máx]
    private const string NOT_SCALAR = 'binding %d no escalar (%s): usa json_encode() para guardarlo como texto';

    private ?\PDO $pdo = null;
    private int $depth = 0;

    public function __construct(
        private readonly string $dsn,
        private readonly ?string $user = null,
        #[\SensitiveParameter] private readonly ?string $pass = null,
        private readonly string $cause = 'DATABASE_URL no definida',
    ) {}

    /** postgres://u:p@host:5432/db?sslmode=require o sqlite:ruta (relativa a $root); los errores saltan al usarla */
    public static function fromUrl(?string $url, string $root = '.'): self
    {
        if ($url === null || $url === '') {
            return new self('');
        }
        if (str_starts_with($url, 'sqlite:')) {
            $path = substr($url, 7);
            return new self('sqlite:' . ($path === ':memory:' || str_starts_with($path, '/') ? $path : "$root/$path"));
        }
        $scheme = strstr($url, '://', true) ?: '';
        if (!in_array($scheme, ['postgres', 'postgresql', 'pgsql'], true)) {
            return new self('', cause: "DATABASE_URL con esquema no soportado «{$scheme}»: usa postgres:// o sqlite:");
        }
        $p = parse_url($url);
        if (!is_array($p) || !isset($p['host'])) {
            return new self('', cause: 'falta host en DATABASE_URL');
        }
        $db = rawurldecode(ltrim($p['path'] ?? '', '/'));
        $query = isset($p['query']) ? ';' . str_replace('&', ';', $p['query']) : '';
        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s%s', $p['host'], $p['port'] ?? 5432, $db, $query);
        $decode = fn (?string $s): ?string => $s === null ? null : rawurldecode($s);
        return new self($dsn, $decode($p['user'] ?? null), $decode($p['pass'] ?? null));
    }

    public static function memory(): self { return new self('sqlite::memory:'); }

    public function table(string $table): Query { return new Query($this, $table); }

    /** @return 'pgsql'|'sqlite' */
    public function driver(): string { return str_starts_with($this->dsn, 'pgsql:') ? 'pgsql' : 'sqlite'; }

    /** @return array{driver: string, host: string} nunca usuario ni clave */
    public function __debugInfo(): array { return ['driver' => $this->driver(), 'host' => $this->host()]; }

    /**
     * @param list<mixed> $bindings
     * @return list<Row>
     */
    public function raw(string $sql, array $bindings = []): array
    {
        /** @var list<Row> el PDO usa FETCH_ASSOC */
        $rows = $this->run($sql, $bindings)->fetchAll();
        return $rows;
    }

    /**
     * @param list<mixed> $b
     * @return Row|null
     */
    public function rawFirst(string $sql, array $b = []): ?array { return $this->raw($sql, $b)[0] ?? null; }

    /** Varias sentencias sin bindings (migraciones). */
    public function exec(string $sql): int { return $this->guard(fn (\PDO $pdo): int => $pdo->exec($sql) ?: 0); }

    /**
     * Transacción (anidada con savepoints): rollback ante cualquier Throwable, que se relanza.
     * @template T
     * @param \Closure(self): T $fn
     * @return T
     */
    public function transaction(\Closure $fn): mixed
    {
        $point = "dot_sp$this->depth";
        $this->guard(fn (\PDO $p) => $this->depth === 0 ? $p->beginTransaction() : $p->exec("SAVEPOINT $point"));
        $pdo = $this->pdo;
        $this->depth++;
        try {
            $result = $fn($this);
            $this->guard(fn (\PDO $p) => $this->depth === 1 ? $p->commit() : $p->exec("RELEASE SAVEPOINT $point"));
            return $result;
        } catch (\Throwable $e) {
            $alive = $pdo !== null && $this->pdo === $pdo && $pdo->inTransaction();
            try {
                $alive && ($this->depth === 1 ? $pdo->rollBack() : $pdo->exec("ROLLBACK TO SAVEPOINT $point"));
            } catch (\PDOException) {
            }
            throw $e;
        } finally {
            $this->depth--;
        }
    }

    /** Entre peticiones (workers): deshace una transacción abandonada sin conectar si no hay PDO. */
    public function reset(): void
    {
        try {
            $this->pdo?->inTransaction() && $this->pdo->rollBack();
        } catch (\PDOException) {
            $this->pdo = null;
        }
        $this->depth = 0;
    }

    /**
     * @internal lo usan Query y las reglas
     * @param list<mixed> $bindings
     */
    public function run(string $sql, array $bindings = []): \PDOStatement
    {
        return $this->guard(function (\PDO $pdo) use ($sql, $bindings): \PDOStatement {
            $stmt = $pdo->prepare($sql);
            foreach ($bindings as $i => $value) {
                is_scalar($value) || $value === null
                    || throw new \LogicException(sprintf(self::NOT_SCALAR, $i, get_debug_type($value)));
                $type = is_int($value) ? \PDO::PARAM_INT : (is_bool($value) ? \PDO::PARAM_BOOL : \PDO::PARAM_STR);
                $stmt->bindValue($i + 1, $value, $value === null ? \PDO::PARAM_NULL : $type);
            }
            $stmt->execute();
            return $stmt;
        });
    }

    /** @return array<string, Rule> unique:tabla,columna[,colExcept], exists:tabla,columna y transition (Rules) */
    public function rules(): array
    {
        return [
            'unique' => fn (mixed $v, array $a, string $f, array $d): ?string
                => $this->found($a, $f, $v, $d) ? 'El campo :field ya está en uso' : null,
            'exists' => fn (mixed $v, array $a, string $f): ?string
                => $this->found($a, $f, $v) ? null : 'El campo :field no existe',
            'transition' => fn (mixed $v, array $a, string $f, array $d): ?string
                => ($t = $a[0] ?? null) instanceof Transition ? $t->check($this, $v, $f, $d) : null,
        ];
    }

    /**
     * @param array<mixed> $args tabla, columna y columna cuyo valor en $data se excluye (la propia fila)
     * @param array<mixed> $data
     */
    private function found(array $args, string $field, mixed $value, array $data = []): bool
    {
        [$table, $col, $except] = [$args[0] ?? '', $args[1] ?? $field, $args[2] ?? null];
        $q = $this->table(is_string($table) ? $table : '')->where(is_string($col) ? $col : $field, $value);
        return (is_string($except) && isset($data[$except]) ? $q->where($except, '!=', $data[$except]) : $q)->exists();
    }

    /**
     * Dos intentos si se pierde la conexión fuera de transacción; traduce el resto de errores.
     * @template R
     * @param \Closure(\PDO): R $op
     * @return R
     */
    private function guard(\Closure $op): mixed
    {
        for ($try = 0; ; $try++) {
            try {
                return $op($this->pdo());
            } catch (\PDOException $e) {
                if (!self::lost($e)) {
                    throw $this->translate($e);
                }
                $this->pdo = null;
                $this->depth + $try > 0 && throw self::unavailable('conexión perdida: SQLSTATE ' . self::state($e));
            }
        }
    }

    private function pdo(): \PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }
        if ($this->dsn === '') {
            error_log("Dot\\Db: $this->cause");
            throw self::unavailable($this->cause);
        }
        $options = [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC];
        $options += [\PDO::ATTR_STRINGIFY_FETCHES => false];
        $this->driver() === 'pgsql' && $options[\PDO::ATTR_EMULATE_PREPARES] = false;
        try {
            $pdo = new \PDO($this->dsn, $this->user, $this->pass, $options);
            if ($this->driver() === 'sqlite') {
                $pdo->exec('PRAGMA foreign_keys = ON; PRAGMA busy_timeout = 5000');
                $this->dsn !== 'sqlite::memory:' && $pdo->exec('PRAGMA journal_mode = WAL');
            }
        } catch (\PDOException $e) {
            $cause = sprintf('no se pudo conectar (SQLSTATE %s, host %s)', self::state($e), $this->host());
            error_log("Dot\\Db: $cause");
            throw self::unavailable($cause);
        }
        return $this->pdo = $pdo;
    }

    private function host(): string
    {
        return preg_match('~host=([^;]+)~', $this->dsn, $m) === 1 ? $m[1] : $this->driver();
    }

    private function translate(\PDOException $e): \Throwable
    {
        [$state, $pg, $msg] = [self::state($e), $this->driver() === 'pgsql', $e->getMessage()];
        $sqlite = fn (string $re): bool => $state === '23000' && preg_match($re, $msg) === 1;
        if ($pg ? in_array($state, ['23505', '23503'], true) : $sqlite('~UNIQUE|FOREIGN KEY~')) {
            return Fail::conflict('Conflict');
        }
        if ($pg ? in_array($state, ['23502', '23514'], true) : $sqlite('~NOT NULL|CHECK constraint~')) {
            return new Fail(422, 'invalid', 'Unprocessable Content');
        }
        return $e;
    }

    private static function lost(\PDOException $e): bool
    {
        $state = self::state($e);
        return str_starts_with($state, '08') || in_array($state, ['57P01', '57P02', '57P03'], true)
            || str_contains($e->getMessage(), 'server closed the connection');
    }

    private static function state(\PDOException $e): string
    {
        return is_string($state = $e->errorInfo[0] ?? null) ? $state : (string) $e->getCode();
    }

    private static function unavailable(string $cause): Fail
    {
        return new Fail(503, 'database_unavailable', 'Database unavailable', previous: new \RuntimeException($cause));
    }
}
