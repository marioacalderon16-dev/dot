<?php

declare(strict_types=1);

namespace Dot\Mail;

/** Servicio `mailer`: envía un mensaje o lanza MailError. */
interface Mailer
{
    public function send(Message $message): void;
}
