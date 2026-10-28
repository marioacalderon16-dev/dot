<?php

declare(strict_types=1);

namespace Dot\Db;

/**
 * Aplica database/migrations/NNN_nombre.sql en orden, cada una en su transacción, y las anota en dot_migrations.
 * Primero las de los plugins, en su orden y anotadas con prefijo ("mail:001_x.sql"); luego las de la app.
 */
final readonly class Migrator
{
    /** @var array<string, string> origen => directorio, con la app ('') al final */
    private array $dirs;

    /** @param string|array<string, string> $dirs el de la app, o '' => app y nombre del plugin => el suyo */
    public function __construct(private Db $db, string|array $dirs)
    {
        $dirs = is_string($dirs) ? ['' => $dirs] : $dirs;
        $this->dirs = [...array_diff_key($dirs, ['' => 0]), ...array_intersect_key($dirs, ['' => 0])];
    }

    /** @return list<string> archivos aún sin aplicar, en orden */
    public function pending(): array
    {
        $table = 'dot_migrations (name VARCHAR(255) PRIMARY KEY, ran_at VARCHAR(32) NOT NULL)';
        $this->db->exec("CREATE TABLE IF NOT EXISTS $table");
        $done = array_column($this->db->raw('SELECT name FROM dot_migrations'), 'name');
        $all = [];
        foreach ($this->dirs as $origin => $dir) {
            $files = array_map(basename(...), glob("$dir/*.sql") ?: []);
            sort($files, SORT_NATURAL);
            foreach ($files as $f) {
                $valid = preg_match('~^\d+_\w+\.sql$~', $f) === 1;
                $valid || throw new \LogicException("migración $f: el nombre debe ser NNN_nombre.sql");
                $all[] = $origin === '' ? $f : "$origin:$f";
            }
        }
        return array_values(array_filter($all, fn (string $f) => !in_array($f, $done, true)));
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
            [$origin, $name] = str_contains($file, ':') ? explode(':', $file, 2) : ['', $file];
            $sql = file_get_contents("{$this->dirs[$origin]}/$name");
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
