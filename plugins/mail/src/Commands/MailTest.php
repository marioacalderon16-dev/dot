<?php

declare(strict_types=1);

namespace Dot\Mail\Commands;

use Dot\Cli\Args;
use Dot\Cli\Command;
use Dot\Cli\Io;
use Dot\Cli\Project;
use Dot\Mail\MailPlugin;
use Dot\Mail\Message;

/** `dot mail:test <email>`: envía un correo de prueba con la configuración del proyecto. */
final readonly class MailTest implements Command
{
    public function summary(): string { return 'mail:test <email>  Envía un correo de prueba con MAIL_DRIVER'; }

    public function run(Args $args, Io $io, Project $project): int
    {
        $to = $args->arg(0) ?? throw new \InvalidArgumentException('Uso: dot mail:test <email>');
        $env = $project->env();
        $message = new Message($to, 'Prueba de Dot', "Si lees esto, el correo de {$env->get('APP_NAME')} funciona.");
        MailPlugin::mailer($env, $project->root)->send($message);
        $io->line('enviado vía ' . MailPlugin::via($env));
        return 0;
    }
}
