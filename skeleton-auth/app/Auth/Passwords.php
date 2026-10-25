<?php

declare(strict_types=1);

namespace App\Auth;

use Dot\Fail;

/** Hash de contraseñas: argon2id si PHP lo trae; si no, bcrypt, que solo admite 72 bytes. */
final class Passwords
{
    /** hashes fijos de una contraseña cualquiera: verify() tarda lo mismo cuando el usuario no existe */
    private const string DUMMY_ARGON2ID =
        '$argon2id$v=19$m=65536,t=4,p=1$S2tSV2xWWVllWDlGSVpadw$rpfSXsK8pofVSrSHaV6q+Zty0b1F4/RSzztluCzyDWw';
    private const string DUMMY_BCRYPT = '$2y$12$L/rE1DpP1WpX8dOwWEMtuuTHw9M2DnFu1E4Vvw3r2/48G2kCV5TZW';
    private const int BCRYPT_MAX = 72;
    public const int MIN = 12;
    /** las más repetidas en filtraciones con 12 caracteres o más; amplíala si quieres */
    private const array COMMON = [
        '123456789012', '1234567890123', '12345678910', 'password1234', 'password123!', 'passw0rd1234',
        'qwerty123456', 'qwertyuiop12', 'qwertyuiopas', '111111111111', '000000000000', 'aaaaaaaaaaaa',
        'iloveyou1234', 'admin1234567', 'administrator', 'welcome12345', 'letmein12345', 'abc123456789',
        'changeme1234', 'contrasena123', 'contraseña123', '1q2w3e4r5t6y',
    ];

    /** PASSWORD_ARGON2ID solo existe si PHP se compiló con argon2: no cabe en una constante de clase */
    public static function algo(): string
    {
        return in_array('argon2id', password_algos(), true) ? 'argon2id' : PASSWORD_BCRYPT;
    }

    /** 422 si es corta, común, igual al email o lo contiene */
    public static function check(string $plain, string $email): void
    {
        $lower = mb_strtolower($plain);
        $email = Users::normalize($email);
        $why = match (true) {
            mb_strlen($plain) < self::MIN => 'La contraseña debe tener al menos ' . self::MIN . ' caracteres',
            in_array($lower, self::COMMON, true) => 'Esa contraseña es demasiado común',
            $email !== '' && str_contains($lower, $email) => 'La contraseña no puede contener el email',
            default => null,
        };
        $why === null || throw Fail::invalid(['password' => [$why]]);
    }

    public static function hash(string $plain): string
    {
        if (self::algo() === PASSWORD_BCRYPT && strlen($plain) > self::BCRYPT_MAX) {
            throw Fail::invalid(['password' => ['La contraseña no puede pasar de 72 bytes']]);
        }
        return password_hash($plain, self::algo());
    }

    /** con $hash null compara contra el hash fijo y devuelve false: mismo coste que con un usuario real */
    public static function verify(string $plain, ?string $hash): bool
    {
        $dummy = self::algo() === PASSWORD_BCRYPT ? self::DUMMY_BCRYPT : self::DUMMY_ARGON2ID;
        $ok = password_verify($plain, $hash ?? $dummy);
        $truncated = $hash !== null && str_starts_with($hash, '$2y$') && strlen($plain) > self::BCRYPT_MAX;
        return $ok && $hash !== null && !$truncated;
    }

    public static function needsRehash(string $hash): bool { return password_needs_rehash($hash, self::algo()); }
}
