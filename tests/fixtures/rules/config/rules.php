<?php

declare(strict_types=1);

return [
    'slug' => fn (mixed $value): ?string => is_string($value) && preg_match('~^[a-z0-9]+(?:-[a-z0-9]+)*$~', $value) === 1
        ? null : 'El campo :field solo admite minúsculas, números y guiones',
];
