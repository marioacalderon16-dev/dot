<?php

declare(strict_types=1);

use Dot\Cli\Testing\T;
use Dot\Validation\Validator;

$v = new Validator();
$msg = fn (array $rules): string => T::throws(LogicException::class, fn () => $v->schema($rules))->getMessage();

return [
    'cadena con | y lista dan lo mismo' => fn () => T::same(
        $v->schema(['name' => 'required|string|max:20'])->toArray(),
        $v->schema(['name' => ['required', 'string', 'max:20']])->toArray(),
    ),
    'each con paréntesis' => function () use ($v): void {
        $f = $v->schema(['tags' => 'array|each:(string|max:20)'])->fields['tags'];
        T::same(['tags.*', 'string', [['max', ['20']]]], [$f->each?->name, $f->each?->type, $f->each?->checks]);
    },
    'regex con | en forma lista' => fn () => T::same([['regex', ['~^(a|b)$~']]], $v->schema(['x' => ['regex:~^(a|b)$~']])->fields['x']->checks),
    'regla desconocida lanza' => fn () => T::true(str_contains($m = $msg(['name' => 'required|nope']), '«nope»'), $m),
    'aridad mala lanza' => function () use ($msg): void {
        T::true(str_contains($m = $msg(['n' => 'between:1']), 'between necesita 2 argumentos, p. ej. between:1,10'), $m);
        T::true(str_contains($m = $msg(['n' => 'min']), 'min necesita 1 argumento, p. ej. min:2'), $m);
        T::true(str_contains($m = $msg(['n' => 'required:x']), 'required no admite argumentos'), $m);
        T::true(str_contains($m = $msg(['n' => 'in']), 'in necesita al menos 1 argumento'), $m);
    },
    'sugiere la regla parecida' => fn () => T::true(str_contains($m = $msg(['e' => 'required|emial']), '¿quisiste decir "email"?'), $m),
    'min/max/between necesitan números y min ≤ max' => function () use ($msg): void {
        T::true(str_contains($m = $msg(['n' => 'max:abc']), 'max necesita números'), $m);
        T::true(str_contains($m = $msg(['n' => 'between:9,1']), 'el mínimo es mayor que el máximo'), $m);
    },
    'regex inválida o partida por |' => function () use ($msg): void {
        T::true(str_contains($m = $msg(['c' => 'regex:~^a|b$~']), 'usa la forma lista'), $m);
        T::true(str_contains($m = $msg(['c' => ['regex:~(~']]), 'regex inválida') && !str_contains($m, 'forma lista'), $m);
    },
    'claves int lanzan' => fn () => T::true(str_contains($m = $msg(['required|string']), "las claves deben ser nombres de campo"), $m),
    'custom con nombre predefinido lanza' => fn () => T::throws(LogicException::class, fn () => new Validator(['min' => fn () => null])),
    'campo con _ lanza' => fn () => T::true(str_contains($m = $msg(['_token' => 'string']), '«_token»'), $m),
    'reglas que no son cadenas lanzan' => fn () => $msg(['n' => [1]]),
    'toArray' => fn () => T::same(
        ['age' => ['required' => true, 'nullable' => false, 'trim' => false, 'type' => 'integer', 'checks' => [['between', ['1', '9']]], 'each' => null, 'default' => '5']],
        $v->schema(['age' => 'required|integer|between:1,9|default:5'])->toArray(),
    ),
    'toArray incluye reglas custom por nombre' => fn () => T::same(
        [['unique', ['users', 'email']]],
        new Validator(['unique' => fn () => null])->schema(['email' => 'unique:users,email'])->toArray()['email']['checks'],
    ),
];
