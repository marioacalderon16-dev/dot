<?php

declare(strict_types=1);

use Dot\Endpoint;
use Dot\Tests\Fixture\CreateUser;
use Dot\Tests\Fixture\InstanceRules;
use Dot\Tests\Fixture\Missing;
use Dot\Tests\Fixture\NeedsArgs;
use Dot\Tests\Fixture\RulesNotArray;
use Dot\Tests\Fixture\Stamp;
use Dot\Tests\Loaded;
use Dot\Cli\Testing\T;
use Dot\Validation\Validator;

$v = new Validator();
$compileError = fn (Endpoint $e): string => T::throws(LogicException::class, fn () => $e->compile($v))->getMessage();

return [
    'las fábricas ponen el método' => function (): void {
        $f = fn () => null;
        $methods = array_map(fn (Endpoint $e) => $e->method, [
            Endpoint::get('/', $f), Endpoint::post('/', $f), Endpoint::put('/', $f), Endpoint::patch('/', $f), Endpoint::delete('/', $f),
        ]);
        T::same(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], $methods);
    },
    'extrae los params' => fn () => T::same(['post', 'id'], Endpoint::get('/posts/{post}/comments/{id}', fn () => null)->params()),
    'with clona con meta' => function (): void {
        $e = Endpoint::get('/', fn () => null);
        $e2 = $e->with('summary', 'Inicio');
        T::same([[], ['summary' => 'Inicio']], [$e->meta, $e2->meta]);
    },
    'fluent inmutable' => function (): void {
        $e = Endpoint::post('/', fn () => null);
        $e2 = $e->expects(['a' => 'string'])->through(fn () => null)->through(Stamp::class);
        T::same([[], [], ['a' => 'string'], 2], [$e->rules, $e->middleware, $e2->rules, count($e2->middleware)]);
    },
    'group en meta' => fn () => T::same(['group' => 'admin'], Endpoint::get('/', fn () => null)->group('admin')->meta),
    'clase inexistente lanza' => function () use ($compileError): void {
        T::true(str_contains($m = $compileError(Endpoint::post('/', Missing::class)), 'revisa el namespace y el autoload'), $m);
    },
    'middleware inexistente lanza' => function () use ($compileError): void {
        $m = $compileError(Endpoint::post('/', fn () => null)->through(Missing::class));
        T::true(str_contains($m, 'el middleware Dot\\Tests\\Fixture\\Missing no existe'), $m);
    },
    'rules() de instancia lanza' => fn () => T::true(str_contains($m = $compileError(Endpoint::post('/', InstanceRules::class)), 'debe ser static'), $m),
    'rules() que no devuelve array lanza' => function () use ($compileError): void {
        T::true(str_contains($m = $compileError(Endpoint::post('/', RulesNotArray::class)), 'devolvió int'), $m);
    },
    'clase no invocable lanza' => fn () => T::true(str_contains($m = $compileError(Endpoint::post('/', Loaded::class)), '__invoke'), $m),
    'constructor con args lanza' => fn () => T::true(str_contains($m = $compileError(Endpoint::post('/', NeedsArgs::class)), 'constructor'), $m),
    'usa rules() si no hay expects' => fn () => T::same(['name', 'admin'], array_keys(Endpoint::post('/', CreateUser::class)->compile($v)->schema->fields ?? [])),
    'expects manda sobre rules()' => function () use ($v): void {
        $e = Endpoint::post('/', CreateUser::class)->expects(['email' => 'email'])->compile($v);
        T::same(['email'], array_keys($e->schema->fields ?? []));
    },
    'sin reglas no hay schema' => fn () => T::same(null, Endpoint::get('/', fn () => null)->compile($v)->schema),
];
