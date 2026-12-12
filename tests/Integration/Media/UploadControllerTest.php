<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Media;

use ChatCms\App;
use ChatCms\Auth\AuthStore;
use ChatCms\Auth\Http\Html;
use ChatCms\Config;
use ChatCms\Mcp\ActorResolver;
use ChatCms\Media\LocalStore;
use ChatCms\Media\MediaLibrary;
use ChatCms\Media\MediaLimits;
use ChatCms\Media\MediaProcessor;
use ChatCms\Media\MediaReferences;
use ChatCms\Media\MediaTypes;
use ChatCms\Media\DirectUploadController;
use ChatCms\Media\S3\StorageConfig;
use ChatCms\Media\UploadAnswers;
use ChatCms\Media\UploadController;
use ChatCms\Media\UploadTickets;
use ChatCms\Paths;
use ChatCms\Store\WriteLock;
use ChatCms\Tests\Support\FakeBucket;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\ImageFixtures;
use ChatCms\Tests\Support\TempSite;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\UploadedFile;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class UploadControllerTest extends TestCase
{
    private const ALICE = ['provider' => 'github', 'uid' => '7', 'client' => 'test'];
    private const BOB = ['provider' => 'github', 'uid' => '8', 'client' => 'test'];

    private TempSite $site;
    private FixedClock $clock;
    private App $app;
    private UploadTickets $tickets;
    private UploadController $c;
    private Psr17Factory $f;

    protected function setUp(): void
    {
        $this->site = TempSite::createDemo();
        $this->clock = new FixedClock('2026-12-04T10:00:00Z');
        $config = new Config('https://cms.example.com', false, 20, [
            ['provider' => 'github', 'id' => 7, 'name' => 'alice', 'role' => 'editor'],
        ]);
        $this->app = App::boot($this->site->paths, $config, $this->clock);
        $this->tickets = new UploadTickets(new AuthStore($this->site->paths, $this->clock), $this->clock);
        $limits = new MediaLimits($config, static fn (string $n): string => '-1', static fn (): array => ['webp' => true]);
        // The system pages ship with the code.
        $html = new Html(new Paths(dirname(__DIR__, 3) . '/app', '/nonexistent', '/nonexistent'));
        $this->c = new UploadController($this->tickets, new ActorResolver($config, $this->app->users), $this->app->media, $limits, $html);
        $this->f = new Psr17Factory();
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    private function raw(string $ticket, string $bytes): ServerRequestInterface
    {
        return $this->f->createServerRequest('POST', 'https://cms.example.com/upload?t=' . $ticket)
            ->withQueryParams(['t' => $ticket])
            ->withHeader('Content-Type', 'application/octet-stream')
            ->withBody($this->f->createStream($bytes));
    }

    private function multipart(string $ticket, ?UploadedFile $file): ServerRequestInterface
    {
        return $this->f->createServerRequest('POST', 'https://cms.example.com/upload?t=' . $ticket)
            ->withQueryParams(['t' => $ticket])
            ->withHeader('Content-Type', 'multipart/form-data; boundary=----x')
            ->withUploadedFiles($file === null ? [] : ['file' => $file]);
    }

    private function get(string $ticket): ServerRequestInterface
    {
        return $this->f->createServerRequest('GET', 'https://cms.example.com/upload?t=' . $ticket)->withQueryParams(['t' => $ticket]);
    }

    /** @return array<string, mixed> */
    private static function json(ResponseInterface $r): array
    {
        self::assertStringStartsWith('application/json', $r->getHeaderLine('Content-Type'));
        $data = json_decode((string) $r->getBody(), true);
        self::assertIsArray($data);
        return $data;
    }

    private function mediaCount(): int
    {
        return count($this->app->media->list());
    }

    public function test_raw_upload_creates_media(): void
    {
        $issued = $this->tickets->issue(self::ALICE, 'A red and blue square', 'hero image');
        $r = $this->c->receive($this->raw($issued['url_token'], ImageFixtures::jpeg(40, 20)));
        self::assertSame(201, $r->getStatusCode(), (string) $r->getBody());
        $body = self::json($r);
        self::assertSame('done', $body['status']);
        self::assertMatchesRegularExpression('/^m_[0-9a-f]{12}$/D', $body['media_id']);
        self::assertSame('no-store', $r->getHeaderLine('Cache-Control'));

        $status = $this->tickets->status($issued['upload_id']);
        self::assertSame('done', $status['status']);
        self::assertSame($body['media_id'], $status['media_id']);
        self::assertSame('A red and blue square', $this->app->media->list()[0]['alt']);
        self::assertFileExists($this->site->paths->media() . '/' . $body['media_id'] . '/original.jpg');

        // single use
        $r = $this->c->receive($this->raw($issued['url_token'], ImageFixtures::jpeg(40, 20)));
        self::assertSame(410, $r->getStatusCode());
        self::assertSame('expired', self::json($r)['status']);
    }

    public function test_multipart_file_name_is_kept(): void
    {
        $issued = $this->tickets->issue(self::ALICE, 'Annual report', 'download');
        $pdf = ImageFixtures::pdf();
        $file = new UploadedFile($this->f->createStream($pdf), strlen($pdf), UPLOAD_ERR_OK, 'Report.pdf', 'application/pdf');
        self::assertSame(201, $this->c->receive($this->multipart($issued['url_token'], $file))->getStatusCode());
        self::assertStringEndsWith('/report.pdf', $this->app->media->list()[0]['url']);
    }

    public function test_raw_file_name_header_is_kept(): void
    {
        $issued = $this->tickets->issue(self::ALICE, 'Annual report', 'download');
        $r = $this->c->receive($this->raw($issued['url_token'], ImageFixtures::pdf())->withHeader('X-File-Name', 'Annual%20Report.pdf'));
        self::assertSame(201, $r->getStatusCode(), (string) $r->getBody());
        self::assertStringEndsWith('/annual-report.pdf', $this->app->media->list()[0]['url']);
    }

    public function test_bad_file_name_header_is_ignored(): void
    {
        $issued = $this->tickets->issue(self::ALICE, 'Annual report', 'download');
        $r = $this->c->receive($this->raw($issued['url_token'], ImageFixtures::pdf())->withHeader('X-File-Name', '%C3%28'));
        self::assertSame(201, $r->getStatusCode(), (string) $r->getBody());
        self::assertStringEndsWith('/file.pdf', $this->app->media->list()[0]['url']);
    }

    public function test_multipart_upload_html(): void
    {
        $issued = $this->tickets->issue(self::ALICE, 'A red and blue square', 'hero image');
        $png = ImageFixtures::png(30, 30);
        $file = new UploadedFile($this->f->createStream($png), strlen($png), UPLOAD_ERR_OK, 'evil.svg', 'image/svg+xml');
        $r = $this->c->receive($this->multipart($issued['url_token'], $file));
        self::assertSame(201, $r->getStatusCode(), (string) $r->getBody());
        self::assertStringStartsWith('text/html', $r->getHeaderLine('Content-Type'));
        self::assertStringContainsString('Uploaded. You can go back to the chat.', (string) $r->getBody());
        self::assertSame('no-referrer', $r->getHeaderLine('Referrer-Policy'));
        $id = $this->tickets->status($issued['upload_id'])['media_id'];
        // the type comes from the content, never from the client's name or type
        self::assertFileExists($this->site->paths->media() . "/$id/original.png");
    }

    public function test_multipart_size_errors_and_missing_file(): void
    {
        $issued = $this->tickets->issue(self::ALICE, 'alt', 'purpose');
        $t = $issued['url_token'];

        $r = $this->c->receive($this->multipart($t, new UploadedFile($this->f->createStream(''), 0, UPLOAD_ERR_INI_SIZE)));
        self::assertSame(422, $r->getStatusCode());
        self::assertStringContainsString('too large', (string) $r->getBody());
        self::assertSame(['status' => 'rejected', 'reason' => 'too_large', 'attempts_left' => 2], $this->tickets->status($issued['upload_id']));

        // post_max_size exceeded: PHP drops the whole body, so no parts arrive at all
        $r = $this->c->receive($this->multipart($t, null)->withHeader('Content-Length', '999999999'));
        self::assertSame(422, $r->getStatusCode());
        self::assertSame('too_large', $this->tickets->status($issued['upload_id'])['reason']);

        $r = $this->c->receive($this->multipart($t, null));
        self::assertSame(422, $r->getStatusCode());
        self::assertSame(['status' => 'rejected', 'reason' => 'empty', 'attempts_left' => 0], $this->tickets->status($issued['upload_id']));
        self::assertStringContainsString('Ask the chat for a new one', (string) $r->getBody());
        self::assertSame(0, $this->mediaCount());
    }

    public function test_rejection_keeps_ticket_for_remaining_attempts(): void
    {
        $issued = $this->tickets->issue(self::ALICE, 'A red and blue square', 'hero image');
        $svg = '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><script>alert(1)</script></svg>';
        $r = $this->c->receive($this->raw($issued['url_token'], $svg));
        self::assertSame(422, $r->getStatusCode());
        $body = self::json($r);
        self::assertSame('rejected', $body['status']);
        self::assertSame('unsupported_type', $body['reason']);
        self::assertSame(2, $body['attempts_left']);
        self::assertNotSame('', $body['message']);
        self::assertSame(0, $this->mediaCount());

        $r = $this->c->receive($this->raw($issued['url_token'], ImageFixtures::jpeg(40, 20)));
        self::assertSame(201, $r->getStatusCode(), (string) $r->getBody());
        self::assertSame('done', $this->tickets->status($issued['upload_id'])['status']);
    }

    public function test_raw_body_over_the_limit_is_too_large(): void
    {
        $c = $this->controllerWithLimit(1000);
        $issued = $this->tickets->issue(self::ALICE, 'alt', 'purpose');
        $r = $c->receive($this->raw($issued['url_token'], str_repeat('x', 5000)));
        self::assertSame(422, $r->getStatusCode());
        self::assertSame('too_large', self::json($r)['reason']);
    }

    private function controllerWithLimit(int $maxBytes): UploadController
    {
        $config = new Config('https://cms.example.com', false, 20, [
            ['provider' => 'github', 'id' => 7, 'name' => 'alice', 'role' => 'editor'],
        ], [], null, ['max_bytes' => $maxBytes] + Config::MEDIA_DEFAULTS);
        $limits = new MediaLimits($config, static fn (string $n): string => '-1');
        $html = new Html(new Paths(dirname(__DIR__, 3) . '/app', '/nonexistent', '/nonexistent'));
        $p = $this->site->paths;
        $lib = new MediaLibrary($p, new LocalStore($p), new \ChatCms\Media\MediaUrl(), new MediaProcessor($limits), $this->app->draft, $this->app->manifests, $this->app->entries,
            new MediaReferences($p, $this->app->entries, $this->app->manifests), new WriteLock($p), $this->app->audit, $this->clock);
        return new UploadController($this->tickets, new ActorResolver($config, $this->app->users), $lib, $limits, $html);
    }

    /** A PDF of this size on disk, never held in memory. */
    private function bigPdf(int $bytes): string
    {
        $path = $this->site->root() . '/big-upload.pdf';
        file_put_contents($path, "%PDF-1.4\n");
        $h = fopen($path, 'r+');
        ftruncate($h, $bytes);
        fclose($h);
        return $path;
    }

    public function test_raw_upload_streams(): void
    {
        $c = $this->controllerWithLimit(60_000_000);
        $path = $this->bigPdf(50_000_000);
        $issued = $this->tickets->issue(self::ALICE, 'Big report', 'download');
        $r = $this->f->createServerRequest('POST', 'https://cms.example.com/upload?t=' . $issued['url_token'])
            ->withQueryParams(['t' => $issued['url_token']])
            ->withHeader('Content-Type', 'application/octet-stream')
            ->withHeader('Content-Length', '50000000')
            ->withHeader('X-File-Name', 'big.pdf')
            ->withBody($this->f->createStreamFromFile($path));
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $res = $c->receive($r);
        $growth = memory_get_peak_usage() - $before;
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        self::assertLessThan(16_000_000, $growth);
    }

    public function test_multipart_upload_streams(): void
    {
        $c = $this->controllerWithLimit(60_000_000);
        $path = $this->bigPdf(50_000_000);
        $issued = $this->tickets->issue(self::ALICE, 'Big report', 'download');
        $file = new UploadedFile($path, 50_000_000, UPLOAD_ERR_OK, 'big.pdf', 'application/pdf');
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $res = $c->receive($this->multipart($issued['url_token'], $file));
        $growth = memory_get_peak_usage() - $before;
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        self::assertLessThan(16_000_000, $growth);
    }

    public function test_short_body_is_refused(): void
    {
        $issued = $this->tickets->issue(self::ALICE, 'Report', 'download');
        $r = $this->raw($issued['url_token'], substr(ImageFixtures::pdf(), 0, 40))
            ->withHeader('Content-Length', '2000');
        $res = $this->c->receive($r);
        self::assertSame(422, $res->getStatusCode());
        $body = self::json($res);
        self::assertSame('empty', $body['reason']);
        self::assertStringContainsString('did not arrive completely', $body['message']);
        self::assertSame(0, $this->mediaCount());
        self::assertSame(['status' => 'rejected', 'reason' => 'empty', 'attempts_left' => 2], $this->tickets->status($issued['upload_id']));
    }

    public function test_disk_failure_gives_the_attempt_back_as_server_error(): void
    {
        $issued = $this->tickets->issue(self::ALICE, 'Report', 'download');
        $broken = $this->createStub(\Psr\Http\Message\StreamInterface::class);
        $broken->method('eof')->willReturn(false);
        $broken->method('read')->willThrowException(new \RuntimeException('disk'));
        $thrown = null;
        try {
            $this->c->receive($this->raw($issued['url_token'], '')->withBody($broken));
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }
        self::assertNotNull($thrown, 'expected the error to propagate');
        self::assertSame('server_error', $this->tickets->status($issued['upload_id'])['reason'] ?? null);
    }

    public function test_blank_alt_for_an_image_counts_as_a_rejection(): void
    {
        $issued = $this->tickets->issue(self::ALICE, '   ', 'purpose');
        $r = $this->c->receive($this->raw($issued['url_token'], ImageFixtures::jpeg(40, 20)));
        self::assertSame(422, $r->getStatusCode());
        $body = self::json($r);
        self::assertSame('invalid_alt', $body['reason']);
        self::assertSame(2, $body['attempts_left']);
        self::assertStringNotContainsString('/', $body['message']);
        self::assertSame(0, $this->mediaCount());
    }

    public function test_removed_user_is_refused(): void
    {
        $issued = $this->tickets->issue(self::BOB, 'alt', 'purpose');
        $r = $this->c->receive($this->raw($issued['url_token'], ImageFixtures::jpeg(40, 20)));
        self::assertSame(403, $r->getStatusCode());
        self::assertSame(0, $this->mediaCount());
        self::assertDirectoryDoesNotExist($this->site->paths->media() . '/m_');
        // not given back
        self::assertNull($this->tickets->peek($issued['url_token']));

        $issued = $this->tickets->issue(self::BOB, 'alt', 'purpose');
        $png = ImageFixtures::png(10, 10);
        $r = $this->c->receive($this->multipart($issued['url_token'], new UploadedFile($this->f->createStream($png), strlen($png), UPLOAD_ERR_OK)));
        self::assertSame(403, $r->getStatusCode());
        self::assertStringStartsWith('text/html', $r->getHeaderLine('Content-Type'));
        self::assertSame(0, $this->mediaCount());
    }

    public function test_upload_page_with_only_attachment_types(): void
    {
        $config = new Config('https://cms.example.com', false, 20, [
            ['provider' => 'github', 'id' => 7, 'name' => 'alice', 'role' => 'editor'],
        ], [], null, ['types' => ['pdf', 'csv']] + Config::MEDIA_DEFAULTS);
        $limits = new MediaLimits($config, static fn (string $n): string => '-1');
        $c = new UploadController($this->tickets, new ActorResolver($config, $this->app->users), $this->app->media, $limits, new Html(new Paths(dirname(__DIR__, 3) . '/app', '/nonexistent', '/nonexistent')));
        $issued = $this->tickets->issue(self::ALICE, 'Price list', 'download');
        $html = (string) $c->show($this->get($issued['url_token']))->getBody();
        self::assertStringContainsString('Accepted: a PDF, or a CSV file, up to', $html);
        self::assertStringContainsString('accept=".pdf,.csv"', $html);
        self::assertStringContainsString('data-types="a PDF, or a CSV file"', $html);
    }

    public function test_upload_page_and_raw_upload_with_a_listed_download(): void
    {
        $config = new Config('https://cms.example.com', false, 20, [
            ['provider' => 'github', 'id' => 7, 'name' => 'alice', 'role' => 'editor'],
        ], [], null, ['download_extensions' => ['ifc']] + Config::MEDIA_DEFAULTS);
        $app = App::boot($this->site->paths, $config, $this->clock);
        $limits = new MediaLimits($config, static fn (string $n): string => '-1');
        $c = new UploadController($this->tickets, new ActorResolver($config, $app->users), $app->media, $limits, new Html(new Paths(dirname(__DIR__, 3) . '/app', '/nonexistent', '/nonexistent')));

        $page = $this->tickets->issue(self::ALICE, 'Model', 'download');
        $html = (string) $c->show($this->get($page['url_token']))->getBody();
        self::assertSame(1, preg_match('/ accept="([^"]*)"/', $html, $accept), 'the page has an accept attribute');
        self::assertContains('.ifc', explode(',', $accept[1]));
        self::assertStringContainsString('&quot;ifc&quot;:&quot;application/octet-stream&quot;', $html);

        $ok = $this->tickets->issue(self::ALICE, 'Model', 'download');
        $r = $c->receive($this->raw($ok['url_token'], "ISO-10303-21;\nHEADER;\nENDSEC;\n")->withHeader('X-File-Name', 'model.ifc'));
        self::assertSame(201, $r->getStatusCode(), (string) $r->getBody());
        $id = self::json($r)['media_id'];
        self::assertStringStartsWith('/_files/', $app->media->get($id)['url']);

        $bad = $this->tickets->issue(self::ALICE, 'Model', 'download');
        $r = $c->receive($this->raw($bad['url_token'], "ISO-10303-21;\nHEADER;\nENDSEC;\n"));
        self::assertSame(422, $r->getStatusCode());
        self::assertSame('unsupported_type', self::json($r)['reason']);
    }

    public function test_removed_user_status_is_not_allowed(): void
    {
        $issued = $this->tickets->issue(self::BOB, 'alt', 'purpose');
        $this->c->receive($this->raw($issued['url_token'], ImageFixtures::jpeg(40, 20)));
        self::assertSame(['status' => 'rejected', 'reason' => 'not_allowed', 'attempts_left' => 0], $this->tickets->status($issued['upload_id']));
    }

    public function test_get_while_the_file_is_being_checked_shows_the_checking_page(): void
    {
        $issued = $this->tickets->issue(self::ALICE, 'A door', 'hero');
        $this->tickets->claim($issued['url_token']);
        $r = $this->c->show($this->get($issued['url_token']));
        self::assertSame(200, $r->getStatusCode());
        self::assertStringContainsString('data-processing="1"', (string) $r->getBody());
        self::assertStringContainsString('still being checked', (string) $r->getBody());
    }

    public function test_get_after_a_crashed_run_shows_the_form_again(): void
    {
        $issued = $this->tickets->issue(self::ALICE, 'A door', 'hero');
        $this->tickets->claim($issued['url_token']);
        $this->clock->advance('+' . (UploadTickets::PROCESSING_TIMEOUT + 1) . ' seconds');
        // the link time (15 minutes) has passed too: refused
        self::assertSame(410, $this->c->show($this->get($issued['url_token']))->getStatusCode());

        $long = $this->tickets->issue(self::ALICE, 'A door', 'hero');
        $store = new AuthStore($this->site->paths, $this->clock);
        $later = gmdate('Y-m-d\TH:i:s\Z', $this->clock->now()->getTimestamp() + 7200);
        $store->update('upload_tickets', $long['url_token'], static fn (?array $r): array => ['expires_at' => $later] + (array) $r, 7200);
        $this->tickets->claim($long['url_token']);
        $this->clock->advance('+' . (UploadTickets::PROCESSING_TIMEOUT + 1) . ' seconds');
        $r = $this->c->show($this->get($long['url_token']));
        self::assertSame(200, $r->getStatusCode());
        self::assertStringNotContainsString('data-processing', (string) $r->getBody());
        self::assertStringContainsString('name="file"', (string) $r->getBody());
        self::assertStringContainsString('<span id="attempts">2</span>', (string) $r->getBody());
    }

    public function test_get_page_and_expired_page(): void
    {
        $issued = $this->tickets->issue(self::ALICE, 'A "red" door', '<b>x</b>');
        $r = $this->c->show($this->get($issued['url_token']));
        self::assertSame(200, $r->getStatusCode());
        $html = (string) $r->getBody();
        self::assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $html);
        self::assertStringNotContainsString('<b>x</b>', $html);
        self::assertStringContainsString('A &quot;red&quot; door', $html);
        self::assertStringContainsString('enctype="multipart/form-data"', $html);
        self::assertStringContainsString('name="file"', $html);
        self::assertStringContainsString('method="post"', $html);
        self::assertStringContainsString('3', $html);
        self::assertStringContainsString('10 MB', $html);
        self::assertStringContainsString('PDF', $html);
        self::assertSame('no-store', $r->getHeaderLine('Cache-Control'));
        self::assertSame('no-referrer', $r->getHeaderLine('Referrer-Policy'));
        // peeking does not use the ticket up
        self::assertNotNull($this->tickets->peek($issued['url_token']));

        $this->clock->advance('+901 seconds');
        $r = $this->c->show($this->get($issued['url_token']));
        self::assertSame(410, $r->getStatusCode());
        self::assertStringContainsString('This upload link has expired or was already used. Ask the chat for a new one.', (string) $r->getBody());
        self::assertSame('no-store', $r->getHeaderLine('Cache-Control'));
        self::assertStringNotContainsString('<script', (string) $r->getBody());
        self::assertStringNotContainsString('script-src', $r->getHeaderLine('Content-Security-Policy'));

        foreach (['', 'nothex', str_repeat('a', 32)] as $bad) {
            self::assertSame(410, $this->c->show($this->get($bad))->getStatusCode());
        }
        self::assertSame(410, $this->c->show($this->f->createServerRequest('GET', 'https://cms.example.com/upload'))->getStatusCode());
    }

    public function test_upload_page_runs_only_its_own_inline_script(): void
    {
        $issued = $this->tickets->issue(self::ALICE, 'A red and blue square', 'hero image');
        $r = $this->c->show($this->get($issued['url_token']));
        $html = (string) $r->getBody();

        self::assertSame(1, preg_match_all('#<script>(.*?)</script>#s', $html, $m), 'exactly one inline script');
        $script = $m[1][0];
        self::assertSame(file_get_contents(dirname(__DIR__, 3) . '/app/templates-system/upload.js'), $script);
        $hash = base64_encode(hash('sha256', $script, true));
        self::assertSame(
            "default-src 'none'; script-src 'sha256-$hash'; connect-src 'self'; img-src blob:; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'",
            $r->getHeaderLine('Content-Security-Policy'),
        );
        // What the script needs to check a file before sending it, from the server's own list; the form still
        // works without it.
        self::assertStringContainsString('data-max-bytes="10000000"', $html);
        $types = new MediaTypes(Config::MEDIA_DEFAULTS['types']);
        self::assertStringContainsString('accept="' . $types->accept() . '"', $html);
        self::assertStringContainsString('data-extensions="' . htmlspecialchars(json_encode($types->fileExtensions(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)) . '"', $html);
        self::assertStringContainsString('data-types="' . $types->describe() . '"', $html);
        self::assertStringNotContainsString('JPEG', $script, 'the script takes the list from the page');
        self::assertStringContainsString('action="/upload?t=' . $issued['url_token'] . '"', $html);
    }

    public function test_system_pages_inline_the_system_stylesheet(): void
    {
        $css = file_get_contents(dirname(__DIR__, 3) . '/app/templates-system/system.css');
        self::assertIsString($css);
        $issued = $this->tickets->issue(self::ALICE, 'A red and blue square', 'hero image');
        self::assertStringContainsString('<style>' . $css . '</style>', (string) $this->c->show($this->get($issued['url_token']))->getBody());
        self::assertStringContainsString('<style>' . $css . '</style>', (string) $this->c->show($this->get(str_repeat('a', 32)))->getBody());
    }

    public function test_result_pages_run_no_script(): void
    {
        $issued = $this->tickets->issue(self::ALICE, 'A red and blue square', 'hero image');
        $png = ImageFixtures::png(30, 30);
        $file = new UploadedFile($this->f->createStream($png), strlen($png), UPLOAD_ERR_OK, 'a.png', 'image/png');
        $r = $this->c->receive($this->multipart($issued['url_token'], $file));
        self::assertSame(201, $r->getStatusCode());
        self::assertStringNotContainsString('<script', (string) $r->getBody());
        self::assertStringNotContainsString('script-src', $r->getHeaderLine('Content-Security-Policy'));
    }

    public function test_second_post_while_processing_is_409(): void
    {
        $issued = $this->tickets->issue(self::ALICE, 'A red and blue square', 'hero image');
        self::assertIsArray($this->tickets->claim($issued['url_token']));
        $r = $this->c->receive($this->raw($issued['url_token'], ImageFixtures::jpeg(40, 20)));
        self::assertSame(409, $r->getStatusCode());
        self::assertSame(['status' => 'processing', 'message' => 'This file is still being checked.'], self::json($r));
        self::assertSame(0, $this->mediaCount());
        self::assertSame(['status' => 'processing', 'attempts_left' => 3], $this->tickets->status($issued['upload_id']));

        $html = $this->c->receive($this->multipart($issued['url_token'], new UploadedFile('x', 1, UPLOAD_ERR_OK, 'a.jpg', 'image/jpeg')));
        self::assertSame(409, $html->getStatusCode());
        self::assertStringContainsString('This file is still being checked.', (string) $html->getBody());
        self::assertSame(0, $this->mediaCount());
    }

    private function statusRequest(string $ticket): ServerRequestInterface
    {
        return $this->f->createServerRequest('GET', 'https://cms.example.com/upload/status?t=' . $ticket)->withQueryParams(['t' => $ticket]);
    }

    public function test_status_route(): void
    {
        $issued = $this->tickets->issue(self::ALICE, 'A red and blue square', 'hero image');
        $t = $issued['url_token'];
        $r = $this->c->status($this->statusRequest($t));
        self::assertSame(200, $r->getStatusCode());
        self::assertSame('no-store', $r->getHeaderLine('Cache-Control'));
        self::assertSame(['status' => 'waiting', 'attempts_left' => 3], self::json($r));

        $this->c->receive($this->raw($t, 'not an image at all'));
        self::assertSame(['status' => 'rejected', 'reason' => 'unsupported_type', 'attempts_left' => 2], self::json($this->c->status($this->statusRequest($t))));

        self::assertSame(201, $this->c->receive($this->raw($t, ImageFixtures::jpeg(40, 20)))->getStatusCode());
        $done = self::json($this->c->status($this->statusRequest($t)));
        self::assertSame('done', $done['status']);
        self::assertMatchesRegularExpression('/^m_/', $done['media_id']);
    }

    public function test_post_upload_is_refused_in_direct_mode(): void
    {
        $config = new Config('https://cms.example.com', false, 20, [
            ['provider' => 'github', 'id' => 7, 'name' => 'alice', 'role' => 'editor'],
        ]);
        $html = new Html(new Paths(dirname(__DIR__, 3) . '/app', '/nonexistent', '/nonexistent'));
        $limits = new MediaLimits($config, static fn (string $n): string => '-1');
        $c = new UploadController($this->tickets, new ActorResolver($config, $this->app->users), $this->app->media, $limits, $html, direct: true, baseUrl: 'https://cms.example.com');
        $issued = $this->tickets->issue(self::ALICE, 'A red and blue square', 'hero image');
        $t = $issued['url_token'];

        $r = $c->receive($this->raw($t, ImageFixtures::jpeg(40, 20)));
        self::assertSame(400, $r->getStatusCode());
        $body = self::json($r);
        self::assertSame(['refused', 'use_direct_upload'], [$body['status'], $body['reason']]);
        self::assertNotSame('', $body['message']);
        self::assertSame([
            "POST https://cms.example.com/upload/direct?t=$t",
            'PUT the file to put_url',
            "POST https://cms.example.com/upload/complete?t=$t",
        ], $body['steps']);

        $png = ImageFixtures::png(10, 10);
        $r = $c->receive($this->multipart($t, new UploadedFile($this->f->createStream($png), strlen($png), UPLOAD_ERR_OK, 'a.png', 'image/png')));
        self::assertSame(400, $r->getStatusCode());
        self::assertStringStartsWith('text/html', $r->getHeaderLine('Content-Type'));
        // A person gets a plain sentence, not the agents' steps.
        $page = (string) $r->getBody();
        self::assertStringContainsString(htmlspecialchars(UploadController::USE_THE_PAGE, ENT_QUOTES), $page);
        self::assertStringContainsString('nothing was kept and no attempt was used', UploadController::USE_THE_PAGE);
        self::assertStringNotContainsString('/upload/direct', $page);

        // A missing or unknown ticket is gone, as in every other mode.
        foreach (['nope', str_repeat('a', 32)] as $bad) {
            $r = $c->receive($this->raw($bad, ImageFixtures::jpeg(40, 20)));
            self::assertSame(410, $r->getStatusCode(), $bad);
            self::assertSame('expired', self::json($r)['status']);
            $r = $c->receive($this->multipart($bad, new UploadedFile($this->f->createStream($png), strlen($png), UPLOAD_ERR_OK, 'a.png', 'image/png')));
            self::assertSame(410, $r->getStatusCode(), $bad);
            self::assertStringStartsWith('text/html', $r->getHeaderLine('Content-Type'));
        }

        self::assertSame(0, $this->mediaCount());
        self::assertSame(['status' => 'waiting', 'attempts_left' => 3], $this->tickets->status($issued['upload_id']));
        self::assertSame(3, $this->tickets->peek($t)['attempts_left'] ?? null, 'not claimed');
    }

    public function test_direct_routes_do_not_exist_otherwise(): void
    {
        $html = new Html(new Paths(dirname(__DIR__, 3) . '/app', '/nonexistent', '/nonexistent'));
        $storages = [
            'no storage' => null,
            'local storage, direct access' => new StorageConfig('local', 'https://s3.example.com', 'eu-central-1', 'media-bucket', 'AKIAEXAMPLEACCESS1', 'secretExampleKey0123456789', access: 'direct'),
            'server mode' => new StorageConfig('s3', 'https://s3.example.com', 'eu-central-1', 'media-bucket', 'AKIAEXAMPLEACCESS1', 'secretExampleKey0123456789'),
        ];
        foreach ($storages as $label => $storage) {
            $bucket = new FakeBucket();
            $config = new Config('https://cms.example.com', false, 20, [
                ['provider' => 'github', 'id' => 7, 'name' => 'alice', 'role' => 'editor'],
            ], [], null, Config::MEDIA_DEFAULTS, storage: $storage);
            $app = App::boot($this->site->paths, $config, $this->clock, null, $bucket);
            $c = new DirectUploadController($this->tickets, new ActorResolver($config, $app->users), $app->media, new MediaLimits($config),
                $app->directStore(), new UploadAnswers($this->tickets, $html), $this->clock);
            $issued = $this->tickets->issue(self::ALICE, 'A file', 'test');
            $t = $issued['url_token'];
            $request = $this->f->createServerRequest('POST', 'https://cms.example.com/upload/direct?t=' . $t)->withQueryParams(['t' => $t])->withHeader('X-File-Size', '100');
            $complete = $this->f->createServerRequest('POST', 'https://cms.example.com/upload/complete?t=' . $t)->withQueryParams(['t' => $t]);
            foreach ([$c->request($request), $c->complete($complete)] as $r) {
                self::assertSame(404, $r->getStatusCode(), $label);
                self::assertSame(['status' => 'refused', 'reason' => 'not_direct'], self::json($r), $label);
            }
            self::assertSame([], $bucket->signed, "$label: no link is signed");
            self::assertSame(['status' => 'waiting', 'attempts_left' => 3], $this->tickets->status($issued['upload_id']), $label);
        }
    }

    public function test_status_unknown_ticket_is_410(): void
    {
        $r = $this->c->status($this->statusRequest(str_repeat('b', 32)));
        self::assertSame(410, $r->getStatusCode());
        self::assertSame('expired', self::json($r)['status']);
        self::assertSame('no-store', $r->getHeaderLine('Cache-Control'));
        self::assertSame(410, $this->c->status($this->statusRequest('nope'))->getStatusCode());
    }

    /** A controller for a site whose media storage is $storage, wired as public_html/index.php does. */
    private function controllerFor(?StorageConfig $storage): UploadController
    {
        $config = new Config('https://cms.example.com', false, 20, [
            ['provider' => 'github', 'id' => 7, 'name' => 'alice', 'role' => 'editor'],
        ], [], null, Config::MEDIA_DEFAULTS, storage: $storage);
        $html = new Html(new Paths(dirname(__DIR__, 3) . '/app', '/nonexistent', '/nonexistent'));
        return new UploadController($this->tickets, new ActorResolver($config, $this->app->users), $this->app->media, new MediaLimits($config), $html,
            $config->storage?->isDirect() === true, $config->baseUrl, $config->uploadOrigins());
    }

    private static function directStorage(): StorageConfig
    {
        return new StorageConfig('s3', 'https://s3.example.com', 'eu-central-1', 'b', 'AKIAEXAMPLEACCESS1', 'secretExampleKey0123456789',
            publicUrl: 'https://cdn.example.com', access: 'direct');
    }

    public function test_the_direct_page_needs_javascript(): void
    {
        $t = $this->tickets->issue(self::ALICE, 'A red and blue square', 'hero image')['url_token'];
        $page = (string) $this->controllerFor(self::directStorage())->show($this->get($t))->getBody();
        self::assertStringContainsString('<noscript><p>This site needs JavaScript to upload a file. Turn it on for this page, or ask the chat to upload the file for you.</p></noscript>', $page);
        self::assertMatchesRegularExpression('#<form id="upload" [^>]* data-direct="1" hidden>#', $page);

        // Every other page is as before: no noscript, a visible form.
        foreach ([$this->c, $this->controllerFor(new StorageConfig('s3', 'https://s3.example.com', 'eu-central-1', 'b', 'AKIAEXAMPLEACCESS1', 'secretExampleKey0123456789'))] as $c) {
            $page = (string) $c->show($this->get($t))->getBody();
            self::assertStringNotContainsString('noscript', $page);
            self::assertDoesNotMatchRegularExpression('#<form [^>]*data-direct#', $page);
            self::assertMatchesRegularExpression('#<form id="upload" [^>]*data-types="[^"]*">#', $page);
        }
    }

    public function test_the_direct_page_may_connect_to_the_bucket(): void
    {
        $t = $this->tickets->issue(self::ALICE, 'A red and blue square', 'hero image')['url_token'];
        $csp = $this->controllerFor(self::directStorage())->show($this->get($t))->getHeaderLine('Content-Security-Policy');
        self::assertStringContainsString("; connect-src 'self' https://b.s3.example.com; img-src blob:;", $csp);

        $server = $this->controllerFor(new StorageConfig('s3', 'https://s3.example.com', 'eu-central-1', 'b', 'AKIAEXAMPLEACCESS1', 'secretExampleKey0123456789'));
        self::assertStringContainsString("; connect-src 'self'; img-src blob:;", $server->show($this->get($t))->getHeaderLine('Content-Security-Policy'));
        // Pages other than the upload form never get the bucket, also in direct mode.
        $gone = $this->controllerFor(self::directStorage())->show($this->get(str_repeat('a', 32)));
        self::assertStringNotContainsString('s3.example.com', $gone->getHeaderLine('Content-Security-Policy'));
    }
}
