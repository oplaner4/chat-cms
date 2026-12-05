<?php

declare(strict_types=1);

namespace ChatCms\Tests\Support;

use PHPUnit\Framework\Assert;

/** A plain HTTP client for the tests that talk to a running server (PHP's built-in one or Apache). */
final class HttpClient
{
    /**
     * Redirects are not followed. 'headers' keeps the last value of each header; Set-Cookie lines go to 'cookies'
     * (name => [value, expired]).
     *
     * @param array<string, string> $headers
     * @return array{status:int, headers:array<string,string>, cookies:array<string,array{0:string,1:bool}>, body:string}
     */
    public static function request(string $url, string $method, ?string $body = null, array $headers = [], int $timeout = 20): array
    {
        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = "$k: $v";
        }
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $lines),
            'content' => $body ?? '',
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => $timeout,
        ]]);
        $stream = @fopen($url, 'r', false, $context);
        Assert::assertNotFalse($stream, "no response for $method $url");
        $responseHeaders = stream_get_meta_data($stream)['wrapper_data'];
        $text = stream_get_contents($stream);
        fclose($stream);
        Assert::assertNotFalse($text, "no response for $method $url");
        $out = ['status' => 0, 'headers' => [], 'cookies' => [], 'body' => $text];
        foreach ($responseHeaders as $i => $line) {
            if ($i === 0) {
                $out['status'] = (int) explode(' ', $line)[1];
            } elseif (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $out['headers'][strtolower($k)] = trim($v);
                if (strtolower($k) === 'set-cookie') {
                    $parts = array_map('trim', explode(';', trim($v)));
                    [$name, $value] = explode('=', (string) array_shift($parts), 2);
                    $expired = false;
                    foreach ($parts as $p) {
                        if (stripos($p, 'Max-Age=') === 0 && (int) substr($p, 8) <= 0) {
                            $expired = true;
                        }
                    }
                    $out['cookies'][$name] = [$value, $expired];
                }
            }
        }
        return $out;
    }
}
