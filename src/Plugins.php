<?php

declare(strict_types=1);

namespace Dot;

use Dot\Db\Db;
use Dot\Db\Migrator;

/**
 * Los plugins activos, en el orden de config/plugins.php, y la fusión por nombre de lo que aportan.
 *
 * @phpstan-import-type Stage from Kernel
 */
final readonly class Plugins
{
    private const string NAME = '~^[a-z][a-z0-9-]{0,31}$~';

    /** @var list<Plugin> */
    public array $list;

    /** @param mixed $list list<Plugin> con nombres únicos; otra forma lanza LogicException */
    public function __construct(mixed $list, string $from = 'la lista de plugins')
    {
        $names = $ok = [];
        foreach (is_array($list) && array_is_list($list) ? $list : throw self::shape($from) as $plugin) {
            $plugin instanceof Plugin || throw self::shape($from);
            $name = $plugin->name();
            if (preg_match(self::NAME, $name) !== 1 || in_array($name, ['app', 'core'], true)) {
                throw new \LogicException($plugin::class . ": nombre de plugin «{$name}» no válido"
                    . ' (minúsculas, cifras y guiones, hasta 32; app y core están reservados)');
            }
            isset($names[$name]) && throw new \LogicException("plugin «{$name}» repetido en $from");
            $names[$name] = true;
            $ok[] = $plugin;
        }
        $this->list = $ok;
    }

    /** config/plugins.php devuelve list<Plugin>; si no existe (o $file es null), no hay plugins */
    public static function load(?string $file): self
    {
        return new self($file !== null && is_file($file) ? require $file : [], $file ?? '');
    }

    /**
     * Fusiona por nombre; un nombre en dos orígenes lanza «$what «x»: origenA y origenB».
     *
     * @template V
     * @param array<string, array<string, V>> $bySource origen => (nombre => valor)
     * @return array<string, V>
     */
    public static function merge(string $what, array $bySource): array
    {
        $out = $from = [];
        foreach ($bySource as $source => $items) {
            foreach ($items as $name => $item) {
                isset($from[$name]) && throw new \LogicException("$what «{$name}»: {$from[$name]} y $source");
                $from[$name] = $source;
                $out[$name] = $item;
            }
        }
        return $out;
    }

    /**
     * @param 'endpoints'|'migrations' $kind
     * @return array<string, string> '' => el de la app, y nombre del plugin => el suyo
     */
    public function dirs(string $appDir, string $kind): array
    {
        $dirs = ['' => $appDir];
        foreach ($this->list as $p) {
            $dir = $kind === 'endpoints' ? $p->endpoints() : $p->migrations();
            if ($dir !== null && !is_dir($dir)) {
                throw new \LogicException("plugin {$p->name()}: $kind() devuelve $dir, que no es un directorio");
            }
            $dir === null || $dirs[$p->name()] = $dir;
        }
        return $dirs;
    }

    /** las migraciones de los plugins, en su orden, y luego las de la app */
    public function migrator(Db $db, string $appDir): Migrator
    {
        return new Migrator($db, $this->dirs($appDir, 'migrations'));
    }

    /**
     * Cada plugin recibe los del núcleo, los de los anteriores y los inyectados; no puede repetir los dos primeros.
     *
     * @param array<string, object> $core
     * @param array<string, object> $injected ganan a los de los plugins
     * @return array<string, object> solo los de los plugins
     */
    public function services(Env $env, array $core, array $injected, string $root): array
    {
        $all = ['núcleo' => $core];
        foreach ($this->list as $p) {
            $all[$p->name()] = $p->services($env, [...self::merge('servicio', $all), ...$injected], $root);
        }
        return array_diff_key(self::merge('servicio', $all), $core);
    }

    /**
     * @param array<string, object> $services
     * @return list<Stage>
     */
    public function stages(array $services): array
    {
        return array_merge(...array_map(fn (Plugin $p) => $p->stages($services), $this->list));
    }

    /** @return array<string, array<string, \Closure>> nombre del plugin => sus reglas */
    public function rules(): array
    {
        $rules = [];
        foreach ($this->list as $p) {
            $rules[$p->name()] = $p->rules();
        }
        return $rules;
    }

    /**
     * Los comandos integrados más los de cada plugin, validados con $type y fusionados por nombre.
     *
     * @template T of object
     * @param class-string<T> $type
     * @param array<string, T> $builtin
     * @param \Closure(T): string $name
     * @return array<string, T>
     */
    public function commands(string $type, array $builtin, \Closure $name): array
    {
        $all = ['núcleo' => $builtin];
        foreach ($this->list as $p) {
            $all[$p->name()] = [];
            foreach ($p->commands() as $c) {
                if (!$c instanceof $type) {
                    $what = get_debug_type($c);
                    throw new \LogicException("plugin {$p->name()}: commands() devuelve $what, que no es $type");
                }
                $n = $name($c);
                isset($all[$p->name()][$n]) && throw new \LogicException("comando «{$n}» repetido en {$p->name()}");
                $all[$p->name()][$n] = $c;
            }
        }
        return self::merge('comando', $all);
    }

    private static function shape(string $from): \LogicException
    {
        return new \LogicException("$from debe devolver una lista de plugins: return [new \\App\\MiPlugin()];");
    }
}
