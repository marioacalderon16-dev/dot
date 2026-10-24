<?php

declare(strict_types=1);

namespace Dot\Validation;

/** Traduce Schema y Field a JSON Schema (MCP inputSchema, OpenAPI). unique, exists y custom se omiten. */
final class JsonSchema
{
    /** regex con delimitador /, ~ o # y, como mucho, las flags u y D (las demás no existen en JSON Schema) */
    private const string REGEX = '%^([/~#])(.*)\1u?D?$%s';
    private const array FORMATS = ['email' => 'email', 'url' => 'uri', 'uuid' => 'uuid', 'date' => 'date'];
    private const array BOUNDS = ['string' => ['minLength', 'maxLength'], 'array' => ['minItems', 'maxItems'],
        'integer' => ['minimum', 'maximum'], 'number' => ['minimum', 'maximum']];

    /** @return array<string, mixed> */
    public static function field(Field $f): array
    {
        $format = array_find(array_column($f->checks, 0), fn (string $r) => isset(self::FORMATS[$r]));
        $type = ($f->type === 'numeric' ? 'number' : $f->type) ?? ($format === null ? null : 'string');
        [$min, $max] = self::BOUNDS[$type ?? ''] ?? [null, null];
        $value = fn (mixed $v) => ($type === 'integer' || $type === 'number') && is_numeric($v) ? $v + 0 : $v;
        $s = $type === null ? [] : ['type' => $f->nullable ? [$type, 'null'] : $type];
        $s += $format === null ? [] : ['format' => self::FORMATS[$format]];
        foreach ($f->checks as [$rule, $args]) {
            [$n, $b] = [array_map($value, $args), array_map(fn (mixed $a) => is_numeric($a) ? $a + 0 : 0, $args)];
            $s += match (true) {
                $rule === 'min' && $min !== null => [$min => $b[0]],
                $rule === 'max' && $max !== null => [$max => $b[0]],
                $rule === 'between' && $min !== null && $max !== null => [$min => $b[0], $max => $b[1] ?? null],
                $rule === 'in' => ['enum' => $f->nullable ? [...$n, null] : $n],
                $rule === 'regex' && is_string($args[0] ?? null) => preg_match(self::REGEX, $args[0], $m) === 1
                    ? ['pattern' => $m[2]] : [],
                $rule === 'transition' && ($t = $args[0] ?? null) instanceof Transition
                    => ['enum' => array_keys($t->steps)],
                default => [],
            };
        }
        $s += $f->each !== null && $type === 'array' ? ['items' => self::field($f->each)] : [];
        return $s + ($f->hasDefault ? ['default' => $value($f->default)] : []);
    }

    /**
     * @param list<string> $params {parámetros} de la ruta: obligatorios y string salvo que el Schema los defina
     * @param bool $idempotent añade idempotency_key opcional
     * @return array<string, mixed>
     */
    public static function object(?Schema $schema, array $params = [], bool $idempotent = false): array
    {
        $props = array_fill_keys($params, ['type' => 'string']);
        $required = $params;
        foreach ($schema->fields ?? [] as $name => $f) {
            $props[$name] = self::field($f);
            $f->required && $required[] = $name;
        }
        $idempotent && $props['idempotency_key'] = ['type' => 'string', 'minLength' => 1, 'maxLength' => 255];
        $out = ['type' => 'object', 'properties' => $props === [] ? new \stdClass() : $props];
        $out += $required === [] ? [] : ['required' => array_values(array_unique($required))];
        return $out + ['additionalProperties' => false];
    }
}
