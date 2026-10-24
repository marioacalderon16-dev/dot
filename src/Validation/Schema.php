<?php

declare(strict_types=1);

namespace Dot\Validation;

/** Reglas de un endpoint analizadas una sola vez, al cargar su archivo. */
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
     * @param array<string, array{int, int}> $known regla => [aridad mínima, máxima]
     */
    public static function parse(array $rules, array $known): self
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
            $fields[$name] = self::field($name, $spec, $known);
        }
        return new self($fields);
    }

    /** @return array<string, array<string, mixed>> */
    public function toArray(): array { return array_map(fn (Field $f) => $f->toArray(), $this->fields); }

    /** @param array<string, array{int, int}> $known */
    private static function field(string $name, mixed $spec, array $known): Field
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
                $checks[] = ['transition', [$rule]];
                continue;
            }
            if (!is_string($rule)) {
                throw new \LogicException($shape);
            }
            [$rule, $args] = self::split($rule);
            self::check($name, $rule, $args, $known, is_string($spec));
            match ($rule) {
                'required' => $required = true,
                'optional' => $required = false,
                'nullable' => $nullable = true,
                'trim' => $trim = true,
                'default' => [$hasDefault, $default] = [true, $args[0]],
                'string', 'integer', 'numeric', 'boolean', 'array' => $type = $rule,
                'each' => $each = self::field("$name.*", preg_replace('~^\((.*)\)$~s', '$1', $args[0]), $known),
                default => $checks[] = [$rule, $args],
            };
        }
        return new Field($name, $required, $nullable, $trim, $hasDefault, $default, $type, $checks, $each);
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
     * @param array<string, array{int, int}> $known
     */
    private static function check(string $field, string $rule, array $args, array $known, bool $inline): void
    {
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
