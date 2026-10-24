<?php

declare(strict_types=1);

namespace Dot\Tests\Fixture;

/** Acción de clase con reglas propias. */
final class CreateUser
{
    /** @return array<string, string> */
    public static function rules(): array { return ['name' => 'required|string|trim', 'admin' => 'boolean|default:0']; }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function __invoke(array $data, mixed $user): array { return ['data' => $data, 'user' => $user]; }
}
