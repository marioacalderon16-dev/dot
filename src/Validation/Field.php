<?php

declare(strict_types=1);

namespace Dot\Validation;

/** Reglas ya analizadas de un campo; `each` describe cada elemento de un array. */
final readonly class Field
{
    /**
     * @param 'string'|'integer'|'numeric'|'boolean'|'array'|null $type
     * @param list<array{string, list<mixed>}> $checks reglas restantes con sus argumentos (string o Transition)
     */
    public function __construct(
        public string $name,
        public bool $required = false,
        public bool $nullable = false,
        public bool $trim = false,
        public bool $hasDefault = false,
        public mixed $default = null,
        public ?string $type = null,
        public array $checks = [],
        public ?self $each = null,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'required' => $this->required,
            'nullable' => $this->nullable,
            'trim' => $this->trim,
            'type' => $this->type,
            'checks' => $this->checks,
            'each' => $this->each?->toArray(),
        ] + ($this->hasDefault ? ['default' => $this->default] : []);
    }
}
