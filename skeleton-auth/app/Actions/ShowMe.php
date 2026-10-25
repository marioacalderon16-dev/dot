<?php

declare(strict_types=1);

namespace App\Actions;

use App\Auth\Users;
use Dot\Auth\User;
use Dot\Db\Db;
use Dot\Fail;

final readonly class ShowMe
{
    public function __construct(private Db $db) {}

    /**
     * @param array<mixed> $in
     * @return array{user: array<string, mixed>}
     */
    public function __invoke(array $in, ?User $u): array
    {
        $u ?? throw Fail::unauthorized();
        return ['user' => new Users($this->db)->find($u->id) ?? throw Fail::unauthorized()];
    }
}
