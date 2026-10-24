<?php

declare(strict_types=1);

namespace Dot\Db;

/** Aplica database/migrations/NNN_nombre.sql en orden, cada una en su transacción, y las anota en dot_migrations. */
final readonly class Migrator
{
    public function __construct(private Db $db, private string $dir) {}

    /** @return list<string> archivos aún sin aplicar, en orden */
    public function pending(): array
    {
        $table = 'dot_migrations (name VARCHAR(255) PRIMARY KEY, ran_at VARCHAR(32) NOT NULL)';
        $this->db->exec("CREATE TABLE IF NOT EXISTS $table");
        $done = array_column($this->db->raw('SELECT name FROM dot_migrations'), 'name');
        $files = array_map(basename(...), glob("$this->dir/*.sql") ?: []);
        sort($files, SORT_NATURAL);
        foreach ($files as $f) {
            $valid = preg_match('~^\d+_\w+\.sql$~', $f) === 1;
            $valid || throw new \LogicException("migración $f: el nombre debe ser NNN_nombre.sql");
        }
        return array_values(array_filter($files, fn (string $f) => !in_array($f, $done, true)));
    }

    /**
     * En pgsql, un advisory lock serializa despliegues concurrentes; pending() se recalcula ya con el lock.
     *
     * @return list<string> las aplicadas ahora; un archivo roto lanza y no queda registrado
     */
    public function run(): array
    {
        $lock = $this->db->driver() === 'pgsql' ? "hashtext('dot:migrate')" : null;
        $lock === null || $this->db->raw("SELECT pg_advisory_lock($lock)");
        try {
            return $this->apply();
        } finally {
            $lock === null || $this->db->raw("SELECT pg_advisory_unlock($lock)");
        }
    }

    /** @return list<string> */
    private function apply(): array
    {
        $ran = [];
        foreach ($this->pending() as $file) {
            $sql = file_get_contents("$this->dir/$file");
            if ($sql === false) {
                throw new \RuntimeException("No se pudo leer la migración $file");
            }
            try {
                $this->db->transaction(function (Db $db) use ($file, $sql): void {
                    $db->exec($sql);
                    $db->table('dot_migrations')->insert(['name' => $file, 'ran_at' => date(DATE_ATOM)]);
                });
            } catch (\Throwable $e) {
                throw new \RuntimeException("$file: {$e->getMessage()}", previous: $e);
            }
            $ran[] = $file;
        }
        return $ran;
    }
}
