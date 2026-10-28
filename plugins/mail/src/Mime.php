<?php

declare(strict_types=1);

namespace Dot\Mail;

/** El mensaje RFC 5322 que va tras DATA: cabeceras, cuerpo base64 (o multipart/alternative con html) y CRLF. */
final readonly class Mime
{
    public static function build(Message $m, string $from): string
    {
        $domain = substr(strrchr(Message::address($from, 'from'), '@') ?: '@localhost', 1);
        $headers = [
            'Date' => date(DATE_RFC2822),
            'Message-ID' => '<' . bin2hex(random_bytes(16)) . "@$domain>",
            'From' => $from,
            'To' => $m->to,
            'Subject' => self::header($m->subject),
            'MIME-Version' => '1.0',
        ];
        $text = self::part('text/plain', $m->text);
        if ($m->html === null) {
            $body = $text;
        } else {
            $b = 'dot-' . bin2hex(random_bytes(12));
            $body = "Content-Type: multipart/alternative; boundary=\"$b\"\r\n\r\n--$b\r\n$text\r\n--$b\r\n"
                . self::part('text/html', $m->html) . "\r\n--$b--\r\n";
        }
        $head = implode('', array_map(fn ($k, $v) => "$k: $v\r\n", array_keys($headers), $headers));
        return $head . $body;
    }

    /** ASCII imprimible tal cual; si no, palabras RFC 2047 en base64 de hasta 10 caracteres UTF-8 (< 76 bytes) */
    public static function header(string $value): string
    {
        if (preg_match('~^[\x20-\x7e]{0,900}$~', $value) === 1) {
            return $value;
        }
        preg_match_all('~.{1,10}~us', $value, $m);
        return implode("\r\n ", array_map(fn (string $w) => '=?UTF-8?B?' . base64_encode($w) . '?=', $m[0]));
    }

    /** CRLF en todos los finales de línea y un punto extra al inicio de las líneas que empiezan por punto */
    public static function stuff(string $data): string
    {
        $data = preg_replace('~\r\n|\r|\n~', "\r\n", $data) ?? $data;
        return preg_replace('~^\.~m', '..', $data) ?? $data;
    }

    private static function part(string $type, string $content): string
    {
        return "Content-Type: $type; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . rtrim(chunk_split(base64_encode($content), 76, "\r\n"));
    }
}
