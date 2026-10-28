<?php

declare(strict_types=1);

namespace Dot;

/**
 * Un plugin aporta servicios, stages, reglas, endpoints, migraciones y comandos; todo es opcional.
 * Se activa en config/plugins.php, que solo debe hacer `return [new MiPlugin()];`: se carga una vez por arranque
 * (y por proceso de CLI). Servicios y stages no guardan estado por petición (modo worker).
 *
 * @phpstan-import-type Stage from Kernel
 */
abstract class Plugin
{
    /** cumple ~^[a-z][a-z0-9-]{0,31}$~; 'app' y 'core' están reservados */
    abstract public function name(): string;

    /**
     * Los inyectados en Kernel::boot(services: …) ganan a los del plugin: si ya viene uno, no hace falta crearlo.
     *
     * @param array<string, object> $services los del núcleo, los de los plugins anteriores y los inyectados
     * @param string $root raíz del proyecto
     * @return array<string, object> nombres nuevos: repetir uno del núcleo o de otro plugin es un error
     */
    public function services(Env $env, array $services, string $root): array { return []; }

    /**
     * @param array<string, object> $services todos, ya fusionados
     * @return list<Stage> se ejecutan tras auth y antes de Idempotency
     */
    public function stages(array $services): array { return []; }

    /** @return array<string, \Closure> reglas de validación: fn ($valor, $args, $campo, $datos): ?string */
    public function rules(): array { return []; }

    /** directorio absoluto con endpoints (como endpoints/ de la app), o null */
    public function endpoints(): ?string { return null; }

    /** directorio absoluto con migraciones NNN_nombre.sql, o null */
    public function migrations(): ?string { return null; }

    /** @return list<object> comandos de la CLI (Dot\Cli\Command); la CLI los valida */
    public function commands(): array { return []; }
}
