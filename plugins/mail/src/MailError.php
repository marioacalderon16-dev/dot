<?php

declare(strict_types=1);

namespace Dot\Mail;

/** Fallo al enviar (red, código SMTP 4xx/5xx, estado HTTP); el mensaje nunca lleva credenciales. */
final class MailError extends \RuntimeException {}
