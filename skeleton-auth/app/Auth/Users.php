<?php

declare(strict_types=1);

namespace App\Auth;

use Dot\Auth\User;
use Dot\Db\Db;
use Dot\Fail;

/**
 * Tabla users. Hacia el cliente solo salen las columnas de PUBLIC; account() y byEmailWithHash() traen
 * el hash y token_version para la lógica interna y no deben devolverse nunca.
 *
 * @phpstan-type Account array{id: string, roles: list<string>, tv: int, hash: string}
 */
final readonly class Users
{
    /** columnas que ve el cliente (roles se decodifica de JSON; las *_at son enteros) */
    public const array PUBLIC = ['id', 'email', 'name', 'roles', 'created_at', 'updated_at'];
    /** columnas que update() acepta, además de password (que se guarda como password_hash) */
    public const array EDITABLE = ['email', 'name', 'roles'];
    private const string ACCOUNT = 'id, roles, token_version, password_hash';
    private const string ADMIN = '%"admin"%';

    public function __construct(private Db $db) {}

    public static function normalize(string $email): string { return mb_strtolower(trim($email)); }

    /** @return array<string, mixed>|null */
    public function find(string $id): ?array
    {
        $row = $this->db->table('users')->where('id', $id)->first(implode(', ', self::PUBLIC));
        return $row === null ? null : self::shape($row);
    }

    /** @return Account|null */
    public function account(string $id): ?array
    {
        return self::toAccount($this->db->table('users')->where('id', $id)->first(self::ACCOUNT));
    }

    /** @return Account|null solo para comprobar la contraseña */
    public function byEmailWithHash(string $email): ?array
    {
        $q = $this->db->table('users')->where('email', self::normalize($email));
        return self::toAccount($q->first(self::ACCOUNT));
    }

    public function emailTaken(string $email, ?string $exceptId = null): bool
    {
        $q = $this->db->table('users')->where('email', self::normalize($email));
        return ($exceptId === null ? $q : $q->where('id', '!=', $exceptId))->exists();
    }

    /**
     * El hash se calcula también si el email existe: el 409 tarda lo mismo que el 201. En una carrera,
     * el UNIQUE da el mismo 409 (Db lo traduce a Fail::conflict).
     *
     * @param list<string> $roles
     * @return string el id nuevo
     */
    public function create(string $email, string $name, string $password, array $roles = ['user']): string
    {
        $taken = $this->emailTaken($email);
        $hash = Passwords::hash($password);
        $taken && throw Fail::conflict('El email ya está registrado');
        $id = bin2hex(random_bytes(16));
        $now = time();
        $this->db->table('users')->insert([
            'id' => $id, 'email' => self::normalize($email), 'name' => $name, 'password_hash' => $hash,
            'roles' => self::json($roles), 'created_at' => $now, 'updated_at' => $now,
        ]);
        return $id;
    }

    /**
     * @param array<string, mixed> $set columnas de EDITABLE y password; el resto se ignora
     * @return array<string, mixed>|null null si no existe
     */
    public function update(string $id, array $set): ?array
    {
        $row = array_intersect_key($set, array_flip(self::EDITABLE));
        if (is_string($row['email'] ?? null)) {
            $this->emailTaken($row['email'], $id) && throw Fail::conflict('El email ya está registrado');
            $row['email'] = self::normalize($row['email']);
        }
        if (is_array($row['roles'] ?? null)) {
            $row['roles'] = self::json(array_values(array_filter($row['roles'], is_string(...))));
        }
        if (is_string($set['password'] ?? null)) {
            $row['password_hash'] = Passwords::hash($set['password']);
        }
        $this->db->table('users')->where('id', $id)->update([...$row, 'updated_at' => time()]);
        return $this->find($id);
    }

    /** invalida todos los tokens del usuario; devuelve el token_version nuevo (0 si no existe) */
    public function bump(string $id): int
    {
        $sql = 'UPDATE users SET token_version = token_version + 1, updated_at = ? WHERE id = ?';
        $this->db->run($sql, [time(), $id]);
        return self::int($this->db->table('users')->where('id', $id)->value('token_version'));
    }

    public function delete(string $id): bool { return $this->db->table('users')->where('id', $id)->delete() > 0; }

    /** @return array{data: list<array<string, mixed>>, page: int, per_page: int, total: int} email exacto */
    public function paginate(int $page, int $per, ?string $email = null): array
    {
        $q = $this->db->table('users')->orderBy('created_at')->orderBy('id');
        $q = $email === null ? $q : $q->where('email', self::normalize($email));
        $result = $q->paginate($page, $per, 100, implode(', ', self::PUBLIC));
        return ['data' => array_map(self::shape(...), $result['data'])] + $result;
    }

    /**
     * Dentro de una transacción: 409 si $id es el único admin. En pgsql bloquea las filas admin hasta el commit;
     * en SQLite una escritura concurrente da 409 (Db traduce SQLITE_BUSY).
     */
    public function keepAnAdmin(string $id): void
    {
        $lock = $this->db->driver() === 'pgsql' ? ' FOR UPDATE' : '';
        $admins = array_column($this->db->raw("SELECT id FROM users WHERE roles LIKE ?$lock", [self::ADMIN]), 'id');
        $admins === [$id] && throw Fail::conflict('No se puede quitar el último admin');
    }

    /** hook de config/auth.php: la sesión vale si la fila existe y el claim tv casa con token_version */
    public function verify(User $u): ?User
    {
        $account = $this->account($u->id);
        if ($account === null || $u->claim('tv') !== $account['tv']) {
            return null;
        }
        return new User($u->id, $account['roles'], $u->claims);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function shape(array $row): array
    {
        $out = [];
        foreach (self::PUBLIC as $col) {
            $v = $row[$col] ?? null;
            $out[$col] = match (true) {
                $col === 'roles' => self::roles($v),
                str_ends_with($col, '_at') => self::int($v),
                default => $v,
            };
        }
        return $out;
    }

    /**
     * @param array<string, mixed>|null $row
     * @return Account|null
     */
    private static function toAccount(?array $row): ?array
    {
        return $row === null ? null : [
            'id' => self::str($row['id'] ?? null), 'roles' => self::roles($row['roles'] ?? null),
            'tv' => self::int($row['token_version'] ?? null), 'hash' => self::str($row['password_hash'] ?? null),
        ];
    }

    /** @return list<string> */
    private static function roles(mixed $json): array
    {
        $roles = is_string($json) ? json_decode($json, true) : null;
        return is_array($roles) ? array_values(array_filter($roles, is_string(...))) : [];
    }

    /** @param list<string> $roles */
    private static function json(array $roles): string
    {
        return json_encode(array_values(array_unique($roles)), JSON_THROW_ON_ERROR);
    }

    private static function str(mixed $v): string { return is_scalar($v) ? (string) $v : ''; }

    private static function int(mixed $v): int { return is_numeric($v) ? (int) $v : 0; }
}
