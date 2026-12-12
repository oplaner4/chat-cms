<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Media;

use ChatCms\Auth\FetchResult;
use ChatCms\Auth\SafeFetcher;
use ChatCms\Config;
use ChatCms\Error\FetchRefused;
use ChatCms\Error\MediaRejected;
use ChatCms\Media\MediaImporter;
use ChatCms\Media\MediaLibrary;
use ChatCms\Media\MediaLimits;
use ChatCms\Media\MediaProcessor;
use ChatCms\Media\MediaReferences;
use ChatCms\Tests\Support\Actors;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\ImageFixtures;
use ChatCms\Tests\Support\SiteServices;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class MediaImporterTest extends TestCase
{
    private TempSite $site;
    private SiteServices $s;
    private int $transportCalls = 0;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
        $this->s = new SiteServices($this->site, new FixedClock('2026-12-04T10:00:00Z'));
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    /** @param list<string> $ips */
    private function importer(\Closure $transport, bool $allowHttp = false, array $ips = ['93.184.216.34']): MediaImporter
    {
        $config = new Config('https://example.com', false, 20, [], [], null, ['allow_http_import' => $allowHttp] + Config::MEDIA_DEFAULTS);
        $limits = new MediaLimits($config, static fn (string $n): string => '-1', static fn (): array => ['webp' => true]);
        $p = $this->site->paths;
        $refs = new MediaReferences($p, $this->s->entries, $this->s->manifests);
        $lib = new MediaLibrary($p, new \ChatCms\Media\LocalStore($p), new \ChatCms\Media\MediaUrl(), new MediaProcessor($limits), $this->s->draft, $this->s->manifests, $this->s->entries, $refs, $this->s->writeLock, $this->s->audit, $this->s->clock);
        $counting = function (string $u, string $ip, int $port, array $o) use ($transport): FetchResult {
            $this->transportCalls++;
            return $transport($u, $ip, $port, $o);
        };
        return new MediaImporter(new SafeFetcher(static fn (string $h): array => $ips, $counting), $lib, $limits, $config);
    }

    private static function ok(string $body, string $type = 'image/png'): \Closure
    {
        return static fn (): FetchResult => new FetchResult(200, ['content-type' => $type], $body);
    }

    public function test_imports_public_image(): void
    {
        $r = $this->importer(self::ok(ImageFixtures::png(100, 50)))->import(Actors::editor(), 'https://example.com/a/pic.png?token=secret', 'A pic');
        self::assertMatchesRegularExpression('/^m_[0-9a-f]{12}$/', $r->id);
        self::assertFileExists($this->site->paths->media() . "/{$r->id}/original.png");
        $row = $this->s->audit->read(1)[0];
        self::assertSame('media.add', $row['action']);
        self::assertSame('import', $row['details']['source']);
        self::assertSame('example.com', $row['details']['host']);
        self::assertStringNotContainsString('secret', json_encode($row));
        self::assertStringNotContainsString('pic.png', json_encode($row));
    }

    public function test_import_streams_to_disk(): void
    {
        $path = $this->site->root() . '/big-import.pdf';
        file_put_contents($path, "%PDF-1.4\n");
        $h = fopen($path, 'r+');
        ftruncate($h, 30_000_000);
        fclose($h);
        $config = new Config('https://example.com', false, 20, [], [], null, ['max_bytes' => 40_000_000] + Config::MEDIA_DEFAULTS);
        $limits = new MediaLimits($config, static fn (string $n): string => '-1', static fn (): array => ['webp' => true]);
        $p = $this->site->paths;
        $refs = new MediaReferences($p, $this->s->entries, $this->s->manifests);
        $lib = new MediaLibrary($p, new \ChatCms\Media\LocalStore($p), new \ChatCms\Media\MediaUrl(), new MediaProcessor($limits), $this->s->draft, $this->s->manifests, $this->s->entries, $refs, $this->s->writeLock, $this->s->audit, $this->s->clock);
        $transport = static function (string $u, string $ip, int $port, array $o) use ($path): FetchResult {
            $in = fopen($path, 'rb');
            stream_copy_to_stream($in, $o['sink']);
            fclose($in);
            return new FetchResult(200, ['content-type' => 'application/pdf'], '');
        };
        $importer = new MediaImporter(new SafeFetcher(static fn (string $h): array => ['93.184.216.34'], $transport), $lib, $limits, $config);
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $r = $importer->import(Actors::editor(), 'https://example.com/big.pdf', '');
        self::assertLessThan(16_000_000, memory_get_peak_usage() - $before);
        self::assertFileExists($this->site->paths->media() . "/{$r->id}/big.pdf");
    }

    public function test_timeout_scales_with_the_limit(): void
    {
        self::assertSame(20, MediaImporter::timeoutFor(10_000_000));
        self::assertSame(600, MediaImporter::timeoutFor(2_000_000_000));
    }

    public function test_imported_pdf_is_named_from_the_url(): void
    {
        $r = $this->importer(self::ok(ImageFixtures::pdf(), 'application/pdf'))->import(Actors::editor(), 'https://example.com/docs/Price%20List.pdf', '');
        self::assertFileExists($this->site->paths->media() . "/{$r->id}/price-list.pdf");
    }

    public function test_refuses_private_address(): void
    {
        try {
            $this->importer(self::ok('x'), false, ['10.0.0.5'])->import(Actors::editor(), 'https://internal.example/x.png', 'x');
            self::fail('expected FetchRefused');
        } catch (FetchRefused $e) {
            self::assertSame('private address', $e->reason);
        }
        self::assertSame(0, $this->transportCalls);
        self::assertSame([], $this->s->audit->read());
    }

    public function test_http_only_when_enabled(): void
    {
        try {
            $this->importer(self::ok(ImageFixtures::png(10, 10)))->import(Actors::editor(), 'http://example.com/a.png', 'x');
            self::fail('expected FetchRefused');
        } catch (FetchRefused $e) {
            self::assertSame('only https', $e->reason);
        }
        $r = $this->importer(self::ok(ImageFixtures::png(10, 10)), true)->import(Actors::editor(), 'http://example.com/a.png', 'x');
        self::assertNotSame('', $r->id);
    }

    public function test_non_200_and_oversize(): void
    {
        try {
            $this->importer(static fn (): FetchResult => new FetchResult(404, [], 'nope'))->import(Actors::editor(), 'https://example.com/a.png', 'x');
            self::fail('expected FetchRefused');
        } catch (FetchRefused $e) {
            self::assertStringContainsString('404', $e->getMessage());
        }
        try {
            $this->importer(static fn () => throw new FetchRefused(FetchRefused::TOO_LARGE))->import(Actors::editor(), 'https://example.com/a.png', 'x');
            self::fail('expected MediaRejected');
        } catch (MediaRejected $e) {
            self::assertSame('too_large', $e->reason);
        }
        // a body over the limit that the transport did not stop is caught by the fetcher itself
        try {
            $this->importer(self::ok(str_repeat('a', 10_000_001)))->import(Actors::editor(), 'https://example.com/a.png', 'x');
            self::fail('expected MediaRejected');
        } catch (MediaRejected $e) {
            self::assertSame('too_large', $e->reason);
        }
        // other refusals are not turned into too_large
        try {
            $this->importer(static fn () => throw new FetchRefused('timed out'))->import(Actors::editor(), 'https://example.com/a.png', 'x');
            self::fail('expected FetchRefused');
        } catch (FetchRefused $e) {
            self::assertSame('timed out', $e->reason);
        }
    }

    public function test_html_page_is_not_an_image(): void
    {
        try {
            $this->importer(self::ok('<html><body>hi</body></html>', 'text/html'))->import(Actors::editor(), 'https://example.com/', 'x');
            self::fail('expected MediaRejected');
        } catch (MediaRejected $e) {
            self::assertSame('unsupported_type', $e->reason);
        }
    }
}
