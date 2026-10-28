<?php

declare(strict_types=1);

namespace Dot\Mail;

/** Un correo a un destinatario. CR, LF o NUL en to/subject lanzan (inyección de cabeceras): nunca se limpian. */
final readonly class Message
{
    public function __construct(
        public string $to,
        public string $subject,
        public string $text,
        public ?string $html = null,
    ) {
        self::address($to, 'to');
        if (strpbrk($subject, "\r\n\0") !== false) {
            throw new \InvalidArgumentException('Dot\\Mail: subject no admite CR, LF ni NUL');
        }
        if (preg_match('//u', $subject . $text . $html) !== 1) {
            throw new \InvalidArgumentException('Dot\\Mail: el mensaje no es UTF-8 válido');
        }
    }

    /** $email sin CR, LF ni NUL y válido para FILTER_VALIDATE_EMAIL (sin nombre visible); si no, lanza */
    public static function address(string $email, string $field): string
    {
        if (strpbrk($email, "\r\n\0") !== false) {
            throw new \InvalidArgumentException("Dot\\Mail: $field no admite CR, LF ni NUL");
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException("Dot\\Mail: $field no es un email: $email");
        }
        return $email;
    }
}
