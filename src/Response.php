<?php
declare(strict_types=1);

namespace GenHost\Orphan;

final class Response
{
    private const HEADERS = [
        'Content-Type'           => 'text/html; charset=utf-8',
        'Cache-Control'          => 'no-store',
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options'        => 'SAMEORIGIN',
        'Referrer-Policy'        => 'no-referrer',
        'Content-Security-Policy'=> "default-src 'none'; style-src 'unsafe-inline'; script-src 'unsafe-inline'; img-src 'self' data:; form-action 'self'; frame-ancestors 'self'; base-uri 'none'",
    ];

    /**
     * Streams a file as a download. $name is shown to the browser only and
     * must already be safe ([A-Za-z0-9._-]).
     */
    public static function sendFile(string $path, string $name, string $type): void
    {
        $headers = [
            'Content-Type'           => $type,
            'Content-Length'         => (string)filesize($path),
            'Content-Disposition'    => 'attachment; filename="' . $name . '"',
            'Cache-Control'          => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy'        => 'no-referrer',
        ];
        if (PHP_SAPI === 'cli') {
            foreach ($headers as $k => $v) {
                echo $k, ': ', $v, "\r\n";
            }
            echo "\r\n";
        } else {
            foreach ($headers as $k => $v) {
                header($k . ': ' . $v);
            }
        }
        $h = fopen($path, 'rb');
        if ($h !== false) {
            while (!feof($h)) {
                echo (string)fread($h, 1048576);
                flush();
            }
            fclose($h);
        }
    }

    public static function send(string $html): void
    {
        if (PHP_SAPI === 'cli') {
            // CGI under the PHP CLI: the program writes its own headers.
            foreach (self::HEADERS as $k => $v) {
                echo $k, ': ', $v, "\r\n";
            }
            echo "\r\n";
        } else {
            foreach (self::HEADERS as $k => $v) {
                header($k . ': ' . $v);
            }
        }
        echo $html;
    }
}
