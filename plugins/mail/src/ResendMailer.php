<?php

declare(strict_types=1);

namespace Dot\Mail;

/**
 * Driver `resend` (MAIL_URL=resend://CLAVE@): API HTTPS de Resend. Útil donde el SMTP saliente está bloqueado
 * (Railway en Free, Trial y Hobby). Los errores llevan el estado y el mensaje de Resend, nunca la clave.
 */
final readonly class ResendMailer implements Mailer
{
    public const string ENDPOINT = 'https://api.resend.com/emails';

    /** @var \Closure(string $url, list<string> $headers, string $body): array{int, string} */
    private \Closure $transport;

    /** @var \Closure(): string la clave, fuera de var_export y json_encode */
    private \Closure $key;

    /** @param (\Closure(string, list<string>, string): array{int, string})|null $transport la petición HTTP */
    public function __construct(
        #[\SensitiveParameter] string $apiKey,
        private string $from,
        ?\Closure $transport = null,
    ) {
        Message::address($from, 'MAIL_FROM');
        $this->key = static fn (): string => $apiKey;
        $this->transport = $transport ?? self::post(...);
    }

    /** @return array<string, string> */
    public function __debugInfo(): array { return ['from' => $this->from, 'apiKey' => '***']; }

    public function send(Message $message): void
    {
        $payload = ['from' => $this->from, 'to' => [$message->to], 'subject' => $message->subject,
            'text' => $message->text, ...($message->html === null ? [] : ['html' => $message->html])];
        $key = ($this->key)();
        $headers = ["Authorization: Bearer $key", 'Content-Type: application/json'];
        [$status, $body] = ($this->transport)(self::ENDPOINT, $headers, json_encode($payload, JSON_THROW_ON_ERROR));
        if ($status < 200 || $status > 299) {
            $error = json_decode($body, true);
            $text = is_array($error) && is_string($error['message'] ?? null) ? $error['message'] : $body;
            $text = substr($key === '' ? $text : str_replace($key, '***', $text), 0, 200);
            throw new MailError("Resend respondió $status: $text");
        }
    }

    /**
     * @param list<string> $headers
     * @return array{int, string} estado y cuerpo (también el de error, con ignore_errors)
     */
    private static function post(string $url, #[\SensitiveParameter] array $headers, string $body): array
    {
        $ctx = stream_context_create([
            'http' => ['method' => 'POST', 'header' => $headers, 'content' => $body, 'timeout' => 10,
                'ignore_errors' => true, 'follow_location' => 0],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $response = @file_get_contents($url, false, $ctx);
        $status = (int) (explode(' ', (http_get_last_response_headers() ?? [])[0] ?? '')[1] ?? 0);
        $response === false && throw new MailError('Resend: no se pudo conectar con api.resend.com');
        return [$status, $response];
    }
}
