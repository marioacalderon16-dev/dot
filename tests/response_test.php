<?php

declare(strict_types=1);

use Dot\Fail;
use Dot\Http\Response;
use Dot\Cli\Testing\T;

return [
    'json pone content-type' => function (): void {
        $r = Response::json(['a' => 'ñ/']);
        T::same([200, 'application/json; charset=utf-8', '{"a":"ñ/"}'], [$r->status, $r->header('Content-Type'), $r->body]);
    },
    'created da 201' => fn () => T::same(201, Response::created(['id' => 1])->status),
    'noContent sin body' => function (): void {
        $r = Response::noContent();
        T::same([204, ''], [$r->status, $r->body]);
    },
    'withHeader es inmutable' => function (): void {
        $r = new Response();
        $r2 = $r->withHeader('X-Id', '1')->withStatus(202);
        T::same([null, '1', 200, 202], [$r->header('x-id'), $r2->header('x-id'), $r->status, $r2->status]);
    },
    'el constructor normaliza cabeceras' => fn () => T::same(['x-id' => '1'], new Response(headers: ['X-Id' => '1'])->headers),
    'data ida y vuelta' => fn () => T::same(['a' => [1, 2]], Response::json(['a' => [1, 2]])->data()),
    'forma del error' => function (): void {
        T::same(['error' => ['status' => 404, 'code' => 'not_found', 'message' => 'Not Found']], Fail::notFound()->toResponse()->data());
        $r = Fail::methodNotAllowed(['GET', 'HEAD'])->toResponse();
        T::same('GET, HEAD', $r->header('allow'));
        T::same(['error' => ['status' => 405, 'code' => 'method_not_allowed', 'message' => 'Method Not Allowed', 'details' => ['allow' => ['GET', 'HEAD']]]], $r->data());
    },
    'after: inmutable; emit() envía el cuerpo y luego ejecuta las tareas; un fallo no para las demás' => function (): void {
        $log = [];
        $base = Response::json(['ok' => true]);
        $r = $base->after(function () use (&$log): void {
            $log[] = 'a';
            throw new RuntimeException('secreto');
        })->after(function () use (&$log): void { $log[] = 'b'; })->withHeader('x-a', '1');
        $base->runAfter();
        T::same([], $log, 'el original no tiene tareas');
        $old = ini_set('error_log', '/dev/null');
        ob_start();
        $r->emit();
        $out = (string) ob_get_clean();
        ini_set('error_log', (string) $old);
        T::same(['{"ok":true}', ['a', 'b']], [$out, $log]);
    },
];
