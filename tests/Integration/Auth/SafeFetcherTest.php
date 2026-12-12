<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Auth;

use ChatCms\Auth\FetchResult;
use ChatCms\Auth\SafeFetcher;
use ChatCms\Error\FetchRefused;
use PHPUnit\Framework\TestCase;

final class SafeFetcherTest extends TestCase
{
    /** @var list<array{url: string, ip: string, port: int, options: array<string, mixed>}> */
    private array $calls = [];

    /**
     * @param array<string, list<string>> $dns
     * @param list<FetchResult|\Closure> $responses served in order by the fake transport
     */
    private function fetcher(array $dns, array $responses = []): SafeFetcher
    {
        $resolver = static fn (string $host): array => $dns[$host] ?? [];
        $transport = function (string $url, string $ip, int $port, array $options) use (&$responses): FetchResult {
            $this->calls[] = ['url' => $url, 'ip' => $ip, 'port' => $port, 'options' => $options];
            $next = array_shift($responses);
            if ($next === null) {
                self::fail("unexpected request to $url");
            }
            return $next instanceof \Closure ? $next() : $next;
        };
        return new SafeFetcher($resolver, $transport);
    }

    private static function refusedWith(string $reason, callable $f): void
    {
        try {
            $f();
            self::fail("expected FetchRefused: $reason");
        } catch (FetchRefused $e) {
            self::assertStringContainsString($reason, $e->getMessage());
            self::assertSame($reason, $e->reason);
        }
    }

    public function test_ssrf_cases(): void
    {
        $dns = ['internal.test' => ['10.0.0.1'], 'example.com' => ['93.184.216.34']];
        foreach ([
            'http://example.com/' => 'only https',
            'https://user:pw@example.com/' => 'credentials',
            'https://user@example.com/' => 'credentials',
            'https://internal.test/' => 'private address',
            'ftp://example.com/' => 'only https',
            'file:///etc/passwd' => 'only https',
            'gopher://example.com/' => 'only https',
            'https://127.0.0.1/' => 'private address',
            'https://[::1]/' => 'private address',
            'https://[::ffff:127.0.0.1]/' => 'private address',
            'https://unknown.test/' => 'could not resolve host',
            'https://2130706433/' => 'invalid url',
            'https://0x7f.0.0.1/' => 'invalid url',
            'https://127.1/' => 'invalid url',
            'https://example.com\\@internal.test/' => 'invalid url',
            "https://example.com/\r\nX: y" => 'invalid url',
            'https://example.com:0/' => 'invalid url',
            'https:///nohost' => 'invalid url',
            'not a url' => 'invalid url',
        ] as $url => $reason) {
            self::refusedWith($reason, fn () => $this->fetcher($dns)->get($url, 1000, 2));
        }
        self::assertSame([], $this->calls, 'no connection may be attempted for a refused URL');
    }

    public function test_mixed_public_and_private_answers_are_refused(): void
    {
        self::refusedWith('private address', fn () => $this->fetcher(['mixed.test' => ['93.184.216.34', '127.0.0.1']])
            ->get('https://mixed.test/', 1000, 2));
        self::assertSame([], $this->calls);
    }

    public function test_fetch_is_pinned_to_the_checked_address(): void
    {
        $r = $this->fetcher(['example.com' => ['2606:4700::1111', '93.184.216.34']], [new FetchResult(200, ['content-type' => 'application/json'], '{}')])
            ->get('https://Example.com:8443/a/b?x=1#frag', 1000, 2);
        self::assertSame(200, $r->status);
        self::assertSame('{}', $r->body);
        self::assertCount(1, $this->calls);
        self::assertSame('https://example.com:8443/a/b?x=1', $this->calls[0]['url']);
        self::assertSame('93.184.216.34', $this->calls[0]['ip']);
        self::assertSame(8443, $this->calls[0]['port']);
        self::assertSame('example.com', $this->calls[0]['options']['host']);
        self::assertSame(1000, $this->calls[0]['options']['max_bytes']);
        self::assertFalse($this->calls[0]['options']['allow_http']);
    }

    public function test_http_only_when_allowed(): void
    {
        $r = $this->fetcher(['example.com' => ['93.184.216.34']], [new FetchResult(200, [], 'ok')])
            ->get('http://example.com/', 1000, 2, allowHttp: true);
        self::assertSame('ok', $r->body);
        self::assertSame(80, $this->calls[0]['port']);
        self::assertTrue($this->calls[0]['options']['allow_http']);
    }

    public function test_redirect_to_private_address_is_refused(): void
    {
        $dns = ['example.com' => ['93.184.216.34'], 'internal.test' => ['10.0.0.1']];
        self::refusedWith('private address', fn () => $this->fetcher($dns, [new FetchResult(302, ['location' => 'https://internal.test/meta'], '')])
            ->get('https://example.com/', 1000, 2));
        self::assertCount(1, $this->calls);

        $this->calls = [];
        self::refusedWith('private address', fn () => $this->fetcher($dns, [new FetchResult(301, ['location' => 'https://169.254.169.254/latest'], '')])
            ->get('https://example.com/', 1000, 2));
        self::assertCount(1, $this->calls);
    }

    public function test_redirect_is_revalidated(): void
    {
        $dns = ['example.com' => ['93.184.216.34']];
        foreach (['http://example.com/' => 'only https', 'https://a:b@example.com/' => 'credentials', 'file:///etc/passwd' => 'only https'] as $loc => $reason) {
            self::refusedWith($reason, fn () => $this->fetcher($dns, [new FetchResult(307, ['location' => $loc], '')])
                ->get('https://example.com/', 1000, 2));
        }
    }

    public function test_more_than_three_redirects_are_refused(): void
    {
        $hop = new FetchResult(302, ['location' => '/next'], '');
        self::refusedWith('too many redirects', fn () => $this->fetcher(['example.com' => ['93.184.216.34']], [$hop, $hop, $hop, $hop, new FetchResult(200, [], 'x')])
            ->get('https://example.com/', 1000, 2));
        self::assertCount(4, $this->calls);
    }

    public function test_redirects_can_be_disabled(): void
    {
        // maxRedirects 0: a redirect with a Location is refused without a second request.
        $hop = new FetchResult(302, ['location' => 'https://example.com/elsewhere'], '');
        self::refusedWith('too many redirects', fn () => $this->fetcher(['example.com' => ['93.184.216.34']], [$hop, new FetchResult(200, [], 'x')])
            ->get('https://example.com/', 1000, 2, maxRedirects: 0));
        self::assertCount(1, $this->calls);

        // A plain response is returned as usual.
        $r = $this->fetcher(['example.com' => ['93.184.216.34']], [new FetchResult(200, [], 'ok')])
            ->get('https://example.com/', 1000, 2, maxRedirects: 0);
        self::assertSame('ok', $r->body);
    }

    public function test_three_redirects_are_followed(): void
    {
        $hop = new FetchResult(308, ['location' => '/next'], '');
        $r = $this->fetcher(['example.com' => ['93.184.216.34']], [$hop, $hop, $hop, new FetchResult(200, [], 'done')])
            ->get('https://example.com/', 1000, 2);
        self::assertSame('done', $r->body);
        self::assertCount(4, $this->calls);
    }

    public function test_relative_redirect_is_resolved_and_repinned(): void
    {
        $dns = ['a.example' => ['93.184.216.34'], 'b.example' => ['93.184.216.35']];
        $r = $this->fetcher($dns, [
            new FetchResult(302, ['location' => '../c/d?q=1'], ''),
            new FetchResult(303, ['location' => '//b.example/x'], ''),
            new FetchResult(301, ['location' => 'y/./z'], ''),
            new FetchResult(200, [], 'ok'),
        ])->get('https://a.example/p/q/r', 1000, 2);
        self::assertSame('ok', $r->body);
        self::assertSame(
            ['https://a.example/p/q/r', 'https://a.example/p/c/d?q=1', 'https://b.example/x', 'https://b.example/y/z'],
            array_column($this->calls, 'url'),
        );
        self::assertSame(['93.184.216.34', '93.184.216.34', '93.184.216.35', '93.184.216.35'], array_column($this->calls, 'ip'));
    }

    public function test_redirect_without_location_is_returned_as_is(): void
    {
        $r = $this->fetcher(['example.com' => ['93.184.216.34']], [new FetchResult(302, [], 'moved')])->get('https://example.com/', 1000, 2);
        self::assertSame(302, $r->status);
    }

    public function test_body_over_max_bytes_is_refused(): void
    {
        self::refusedWith('response too large', fn () => $this->fetcher(['example.com' => ['93.184.216.34']], [new FetchResult(200, [], str_repeat('a', 1001))])
            ->get('https://example.com/', 1000, 2));
        $r = $this->fetcher(['example.com' => ['93.184.216.34']], [new FetchResult(200, [], str_repeat('a', 1000))])
            ->get('https://example.com/', 1000, 2);
        self::assertSame(1000, strlen($r->body));
    }

    public function test_sink_receives_the_body_and_counts_the_limit(): void
    {
        $sink = fopen('php://temp', 'w+');
        $r = $this->fetcher(['example.com' => ['93.184.216.34']], [new FetchResult(200, [], str_repeat('a', 1000))])
            ->get('https://example.com/', 1000, 2, false, 3, $sink);
        self::assertSame('', $r->body);
        rewind($sink);
        self::assertSame(str_repeat('a', 1000), stream_get_contents($sink));
        self::assertTrue($this->calls[0]['options']['sink'] !== null);

        $sink = fopen('php://temp', 'w+');
        self::refusedWith('response too large', fn () => $this->fetcher(['example.com' => ['93.184.216.34']], [new FetchResult(200, [], str_repeat('a', 1001))])
            ->get('https://example.com/', 1000, 2, false, 3, $sink));
    }

    public function test_redirect_body_is_not_written_to_the_sink(): void
    {
        $sink = fopen('php://temp', 'w+');
        $r = $this->fetcher(['example.com' => ['93.184.216.34']], [
            new FetchResult(302, ['location' => 'https://example.com/b'], 'redirect body'),
            new FetchResult(200, [], 'final'),
        ])->get('https://example.com/', 1000, 2, false, 3, $sink);
        self::assertSame(200, $r->status);
        rewind($sink);
        self::assertSame('final', stream_get_contents($sink));
    }

    public function test_curl_transport_reports_an_unwritable_sink_as_a_local_failure(): void
    {
        $dir = sys_get_temp_dir() . '/sf-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents("$dir/index.php", '<?php echo str_repeat("a", 5000);');
        $port = random_int(20000, 40000);
        $proc = proc_open(['php', '-S', "127.0.0.1:$port", '-t', $dir], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        try {
            if (!is_resource($proc)) {
                self::markTestSkipped('cannot start php -S');
            }
            for ($i = 0, $up = false; $i < 50 && !$up; $i++) {
                $c = @fsockopen('127.0.0.1', $port, $e, $m, 0.1);
                $up = $c !== false;
                $up ? fclose($c) : usleep(100_000);
            }
            if (!$up) {
                self::markTestSkipped('local server did not start');
            }
            $transport = new \ReflectionMethod(SafeFetcher::class, 'curlTransport');
            $readOnly = fopen(__FILE__, 'r');
            $thrown = null;
            try {
                $transport->invoke(null, "http://127.0.0.1:$port/", '127.0.0.1', $port, [
                    'host' => '127.0.0.1', 'max_bytes' => 100_000, 'timeout_ms' => 5000, 'allow_http' => true, 'sink' => $readOnly,
                ]);
            } catch (\RuntimeException $e) {
                $thrown = $e;
            }
            self::assertNotNull($thrown);
            self::assertNotInstanceOf(FetchRefused::class, $thrown);
        } finally {
            if (is_resource($proc)) {
                proc_terminate($proc);
                proc_close($proc);
            }
            @unlink("$dir/index.php");
            @rmdir($dir);
        }
    }

    public function test_time_budget_spans_all_redirects(): void
    {
        $slowHop = function (): FetchResult {
            usleep(1_100_000);
            return new FetchResult(302, ['location' => '/next'], '');
        };
        self::refusedWith('timed out', fn () => $this->fetcher(['example.com' => ['93.184.216.34']], [$slowHop, new FetchResult(200, [], 'late')])
            ->get('https://example.com/', 1000, 1));
        self::assertCount(1, $this->calls);
        self::assertLessThanOrEqual(1000, $this->calls[0]['options']['timeout_ms']);
    }

    public function test_real_network_fetch(): void
    {
        if (getenv('CHATCMS_NETWORK_TESTS') !== '1') {
            self::markTestSkipped('set CHATCMS_NETWORK_TESTS=1 to run');
        }
        $f = new SafeFetcher();
        $r = $f->get('https://example.com/', 200_000, 10);
        self::assertSame(200, $r->status);
        self::assertStringContainsString('text/html', $r->headers['content-type'] ?? '');
        self::refusedWith('response too large', fn () => $f->get('https://example.com/', 10, 10));
        self::refusedWith('private address', fn () => $f->get('https://127.0.0.1/', 1000, 5));
    }

    /** Characterization: which check refuses first when several would, and edge cases of each check. */
    public function test_refusal_order_and_edge_cases(): void
    {
        $dns = ['example.com' => ['93.184.216.34'], 'internal.test' => ['10.0.0.1'], 'junk.test' => [123, null], 'mixed.test' => ['::1', '93.184.216.34'], 'word.test' => ['93.184.216.34', 'localhost']];
        foreach ([
            '' => 'invalid url',
            'https://exa mple.com/' => 'invalid url',
            "https://example.com/\u{e9}" => 'invalid url',
            '//example.com/' => 'invalid url',
            'http://user:pw@example.com:0/' => 'only https',
            'HTTP://example.com/' => 'only https',
            'https://user@example.com:0/' => 'credentials',
            'https://user@internal.test/' => 'credentials',
            'https://:443/' => 'invalid url',
            'https://example.com:99999/' => 'invalid url',
            'https://[not-ip]/' => 'invalid url',
            'https://[127.0.0.1]/' => 'invalid url',
            'https://[fe80::1]/' => 'private address',
            'https://10.1.2.3/' => 'private address',
            'https://-bad.example/' => 'invalid url',
            'https://example.1/' => 'invalid url',
            'https://under_score.example/' => 'invalid url',
            'https://junk.test/' => 'could not resolve host',
            'https://mixed.test/' => 'private address',
            'https://word.test/' => 'private address',
        ] as $url => $reason) {
            self::refusedWith($reason, fn () => $this->fetcher($dns)->get($url, 1000, 2));
        }
        self::assertSame([], $this->calls);
    }

    /** Characterization: the URL that is fetched is rebuilt from the checked parts. */
    public function test_rebuilt_url_and_pin(): void
    {
        $dns = ['example.com' => ['93.184.216.34'], 'v6.example' => ['2606:4700::1111', '2606:4700::2222'], 'mixed.example' => ['2606:4700::1111', 7, '93.184.216.35', '93.184.216.36']];
        $cases = [
            ['HTTPS://EXAMPLE.COM', false, 'https://example.com/', '93.184.216.34', 443, 'example.com'],
            ['https://example.com:443?x=1&y#f', false, 'https://example.com:443/?x=1&y', '93.184.216.34', 443, 'example.com'],
            ['https://example.com/a?', false, 'https://example.com/a?', '93.184.216.34', 443, 'example.com'],
            ['http://example.com:8080/p', true, 'http://example.com:8080/p', '93.184.216.34', 8080, 'example.com'],
            ['https://v6.example/', false, 'https://v6.example/', '2606:4700::1111', 443, 'v6.example'],
            ['https://mixed.example/', false, 'https://mixed.example/', '93.184.216.35', 443, 'mixed.example'],
            ['https://[2606:4700::1111]:444/x', false, 'https://[2606:4700::1111]:444/x', '2606:4700::1111', 444, '[2606:4700::1111]'],
            ['https://93.184.216.34/', false, 'https://93.184.216.34/', '93.184.216.34', 443, '93.184.216.34'],
        ];
        foreach ($cases as [$url, $allowHttp, $fetched, $ip, $port, $host]) {
            $this->calls = [];
            $this->fetcher($dns, [new FetchResult(200, [], 'ok')])->get($url, 1000, 2, $allowHttp);
            self::assertSame($fetched, $this->calls[0]['url'], $url);
            self::assertSame($ip, $this->calls[0]['ip'], $url);
            self::assertSame($port, $this->calls[0]['port'], $url);
            self::assertSame($host, $this->calls[0]['options']['host'], $url);
        }
    }
}
