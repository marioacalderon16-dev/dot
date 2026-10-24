<?php

declare(strict_types=1);

use Dot\Cli\Testing\T;
use Dot\Validation\Validator;

$v = new Validator();
/** @param array<string, string|list<string>> $rules @param array<mixed> $input */
$run = fn (array $rules, array $input, ?Validator $with = null): array => ($with ?? $v)->validate(($with ?? $v)->schema($rules), $input);
$ok = fn (mixed $data, array $result) => T::same([$data, []], $result);
$err = fn (array $errors, array $result) => T::same($errors, $result[1]);

return [
    'required ausente' => fn () => $err(['name' => ['El campo name es obligatorio']], $run(['name' => 'required'], [])),
    'required con ""' => fn () => $err(['name' => ['El campo name es obligatorio']], $run(['name' => 'required|string'], ['name' => ''])),
    'opcional ausente se omite' => fn () => $ok([], $run(['name' => 'string|max:3'], [])),
    'required gana a nullable' => function () use ($run, $err): void {
        $err(['n' => ['El campo n es obligatorio']], $run(['n' => 'required|nullable|string'], ['n' => null]));
        $err(['n' => ['El campo n es obligatorio']], $run(['n' => 'required|nullable|string'], ['n' => '']));
    },
    'nullable conserva null' => fn () => $ok(['n' => null], $run(['n' => 'nullable|integer'], ['n' => null])),
    '"" con nullable es null' => fn () => $ok(['n' => null], $run(['n' => 'nullable|string|min:3'], ['n' => ''])),
    'default' => fn () => $ok(['page' => 1], $run(['page' => 'integer|default:1'], [])),
    'trim antes de required' => function () use ($run, $ok, $err): void {
        $err(['name' => ['El campo name es obligatorio']], $run(['name' => 'trim|required'], ['name' => '   ']));
        $ok(['name' => 'Ana'], $run(['name' => 'trim|required'], ['name' => ' Ana ']));
    },
    'coerción int/bool/numeric' => fn () => $ok(
        ['a' => -5, 'b' => true, 'c' => false, 'd' => 2.5, 'e' => 3],
        $run(['a' => 'integer', 'b' => 'boolean', 'c' => 'boolean', 'd' => 'numeric', 'e' => 'numeric'], ['a' => '-5', 'b' => 'true', 'c' => '0', 'd' => '2.5', 'e' => '3']),
    ),
    'rechaza no numérico' => fn () => $err(
        ['a' => ['El campo a debe ser un número entero'], 'b' => ['El campo b debe ser un número']],
        $run(['a' => 'integer|min:1', 'b' => 'numeric'], ['a' => '1.5', 'b' => 'abc']),
    ),
    'min/max en string, número y array' => function () use ($run, $err): void {
        $err(['s' => ['El campo s debe tener al menos 3 caracteres']], $run(['s' => 'string|min:3'], ['s' => 'ñu']));
        $err(['n' => ['El campo n no puede ser mayor que 10']], $run(['n' => 'integer|max:10'], ['n' => '11']));
        $err(['a' => ['El campo a debe tener como máximo 1 elementos']], $run(['a' => 'array|max:1'], ['a' => [1, 2]]));
        $err(['x' => ['El campo x debe tener al menos 2 caracteres']], $run(['x' => 'min:2'], ['x' => 'a']));
    },
    'between' => function () use ($run, $ok, $err): void {
        $ok(['n' => 5], $run(['n' => 'integer|between:1,9'], ['n' => 5]));
        $err(['n' => ['El campo n debe estar entre 1 y 9']], $run(['n' => 'integer|between:1,9'], ['n' => 10]));
    },
    'in/not_in' => function () use ($run, $ok, $err): void {
        $ok(['r' => 'admin', 'n' => 2], $run(['r' => 'in:admin,user', 'n' => 'integer|in:1,2'], ['r' => 'admin', 'n' => '2']));
        $err(['r' => ['El campo r debe ser uno de: admin, user']], $run(['r' => 'in:admin,user'], ['r' => 'root']));
        $err(['r' => ['El campo r no puede ser: root']], $run(['r' => 'not_in:root'], ['r' => 'root']));
    },
    'regex' => function () use ($run, $ok, $err): void {
        $ok(['c' => 'b'], $run(['c' => ['regex:~^(a|b)$~']], ['c' => 'b']));
        $err(['c' => ['El campo c no tiene el formato correcto']], $run(['c' => ['regex:~^(a|b)$~']], ['c' => 'z']));
    },
    'email/url/uuid/date' => function () use ($run, $ok): void {
        $rules = ['e' => 'email', 'u' => 'url', 'id' => 'uuid', 'd' => 'date', 't' => 'date'];
        $good = ['e' => 'a@b.co', 'u' => 'https://x.dev/a', 'id' => '123e4567-e89b-12d3-a456-426614174000', 'd' => '2024-02-29', 't' => '2024-01-01T10:00:00+02:00'];
        $ok($good, $run($rules, $good));
        $errors = $run($rules, ['e' => 'a@', 'u' => 'x', 'id' => '123', 'd' => '2023-02-29', 't' => '2024-01-01 10:00'])[1];
        T::same(['e', 'u', 'id', 'd', 't'], array_keys($errors));
    },
    'confirmed' => function () use ($run, $ok, $err): void {
        $ok(['password' => 'x1'], $run(['password' => 'confirmed'], ['password' => 'x1', 'password_confirmation' => 'x1']));
        $err(['password' => ['La confirmación del campo password no coincide']], $run(['password' => 'confirmed'], ['password' => 'x1']));
    },
    'each con claves con punto' => function () use ($run, $ok, $err): void {
        $ok(['tags' => ['a', 'b']], $run(['tags' => 'array|each:(string|max:3)'], ['tags' => ['a', 'b']]));
        $err(['tags.1' => ['El campo tags.1 debe tener como máximo 3 caracteres'], 'tags.2' => ['El campo tags.2 debe ser texto']],
            $run(['tags' => 'array|each:(string|max:3)'], ['tags' => ['a', 'larga', 7]]));
    },
    'tipo fallido no evalúa más reglas' => fn () => $err(['n' => ['El campo n debe ser un número entero']], $run(['n' => 'integer|min:5|in:9'], ['n' => 'x'])),
    'acumula errores del campo' => fn () => T::same(2, count($run(['s' => 'string|min:5|in:zzzzzz'], ['s' => 'ab'])[1]['s'] ?? [])),
    'descarta no declarados' => fn () => $ok(['a' => 'x'], $run(['a' => 'string'], ['a' => 'x', 'b' => 'y', '_t' => 'z'])),
    'regla custom de instancia' => function () use ($run): void {
        $custom = new Validator(['even' => fn (mixed $value, array $args) => is_int($value) && $value % 2 === 0 ? null : 'El campo :field debe ser par']);
        T::same([['n' => 4], []], $run(['n' => 'integer|even'], ['n' => '4'], $custom));
        T::same(['n' => ['El campo n debe ser par']], $run(['n' => 'integer|even'], ['n' => 3], $custom)[1]);
        T::throws(LogicException::class, fn () => $run(['n' => 'even'], []));
    },
    'mensajes en español' => fn () => $err(['b' => ['El campo b debe ser verdadero o falso']], $run(['b' => 'boolean'], ['b' => 'sí'])),
];
