<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit;

use ChatCms\Release\LiveSwitch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The 404 gate for direct requests to releases/ (root .htaccess and LiveSwitch's releases/.htaccess pointer) is
 * keyed on an empty REDIRECT_STATUS and narrowed by the raw request line: on a server that never sets
 * REDIRECT_STATUS only requests that could address releases/ are refused, not the whole site.
 */
final class ReleasesGateTest extends TestCase
{
    private const CONDITION = 'RewriteCond %{THE_REQUEST} ^\S+\s[^?\s]*(releases|%|/\.) [NC]';

    /** @return array<string,array{string}> */
    public static function files(): array
    {
        $root = dirname(__DIR__, 2);
        $pointer = (new \ReflectionMethod(LiveSwitch::class, 'pointerFile'))->invoke(null, 'r_0001');
        return [
            'root .htaccess' => [(string) file_get_contents("$root/public_html/.htaccess")],
            'releases/.htaccess pointer' => [(string) $pointer],
        ];
    }

    #[DataProvider('files')]
    public function test_every_redirect_status_gate_is_narrowed_by_the_request_line(string $htaccess): void
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $htaccess)), static fn (string $l): bool => $l !== '' && $l[0] !== '#'));
        $gates = 0;
        foreach ($lines as $i => $line) {
            if ($line === 'RewriteCond %{ENV:REDIRECT_STATUS} ^$') {
                $gates++;
                // The conditions up to the gate's RewriteRule must include the request-line one.
                $block = [];
                for ($j = $i + 1; $j < count($lines) && str_starts_with($lines[$j], 'RewriteCond'); $j++) {
                    $block[] = $lines[$j];
                }
                self::assertContains(self::CONDITION, $block, "gate at line $i");
            }
        }
        self::assertSame(1, $gates);
    }

    /** @return array<string,array{string,bool}> */
    public static function requestLines(): array
    {
        return [
            'releases' => ['GET /releases HTTP/1.1', true],
            'release folder' => ['GET /releases/r_0001/about/ HTTP/1.1', true],
            'current' => ['HEAD /releases/current/ HTTP/1.1', true],
            'doubled slash' => ['GET //releases/r_0001/ HTTP/1.1', true],
            'percent-encoded' => ['GET /%72eleases/r_0001/ HTTP/1.1', true],
            'upper case' => ['GET /RELEASES/r_0001/ HTTP/1.1', true],
            'dot segment' => ['GET /x/../releases/ HTTP/1.1', true],
            'dot slash' => ['GET /./releases/ HTTP/1.1', true],
            'home' => ['GET / HTTP/1.1', false],
            'page' => ['GET /about-us/ HTTP/1.1', false],
            'page with query' => ['GET /about-us/?q=releases%20x HTTP/1.1', false],
            'media' => ['GET /media/m_000000000000/a.jpg HTTP/1.1', false],
        ];
    }

    #[DataProvider('requestLines')]
    public function test_request_line_condition(string $requestLine, bool $matches): void
    {
        // Apache's rewrite conditions are PCRE; [NC] is case-insensitive.
        $pattern = substr(self::CONDITION, strlen('RewriteCond %{THE_REQUEST} '), -strlen(' [NC]'));
        self::assertSame($matches, preg_match('~' . $pattern . '~i', $requestLine) === 1);
    }
}
