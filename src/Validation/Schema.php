<?php

declare(strict_types=1);

namespace Dot\Validation;

/**
 * Reglas de un endpoint analizadas una sola vez, al cargar su archivo.
 *
 * @phpstan-type Known array<string, array{int, int}>
 * @phpstan-type Compile array<string, \Closure(list<string>, list<string>): ?string>
 */
final readonly class Schema
{
    private const string SPLIT = '~\|(?![^(]*\))~';

    /** reglas cuyo argumento no se separa por comas */
    private const array RAW = ['regex', 'each', 'default'];

    private const array EXAMPLES = [
        'min' => 'min:2',
        'max' => 'max:255',
        'between' => 'between:1,10',
        'in' => 'in:draft,published',
        'not_in' => 'not_in:admin,root',
        'regex' => 'regex:~^\d+$~',
        'default' => 'default:1',
        'each' => 'each:(string|max:20)',
    ];

    /** @param array<string, Field> $fields */
    public function __construct(public array $fields) {}

    /**
     * @param array<mixed> $rules campo => 'required|string|max:20' o ['required', 'regex:~^(a|b)$~']
     * @param Known $known regla => [aridad mínima, máxima]
     * @param Compile $compile regla => comprobación al cargar (args, {params} de la ruta): mensaje o null
     * @param list<string> $params
     */
    public static function parse(array $rules, array $known, array $compile = [], array $params = []): self
    {
        $fields = [];
        foreach ($rules as $name => $spec) {
            if (!is_string($name) || $name === '') {
                $example = "['name' => 'required|string']";
                throw new \LogicException("las claves deben ser nombres de campo: $example (llegó «{$name}»)");
            }
            if (str_starts_with($name, '_')) {
                throw new \LogicException("el campo «{$name}» no puede empezar por _: esas claves están reservadas");
            }
            $fields[$name] = self::field($name, $spec, [$known, $compile, $params]);
        }
        return new self($fields);
    }

    /** @return array<string, array<string, mixed>> */
    public function toArray(): array { return array_map(fn (Field $f) => $f->toArray(), $this->fields); }

    /** @param array{Known, Compile, list<string>} $ctx */
    private static function field(string $name, mixed $spec, array $ctx): Field
    {
        $list = is_string($spec) ? preg_split(self::SPLIT, $spec, flags: PREG_SPLIT_NO_EMPTY) : $spec;
        $shape = "las reglas de «{$name}» deben ser una cadena 'required|string' o una lista de cadenas";
        if (!is_array($list) || !array_is_list($list)) {
            throw new \LogicException($shape);
        }
        [$required, $nullable, $trim, $hasDefault] = [false, false, false, false];
        [$default, $type, $checks, $each] = [null, null, [], null];
        foreach ($list as $rule) {
            if ($rule instanceof Transition) {
                if (!isset($ctx[0]['transition'])) {
                    throw new \LogicException("Rules::transition() en «{$name}» necesita las reglas de DbRules");
                }
                $checks[] = ['transition', [$rule]];
                continue;
            }
            if (!is_string($rule)) {
                throw new \LogicException($shape);
            }
            [$rule, $args] = self::split($rule);
            self::check($name, $rule, $args, $ctx, is_string($spec));
            match ($rule) {
                'required' => $required = true,
                'optional' => $required = false,
                'nullable' => $nullable = true,
                'trim' => $trim = true,
                'default' => [$hasDefault, $default] = [true, $args[0]],
                'string', 'integer', 'numeric', 'boolean', 'array' => $type = $rule,
                'each' => $each = self::field("$name.*", self::unwrap($args[0], $name), $ctx),
                default => $checks[] = [$rule, $args],
            };
        }
        return new Field($name, $required, $nullable, $trim, $hasDefault, $default, $type, $checks, $each);
    }

    private static function unwrap(string $each, string $field): string
    {
        $inner = preg_replace('~^\((.*)\)$~s', '$1', $each);
        if ($inner === null) {
            $why = preg_last_error_msg();
            throw new \LogicException("each en el campo «{$field}»: no se pudo leer «{$each}» ($why)");
        }
        return $inner;
    }

    /** @return array{string, list<string>} nombre de la regla y sus argumentos */
    private static function split(string $rule): array
    {
        $colon = strpos($rule, ':');
        if ($colon === false) {
            return [$rule, []];
        }
        $name = substr($rule, 0, $colon);
        $arg = substr($rule, $colon + 1);
        return [$name, in_array($name, self::RAW, true) ? [$arg] : explode(',', $arg)];
    }

    /**
     * @param list<string> $args
     * @param array{Known, Compile, list<string>} $ctx
     */
    private static function check(string $field, string $rule, array $args, array $ctx, bool $inline): void
    {
        [$known, $compile, $params] = $ctx;
        $where = "en el campo «{$field}»";
        if ($rule === 'transition') {
            throw new \LogicException("transition $where se declara con Rules::transition(), no como texto");
        }
        if (!isset($known[$rule])) {
            throw new \LogicException("regla desconocida «{$rule}» $where" . self::suggest($rule, array_keys($known)));
        }
        [$min, $max] = $known[$rule];
        if (count($args) < $min || count($args) > $max) {
            throw new \LogicException(self::arity($rule, $min, $max) . " ($where)");
        }
        $error = isset($compile[$rule]) ? $compile[$rule]($args, $params) : null;
        if ($error !== null) {
            throw new \LogicException("$error ($where)");
        }
        if (in_array($rule, ['min', 'max', 'between'], true)) {
            if (!array_all($args, fn (string $a) => is_numeric($a))) {
                throw new \LogicException("$rule necesita números $where, p. ej. " . self::EXAMPLES[$rule]);
            }
            if ($rule === 'between' && $args[0] > $args[1]) {
                throw new \LogicException("between:{$args[0]},{$args[1]} $where: el mínimo es mayor que el máximo");
            }
        }
        if ($rule === 'regex' && @preg_match($args[0], '') === false) {
            $hint = $inline ? "; si contiene |, usa la forma lista: ['regex:~^(a|b)$~']" : '';
            throw new \LogicException("regex inválida «{$args[0]}» $where$hint");
        }
    }

    private static function arity(string $rule, int $min, int $max): string
    {
        if ($max === 0) {
            return "$rule no admite argumentos";
        }
        $count = ($max === PHP_INT_MAX ? 'al menos ' : '') . $min . ($min === 1 ? ' argumento' : ' argumentos');
        $example = self::EXAMPLES[$rule] ?? null;
        return "$rule necesita $count" . ($example === null ? '' : ", p. ej. $example");
    }

    /** @param list<string> $names */
    private static function suggest(string $rule, array $names): string
    {
        [$best, $distance] = [null, 3];
        foreach ($names as $name) {
            $d = levenshtein($rule, $name);
            if ($d < $distance) {
                [$best, $distance] = [$name, $d];
            }
        }
        return $best === null ? '' : "; ¿quisiste decir \"$best\"?";
    }
}
