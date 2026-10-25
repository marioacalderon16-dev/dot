<?php

declare(strict_types=1);

namespace App\Actions;

use App\Auth\Users;
use Dot\Auth\User;
use Dot\Db\Db;

/** ?email= filtra por igualdad exacta (tras normalizar), no por prefijo ni por parecido. */
final readonly class ListUsers
{
    public function __construct(private Db $db) {}

    /** @return array<string, string> */
    public static function rules(): array
    {
        return ['page' => 'integer|min:1|default:1', 'per' => 'integer|between:1,100|default:20',
            'email' => 'trim|email'];
    }

    /**
     * @param array{page: int, per: int, email?: string} $in
     * @return array<string, mixed>
     */
    public function __invoke(array $in, ?User $u): array
    {
        return new Users($this->db)->paginate($in['page'], $in['per'], $in['email'] ?? null);
    }
}
