<?php

declare(strict_types=1);

namespace App\Actions;

use App\Auth\Users;
use Dot\Auth\User;
use Dot\Db\Db;
use Dot\Fail;

final readonly class ShowUser
{
    public function __construct(private Db $db) {}

    /** @return array<string, string> */
    public static function rules(): array { return ['id' => 'required|string|max:64']; }

    /**
     * @param array{id: string} $in
     * @return array<string, mixed>
     */
    public function __invoke(array $in, ?User $u): array
    {
        return new Users($this->db)->find($in['id']) ?? throw Fail::notFound();
    }
}
