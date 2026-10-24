<?php

declare(strict_types=1);

namespace Dot\Validation;

use Dot\Endpoint;
use Dot\Fail;
use Dot\Http\Request;
use Dot\Http\Response;

/**
 * Analiza reglas en Schemas y valida la entrada. Como etapa del kernel va justo antes del handler
 * y deja los datos validados en el atributo `dot.input`.
 *
 * @phpstan-type Rule \Closure(mixed $value, list<mixed> $args, string $field, array<mixed> $data): ?string
 */
final readonly class Validator
{
    /** regla => [aridad mínima, máxima] */
    public const array RULES = [
        'required' => [0, 0],
        'nullable' => [0, 0],
        'optional' => [0, 0],
        'trim' => [0, 0],
        'confirmed' => [0, 0],
        'string' => [0, 0],
        'integer' => [0, 0],
        'numeric' => [0, 0],
        'boolean' => [0, 0],
        'array' => [0, 0],
        'email' => [0, 0],
        'url' => [0, 0],
        'uuid' => [0, 0],
        'date' => [0, 0],
        'min' => [1, 1],
        'max' => [1, 1],
        'between' => [2, 2],
        'in' => [1, PHP_INT_MAX],
        'not_in' => [1, PHP_INT_MAX],
        'regex' => [1, 1],
        'default' => [1, 1],
        'each' => [1, 1],
    ];

    private const string UUID = '~^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$~i';

    private const array MESSAGES = [
        'required' => 'El campo :field es obligatorio',
        'string' => 'El campo :field debe ser texto',
        'integer' => 'El campo :field debe ser un número entero',
        'numeric' => 'El campo :field debe ser un número',
        'boolean' => 'El campo :field debe ser verdadero o falso',
        'array' => 'El campo :field debe ser una lista',
        'email' => 'El campo :field debe ser un email válido',
        'url' => 'El campo :field debe ser una URL válida',
        'uuid' => 'El campo :field debe ser un UUID válido',
        'date' => 'El campo :field debe ser una fecha válida (AAAA-MM-DD o ISO 8601)',
        'min.string' => 'El campo :field debe tener al menos :min caracteres',
        'min.numeric' => 'El campo :field debe ser al menos :min',
        'min.array' => 'El campo :field debe tener al menos :min elementos',
        'max.string' => 'El campo :field debe tener como máximo :max caracteres',
        'max.numeric' => 'El campo :field no puede ser mayor que :max',
        'max.array' => 'El campo :field debe tener como máximo :max elementos',
        'between.string' => 'El campo :field debe tener entre :min y :max caracteres',
        'between.numeric' => 'El campo :field debe estar entre :min y :max',
        'between.array' => 'El campo :field debe tener entre :min y :max elementos',
        'in' => 'El campo :field debe ser uno de: :values',
        'not_in' => 'El campo :field no puede ser: :values',
        'regex' => 'El campo :field no tiene el formato correcto',
        'confirmed' => 'La confirmación del campo :field no coincide',
    ];

    /**
     * @param array<string, Rule> $custom reglas extra: devuelven el mensaje de error o null
     * @param array<string, array{int, int}> $arity aridad [mín, máx] de las custom; sin entrada no hay límite
     */
    public function __construct(private array $custom = [], private array $arity = [])
    {
        foreach (array_keys($custom) as $name) {
            if (isset(self::RULES[$name])) {
                throw new \LogicException("la regla custom «{$name}» choca con una predefinida: elige otro nombre");
            }
        }
    }

    /** @param array<mixed> $rules campo => 'required|string|max:20' o lista de reglas */
    public function schema(array $rules): Schema
    {
        $custom = array_map(fn () => [0, PHP_INT_MAX], $this->custom);
        return Schema::parse($rules, [...self::RULES, ...$custom, ...array_intersect_key($this->arity, $custom)]);
    }

    /**
     * @param array<mixed> $input
     * @return array{array<string, mixed>, array<string, list<string>>} datos (solo los campos declarados) y errores
     */
    public function validate(Schema $schema, array $input): array
    {
        $data = $errors = [];
        foreach ($schema->fields as $name => $field) {
            $present = array_key_exists($name, $input);
            [$keep, $value] = $this->field($field, $name, $input[$name] ?? null, $present, $input, $errors);
            if ($keep) {
                $data[$name] = $value;
            }
        }
        return [$data, $errors];
    }

    /** @param \Closure(Request): Response $next */
    public function __invoke(Request $request, Endpoint $endpoint, \Closure $next): Response
    {
        $input = $request->input();
        if ($endpoint->schema === null) {
            $public = fn (int|string $k) => !is_string($k) || !str_starts_with($k, '_');
            return $next($request->withAttribute('dot.input', array_filter($input, $public, ARRAY_FILTER_USE_KEY)));
        }
        [$data, $errors] = $this->validate($endpoint->schema, $input);
        if ($errors !== []) {
            throw Fail::invalid($errors);
        }
        return $next($request->withAttribute('dot.input', $data));
    }

    /**
     * @param array<mixed> $input
     * @param array<string, list<string>> $errors
     * @return array{bool, mixed} si el campo va en la salida y su valor
     */
    private function field(Field $f, string $key, mixed $value, bool $present, array $input, array &$errors): array
    {
        if ($f->trim && is_string($value)) {
            $value = trim($value);
        }
        if ($f->hasDefault && (!$present || $value === '' || $value === [])) {
            [$value, $present] = [$f->default, true];
        }
        if (!$present || $value === null || $value === '' || $value === []) {
            if ($f->required) {
                $errors[$key][] = self::message('required', $key);
                return [false, null];
            }
            return [$present && $f->nullable && ($value === null || $value === ''), null];
        }
        if ($f->type !== null) {
            [$ok, $value] = self::cast($f->type, $value);
            if (!$ok) {
                $errors[$key][] = self::message($f->type, $key);
                return [false, null];
            }
        }
        if ($f->each !== null && is_array($value)) {
            foreach ($value as $i => $item) {
                $value[$i] = $this->field($f->each, "$key.$i", $item, true, $input, $errors)[1];
            }
        }
        foreach ($f->checks as [$rule, $args]) {
            $error = isset($this->custom[$rule])
                ? $this->custom[$rule]($value, $args, $key, $input)
                : self::check($rule, array_values(array_filter($args, is_string(...))), $value, $key, $input);
            if ($error !== null) {
                $errors[$key][] = strtr($error, [':field' => $key]);
            }
        }
        return [true, $value];
    }

    /**
     * Convierte los strings (de query o JSON) al tipo y dice si el valor lo cumple.
     *
     * @param 'string'|'integer'|'numeric'|'boolean'|'array' $type
     * @return array{bool, mixed}
     */
    private static function cast(string $type, mixed $value): array
    {
        return match ($type) {
            'string' => [is_string($value), $value],
            'array' => [is_array($value), $value],
            'integer' => is_string($value) && preg_match('~^-?\d+$~', $value) === 1
                ? [true, (int) $value]
                : [is_int($value), $value],
            'numeric' => is_string($value) && is_numeric($value)
                ? [true, $value + 0]
                : [is_int($value) || is_float($value), $value],
            'boolean' => match ($value) {
                true, 1, '1', 'true' => [true, true],
                false, 0, '0', 'false' => [true, false],
                default => [false, $value],
            },
        };
    }

    /**
     * @param list<string> $args
     * @param array<mixed> $input
     */
    private static function check(string $rule, array $args, mixed $value, string $field, array $input): ?string
    {
        $size = match (true) {
            is_array($value) => count($value),
            is_int($value), is_float($value) => $value,
            is_string($value) => mb_strlen($value),
            default => null,
        };
        $comparable = is_int($value) || is_float($value) ? (string) $value : $value;
        $ok = match ($rule) {
            'email' => is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
            'url' => is_string($value) && filter_var($value, FILTER_VALIDATE_URL) !== false,
            'uuid' => is_string($value) && preg_match(self::UUID, $value) === 1,
            'date' => is_string($value) && self::date($value),
            'min' => $size !== null && $size >= (float) $args[0],
            'max' => $size !== null && $size <= (float) $args[0],
            'between' => $size !== null && $size >= (float) $args[0] && $size <= (float) $args[1],
            'in' => in_array($comparable, $args, true),
            'not_in' => !in_array($comparable, $args, true),
            'regex' => is_string($value) && preg_match($args[0], $value) === 1,
            'confirmed' => ($input["{$field}_confirmation"] ?? null) === $value,
            default => throw new \LogicException("la regla «{$rule}» no está implementada"),
        };
        if ($ok) {
            return null;
        }
        $kind = is_array($value) ? 'array' : (is_int($value) || is_float($value) ? 'numeric' : 'string');
        $key = in_array($rule, ['min', 'max', 'between'], true) ? "$rule.$kind" : $rule;
        $replace = [
            ':min' => $args[0] ?? '',
            ':max' => $args[$rule === 'max' ? 0 : 1] ?? '',
            ':values' => implode(', ', $args),
        ];
        return self::message($key, $field, $replace);
    }

    /** @param array<string, string> $replace */
    private static function message(string $key, string $field, array $replace = []): string
    {
        return strtr(self::MESSAGES[$key] ?? 'El campo :field no es válido', [':field' => $field, ...$replace]);
    }

    private static function date(string $value): bool
    {
        if (preg_match('~^\d{4}-\d\d-\d\d(T|$)~', $value) !== 1) {
            return false;
        }
        $valid = fn (string $format) => \DateTimeImmutable::createFromFormat($format, $value) !== false
            && \DateTimeImmutable::getLastErrors() === false;
        return array_any(['!Y-m-d', DATE_ATOM], $valid);
    }
}
