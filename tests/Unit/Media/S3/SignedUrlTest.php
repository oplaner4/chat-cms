<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Media\S3;

use ChatCms\Media\S3\SignedUrl;
use PHPUnit\Framework\TestCase;

/** AWS's documented example keys (not secrets) and the date of its presigned URL example. */
final class SignedUrlTest extends TestCase
{
    private const string ACCESS = 'AKIAIOSFODNN7EXAMPLE';
    private const string SECRET = 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY';

    private static function now(): int
    {
        return gmmktime(0, 0, 0, 5, 24, 2013);
    }

    /** @param array<string, string> $headers */
    private static function sign(string $method, string $url, array $headers, int $ttl): string
    {
        return SignedUrl::presign($method, $url, $headers, 'us-east-1', self::ACCESS, self::SECRET, $ttl, self::now());
    }

    public function test_matches_the_aws_documented_vector(): void
    {
        $url = self::sign('GET', 'https://examplebucket.s3.amazonaws.com/test.txt', [], 86400);

        self::assertStringStartsWith('https://examplebucket.s3.amazonaws.com/test.txt?X-Amz-Algorithm=AWS4-HMAC-SHA256&', $url);
        self::assertStringEndsWith('X-Amz-Signature=aeeed9bbccd4d02ee5c0109b86d86835f995330da4c265957d157751f604d404', $url);
    }

    public function test_signs_size_and_type_of_a_put(): void
    {
        $base = 'https://examplebucket.s3.amazonaws.com/incoming/0123456789abcdef0123456789abcdef/fedcba9876543210fedcba9876543210';
        $url = self::sign('PUT', $base, ['content-length' => '812345678', 'content-type' => 'application/octet-stream'], 3600);

        self::assertSame(
            $base . '?X-Amz-Algorithm=AWS4-HMAC-SHA256&X-Amz-Credential=AKIAIOSFODNN7EXAMPLE%2F20130524%2Fus-east-1%2Fs3%2Faws4_request&X-Amz-Date=20130524T000000Z&X-Amz-Expires=3600&X-Amz-SignedHeaders=content-length%3Bcontent-type%3Bhost&X-Amz-Signature=6549281d178cabfc060b1c8359fda8dbe9d948010ec3196b9a29c5b3595e15a9',
            $url,
        );
    }

    public function test_host_keeps_a_non_default_port(): void
    {
        $withPort = self::sign('GET', 'http://127.0.0.1:19000/b/k', [], 300);
        $withoutPort = self::sign('GET', 'http://127.0.0.1/b/k', [], 300);
        $defaultPort = self::sign('GET', 'http://127.0.0.1:80/b/k', [], 300);

        self::assertStringStartsWith('http://127.0.0.1:19000/b/k?', $withPort);
        self::assertNotSame(self::signature($withPort), self::signature($withoutPort));
        self::assertSame(self::signature($withoutPort), self::signature($defaultPort));
    }

    public function test_the_path_is_encoded_once_per_segment(): void
    {
        $url = self::sign('GET', 'http://127.0.0.1:19000/b/a b+č/x~y.txt', [], 300);

        self::assertStringStartsWith('http://127.0.0.1:19000/b/a%20b%2B%C4%8D/x~y.txt?', $url);
    }

    public function test_the_secret_is_not_in_the_link(): void
    {
        $url = self::sign('PUT', 'https://examplebucket.s3.amazonaws.com/k', ['content-length' => '1', 'content-type' => 'application/octet-stream'], 900);

        self::assertStringNotContainsString(self::SECRET, $url);
        self::assertStringNotContainsString(rawurlencode(self::SECRET), $url);
        self::assertStringNotContainsString(urlencode(self::SECRET), $url);
        self::assertStringContainsString('X-Amz-Credential=' . self::ACCESS . '%2F', $url);
    }

    private static function signature(string $url): string
    {
        self::assertSame(1, preg_match('/X-Amz-Signature=([0-9a-f]{64})$/D', $url, $m));
        return $m[1];
    }
}
