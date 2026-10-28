<?php

declare(strict_types=1);

namespace Dot\Mail;

/** Driver `log`: una línea JSON por envío en $file (var/mail/sent.jsonl). Para desarrollo y tests. */
final readonly class LogMailer implements Mailer
{
    public function __construct(public string $file) {}

    public function send(Message $message): void
    {
        $dir = dirname($this->file);
        if (!(is_dir($dir) || mkdir($dir, 0o777, true) || is_dir($dir))) {
            throw new MailError("No se pudo crear $dir");
        }
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE;
        $line = json_encode(['at' => date(DATE_ATOM), ...(array) $message], $flags);
        file_put_contents($this->file, "$line\n", FILE_APPEND | LOCK_EX) !== false
            || throw new MailError("No se pudo escribir $this->file");
    }

    /** @return list<Message> los enviados, en orden */
    public function sent(): array
    {
        $out = [];
        $lines = is_file($this->file) ? file($this->file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
        foreach ($lines ?: [] as $l) {
            $m = json_decode($l, true, flags: JSON_THROW_ON_ERROR);
            $s = fn (string $k): ?string => is_array($m) && is_string($m[$k] ?? null) ? $m[$k] : null;
            $out[] = new Message($s('to') ?? '', $s('subject') ?? '', $s('text') ?? '', $s('html'));
        }
        return $out;
    }
}
