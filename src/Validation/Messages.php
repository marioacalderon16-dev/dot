<?php

declare(strict_types=1);

namespace Dot\Validation;

/** Mensajes de error de las reglas predefinidas del Validator. */
final class Messages
{
    public const array MESSAGES = [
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

    /** @param array<string, string> $replace */
    public static function get(string $key, string $field, array $replace = []): string
    {
        return strtr(self::MESSAGES[$key] ?? 'El campo :field no es válido', [':field' => $field, ...$replace]);
    }
}
