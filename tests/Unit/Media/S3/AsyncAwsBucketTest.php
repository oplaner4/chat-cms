<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Media\S3;

use ChatCms\Media\S3\AsyncAwsBucket;
use ChatCms\Media\S3\Bucket;
use ChatCms\Media\S3\StorageConfig;
use ChatCms\Media\S3\StorageError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class AsyncAwsBucketTest extends TestCase
{
    private const string ACCESS = 'AKTESTKEY01';
    private const string SECRET = 'sEcReT/42xyz';
    /** A page in place of S3's XML (a captive portal or a proxy), not even well-formed XML */
    private const string HTML = '<!DOCTYPE html><html><body>Sign in<br></body></html>';

    private static function config(bool $pathStyle = true, string $endpoint = 'http://127.0.0.1:9000'): StorageConfig
    {
        return new StorageConfig('s3', $endpoint, 'us-east-1', 'site-media', self::ACCESS, self::SECRET, pathStyle: $pathStyle);
    }

    private static function xmlError(string $code): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . "<Error><Code>$code</Code><Message>Something about $code</Message><RequestId>1</RequestId></Error>";
    }

    private static function headResponse(): MockResponse
    {
        return new MockResponse('', ['http_code' => 200, 'response_headers' => [
            'content-length' => '3',
            'etag' => '"abc"',
            'last-modified' => 'Sat, 12 Dec 2026 10:00:00 GMT',
        ]]);
    }

    public function test_client_options(): void
    {
        $urls = [];
        $http = new MockHttpClient(static function (string $method, string $url) use (&$urls): MockResponse {
            $urls[] = "$method $url";
            return self::headResponse();
        });

        $info = (new AsyncAwsBucket(self::config(), $http))->head('k');
        (new AsyncAwsBucket(self::config(false, 'https://s3.example.com'), $http))->head('k');

        self::assertSame(['HEAD http://127.0.0.1:9000/site-media/k', 'HEAD https://site-media.s3.example.com/k'], $urls);
        self::assertNotNull($info);
        self::assertSame(3, $info->size);
        self::assertSame('"abc"', $info->etag);
        self::assertSame(gmmktime(10, 0, 0, 12, 12, 2026), $info->modified);
    }

    public function test_put_sends_the_headers(): void
    {
        $sent = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent = $options['headers'];
            return new MockResponse('', ['http_code' => 200, 'response_headers' => ['etag' => '"x"']]);
        });

        (new AsyncAwsBucket(self::config(), $http))->put('media/m_1/a.pdf', 'pdf', 'application/pdf', 'attachment');

        $headers = implode("\n", $sent);
        self::assertStringContainsStringIgnoringCase('content-type: application/pdf', $headers);
        self::assertStringContainsStringIgnoringCase('cache-control: public, max-age=31536000, immutable', $headers);
        self::assertStringContainsStringIgnoringCase('content-disposition: attachment', $headers);
    }

    /** @return iterable<string, array{string, MockResponse, string}> */
    public static function errors(): iterable
    {
        yield 'access denied on put' => ['put', new MockResponse(self::xmlError('AccessDenied'), ['http_code' => 403]), 'AccessDenied'];
        yield 'wrong secret on put' => ['put', new MockResponse(self::xmlError('SignatureDoesNotMatch'), ['http_code' => 403]), 'SignatureDoesNotMatch'];
        yield 'missing bucket on list' => ['list', new MockResponse(self::xmlError('NoSuchBucket'), ['http_code' => 404]), 'NoSuchBucket'];
        yield 'missing bucket on get' => ['get', new MockResponse(self::xmlError('NoSuchBucket'), ['http_code' => 404]), 'NoSuchBucket'];
        yield 'forbidden head without a body' => ['head', new MockResponse('', ['http_code' => 403]), 'http_403'];
        yield 'server error without a body' => ['get', new MockResponse('', ['http_code' => 500]), 'http_500'];
        yield 'server error with a code on put' => ['put', new MockResponse(self::xmlError('InternalError'), ['http_code' => 500]), 'InternalError'];
        yield 'per-key error on delete' => ['delete', new MockResponse(
            '<?xml version="1.0" encoding="UTF-8"?><DeleteResult><Error><Key>a</Key><Code>AccessDenied</Code><Message>no</Message></Error></DeleteResult>',
            ['http_code' => 200],
        ), 'AccessDenied'];
        yield 'html page on list' => ['list', new MockResponse(self::HTML, ['http_code' => 200]), 'invalid_response'];
        yield 'html page on delete' => ['delete', new MockResponse(self::HTML, ['http_code' => 200]), 'invalid_response'];
        yield 'network' => ['get', new MockResponse('', ['error' => 'Could not resolve host']), 'network'];
        yield 'network on put' => ['put', new MockResponse('', ['error' => 'Connection refused']), 'network'];
    }

    private static function call(Bucket $b, string $op): void
    {
        match ($op) {
            'put' => $b->put('k', 'body', 'text/plain'),
            'head' => $b->head('k'),
            'get' => $b->get('k'),
            'list' => iterator_to_array((static fn () => yield from $b->list('p/'))(), false),
            'delete' => $b->delete(['a']),
        };
    }

    #[DataProvider('errors')]
    public function test_errors_are_mapped(string $op, MockResponse $response, string $code): void
    {
        $b = new AsyncAwsBucket(self::config(), new MockHttpClient($response));
        try {
            self::call($b, $op);
            self::fail("$op should have thrown");
        } catch (StorageError $e) {
            self::assertSame($code, $e->s3Code);
            self::assertSame("S3: $code", $e->getMessage());
        }
    }

    public function test_no_key_in_any_error(): void
    {
        $checked = 0;
        foreach (self::errors() as $name => [$op, $response]) {
            $b = new AsyncAwsBucket(self::config(), new MockHttpClient($response));
            try {
                self::call($b, $op);
                self::fail("$name: no error");
            } catch (StorageError $e) {
                foreach ([$e->getMessage(), (string) $e] as $text) {
                    self::assertStringNotContainsString(self::ACCESS, $text, $name);
                    self::assertStringNotContainsString(self::SECRET, $text, $name);
                }
                $checked++;
            }
        }
        self::assertGreaterThan(5, $checked);
    }

    public function test_answers_that_are_not_errors(): void
    {
        $responses = [
            new MockResponse('', ['http_code' => 404, 'response_headers' => ['x-amz-request-id' => '1']]),
            new MockResponse(self::xmlError('NoSuchKey'), ['http_code' => 404]),
            new MockResponse('', ['http_code' => 304, 'response_headers' => [
                'etag' => '"abc"',
                'last-modified' => 'Sat, 12 Dec 2026 10:00:00 GMT',
            ]]),
            new MockResponse(self::xmlError('PreconditionFailed'), ['http_code' => 412]),
            new MockResponse(self::xmlError('InvalidRange'), ['http_code' => 416]),
            new MockResponse(['01', '23'], ['http_code' => 206, 'response_headers' => [
                'content-length' => '4',
                'content-range' => 'bytes 0-3/10',
                'etag' => '"abc"',
                'last-modified' => 'Sat, 12 Dec 2026 10:00:00 GMT',
            ]]),
        ];
        $b = new AsyncAwsBucket(self::config(), new MockHttpClient($responses));

        self::assertNull($b->head('k'));
        self::assertSame(404, $b->get('k')->status);
        $f = $b->get('k', ifNoneMatch: '"abc"');
        self::assertSame(304, $f->status);
        self::assertSame('"abc"', $f->etag);
        self::assertSame(gmmktime(10, 0, 0, 12, 12, 2026), $f->modified);
        self::assertSame(412, $b->get('k', ifMatch: '"nope"')->status);
        self::assertSame(416, $b->get('k', 'bytes=50-60')->status);

        $f = $b->get('k', 'bytes=0-3');
        self::assertSame(206, $f->status);
        self::assertSame(4, $f->length);
        self::assertSame('bytes 0-3/10', $f->contentRange);
        self::assertSame('"abc"', $f->etag);
        self::assertSame('0123', implode('', iterator_to_array((static fn () => yield from $f->chunks)(), false)));
    }

    public function test_get_sends_the_conditions(): void
    {
        $sent = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent = $options['headers'];
            return new MockResponse('', ['http_code' => 304]);
        });

        (new AsyncAwsBucket(self::config(), $http))->get('k', 'bytes=1-2', '"a"', gmmktime(10, 0, 0, 12, 12, 2026), '"b"');

        $headers = implode("\n", $sent);
        self::assertStringContainsStringIgnoringCase('range: bytes=1-2', $headers);
        self::assertStringContainsStringIgnoringCase('if-none-match: "a"', $headers);
        self::assertStringContainsStringIgnoringCase('if-modified-since: Sat, 12 Dec 2026 10:00:00 GMT', $headers);
        self::assertStringContainsStringIgnoringCase('if-match: "b"', $headers);
    }

    /**
     * A put of 100 kB through MockHttpClient, which reports progress once per upload chunk of a streamed body (counting
     * `size_upload` when the mock's info has it) and once per response chunk (no new bytes out).
     *
     * @return array{int, int} the calls of the clock during the put and of $onProgress
     */
    private static function progressRun(int $step, bool $bytesGoOut): array
    {
        $now = 1_000_000;
        $ticks = 0;
        $clock = static function () use (&$now, &$ticks, $step): int {
            $ticks++;
            return $now += $step;
        };
        $info = $bytesGoOut ? ['http_code' => 200, 'size_upload' => 0.0] : ['http_code' => 200];
        $b = new AsyncAwsBucket(self::config(), new MockHttpClient(new MockResponse(['a', 'b', 'c'], $info)), $clock);
        $body = fopen('php://temp', 'w+b');
        self::assertIsResource($body);
        fwrite($body, str_repeat('x', 100_000));
        $calls = 0;
        $ticks = 0;
        $b->put('big', $body, 'application/octet-stream', null, static function () use (&$calls): void {
            $calls++;
        });
        return [$ticks, $calls];
    }

    public function test_progress_is_paced(): void
    {
        [$ticks, $calls] = self::progressRun(31, true);
        self::assertGreaterThanOrEqual(2, $calls, 'a call per upload chunk when 31 s pass between them');
        self::assertLessThan($ticks - 1, $calls, 'no call for the progress events that sent no new bytes');

        [$ticks, $calls] = self::progressRun(1, true);
        self::assertGreaterThan(2, $ticks);
        self::assertSame(0, $calls, 'never more often than every 30 s');

        [$ticks, $calls] = self::progressRun(31, false);
        self::assertGreaterThan(2, $ticks);
        self::assertSame(0, $calls, 'no call while no byte goes out');
    }

    public function test_an_error_of_the_progress_hook_reaches_the_caller(): void
    {
        $now = 0;
        $clock = static function () use (&$now): int {
            return $now += 31;
        };
        $http = new MockHttpClient(new MockResponse(['a'], ['http_code' => 200, 'size_upload' => 0.0]));
        $b = new AsyncAwsBucket(self::config(), $http, $clock);
        $body = fopen('php://temp', 'w+b');
        self::assertIsResource($body);
        fwrite($body, str_repeat('x', 100_000));
        $stop = new \DomainException('the upload was cancelled');

        try {
            $b->put('big', $body, 'application/octet-stream', null, static function () use ($stop): void {
                throw $stop;
            });
            self::fail('the hook\'s exception should have reached the caller');
        } catch (\Throwable $e) {
            self::assertSame($stop, $e);
        }
    }
}
