<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Media;

use ChatCms\App;
use ChatCms\Auth\AuthStore;
use ChatCms\Auth\Http\Html;
use ChatCms\Config;
use ChatCms\Mcp\ActorResolver;
use ChatCms\Media\DirectUploadController;
use ChatCms\Media\MediaLimits;
use ChatCms\Media\S3\StorageConfig;
use ChatCms\Media\S3\StorageError;
use ChatCms\Media\UploadAnswers;
use ChatCms\Media\UploadController;
use ChatCms\Media\UploadTickets;
use ChatCms\Paths;
use ChatCms\Tests\Support\FakeBucket;
use ChatCms\Tests\Support\FileFixtures;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\ImageFixtures;
use ChatCms\Tests\Support\TempSite;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** The three steps of a `direct` mode upload (request a link, PUT, complete), on FakeBuckets. */
final class DirectUploadControllerTest extends TestCase
{
    private const array ALICE = ['provider' => 'github', 'uid' => '7', 'client' => 'test'];
    private const array BOB = ['provider' => 'github', 'uid' => '8', 'client' => 'test'];
    private const string ACCESS_KEY = 'AKIAEXAMPLEACCESS1';
    private const string SECRET_KEY = 'secretExampleKey/With+Chars0123456789';

    private TempSite $site;
    private FixedClock $clock;
    private FakeBucket $public;
    private FakeBucket $private;
    private App $app;
    private UploadTickets $tickets;
    private DirectUploadController $c;
    private UploadController $upload;
    private Psr17Factory $f;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
        $this->clock = new FixedClock('2026-12-12T10:00:00Z');
        $this->public = new FakeBucket('media-bucket');
        $this->private = new FakeBucket('media-private');
        $this->public->peers = ['media-private' => $this->private];
        $this->private->peers = ['media-bucket' => $this->public];
        $this->f = new Psr17Factory();
        $this->tickets = new UploadTickets(new AuthStore($this->site->paths, $this->clock), $this->clock);
        $this->boot();
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    /** @param list<string> $downloads */
    private function boot(array $downloads = []): void
    {
        $storage = new StorageConfig('s3', 'https://s3.example.com', 'eu-central-1', 'media-bucket', self::ACCESS_KEY, self::SECRET_KEY,
            publicUrl: 'https://cdn.example.com', access: 'direct', privateBucket: 'media-private');
        $media = ['max_bytes' => 5_000_000_000, 'types' => ['jpeg', 'png', 'webp', 'gif', 'pdf', 'docx'], 'download_extensions' => $downloads] + Config::MEDIA_DEFAULTS;
        $config = new Config('https://cms.example.com', false, 20, [
            ['provider' => 'github', 'id' => 7, 'name' => 'alice', 'role' => 'editor'],
        ], [], null, $media, storage: $storage);
        $this->app = App::boot($this->site->paths, $config, $this->clock, null, $this->public, $this->private);
        $html = new Html(new Paths(dirname(__DIR__, 3) . '/app', '/nonexistent', '/nonexistent'));
        $limits = new MediaLimits($config);
        $actors = new ActorResolver($config, $this->app->users);
        $this->c = new DirectUploadController($this->tickets, $actors, $this->app->media, $limits, $this->app->directStore(),
            new UploadAnswers($this->tickets, $html), $this->clock);
        $this->upload = new UploadController($this->tickets, $actors, $this->app->media, $limits, $html);
    }

    private function requestLink(string $ticket, ?string $size, ?string $name = null): ServerRequestInterface
    {
        $r = $this->f->createServerRequest('POST', 'https://cms.example.com/upload/direct?t=' . $ticket)->withQueryParams(['t' => $ticket]);
        $r = $size === null ? $r : $r->withHeader('X-File-Size', $size);
        return $name === null ? $r : $r->withHeader('X-File-Name', $name);
    }

    private function completeRequest(string $ticket): ServerRequestInterface
    {
        return $this->f->createServerRequest('POST', 'https://cms.example.com/upload/complete?t=' . $ticket)->withQueryParams(['t' => $ticket]);
    }

    /** @return array<string, mixed> */
    private static function json(ResponseInterface $r): array
    {
        self::assertStringStartsWith('application/json', $r->getHeaderLine('Content-Type'));
        self::assertSame('no-store', $r->getHeaderLine('Cache-Control'));
        $data = json_decode((string) $r->getBody(), true);
        self::assertIsArray($data);
        return $data;
    }

    /** Step 1: a link for $bytes; returns the answer and the key it was signed for. */
    private function link(string $ticket, string $bytes, ?string $name = null): array
    {
        $r = $this->c->request($this->requestLink($ticket, (string) strlen($bytes), $name));
        self::assertSame(200, $r->getStatusCode(), (string) $r->getBody());
        $signed = $this->private->signed[count($this->private->signed) - 1];
        return [self::json($r), $signed['key']];
    }

    /** Step 2, as the client does it: a PUT to the key of the signed link. */
    private function put(string $key, string $bytes): void
    {
        $this->private->put($key, $bytes, 'application/octet-stream');
    }

    /** @return list<string> */
    private function incoming(): array
    {
        return array_values(array_filter(
            [...array_keys($this->private->objects), ...array_keys($this->public->objects)],
            static fn (string $k): bool => str_starts_with($k, 'incoming/'),
        ));
    }

    private function mediaCount(): int
    {
        return count($this->app->media->list());
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function files(): iterable
    {
        yield 'a JPEG' => [ImageFixtures::jpeg(40, 20), 'photo.jpg', []];
        yield 'a PDF' => [ImageFixtures::pdf(), 'Report.pdf', []];
        yield 'a DOCX' => [FileFixtures::docx(), 'Letter.docx', []];
        yield 'a listed download' => ["ISO-10303-21;\nHEADER;\nENDSEC;\n", 'model.ifc', ['ifc']];
    }

    /** @param list<string> $downloads */
    #[DataProvider('files')]
    public function test_the_three_steps_store_a_file(string $bytes, string $name, array $downloads): void
    {
        $this->boot($downloads);
        $issued = $this->tickets->issue(self::ALICE, 'A file', 'test');
        [$answer, $key] = $this->link($issued['url_token'], $bytes, rawurlencode($name));
        self::assertSame('ready', $answer['status']);
        self::assertSame($this->private->signed[0]['key'], $key);
        self::assertStringStartsWith('https://fake.invalid/media-private/incoming/', $answer['put_url']);
        self::assertSame(['Content-Type' => 'application/octet-stream'], $answer['headers']);
        self::assertSame('2026-12-12T10:15:00Z', $answer['expires_at']);

        $this->put($key, $bytes);
        $r = $this->c->complete($this->completeRequest($issued['url_token']));
        self::assertSame(201, $r->getStatusCode(), (string) $r->getBody());
        $body = self::json($r);
        self::assertSame('done', $body['status']);
        self::assertMatchesRegularExpression('/^m_[0-9a-f]{12}$/D', $body['media_id']);
        $status = $this->tickets->status($issued['upload_id']);
        self::assertSame('done', $status['status']);
        self::assertSame($body['media_id'], $status['media_id']);
        self::assertSame([], $this->incoming());
        self::assertNotNull($this->app->media->get($body['media_id']));
    }

    public function test_the_link_is_signed_for_the_announced_size(): void
    {
        $issued = $this->tickets->issue(self::ALICE, 'A file', 'test');
        $this->link($issued['url_token'], ImageFixtures::pdf());
        self::assertCount(1, $this->private->signed);
        $signed = $this->private->signed[0];
        self::assertSame('PUT', $signed['method']);
        self::assertSame(strlen(ImageFixtures::pdf()), $signed['size']);
        self::assertSame(900, $signed['ttl']);
        self::assertStringStartsWith('incoming/' . $issued['upload_id'] . '/', $signed['key']);
        self::assertSame([], $this->public->signed);
        // asking for a link uses no attempt
        self::assertSame(['status' => 'waiting', 'attempts_left' => 3], $this->tickets->status($issued['upload_id']));
    }

    public function test_the_link_lives_as_long_as_the_file_needs(): void
    {
        foreach ([[812_345_678, 900], [3_000_000_000, 3000]] as [$size, $ttl]) {
            $issued = $this->tickets->issue(self::ALICE, 'A file', 'test');
            $r = $this->c->request($this->requestLink($issued['url_token'], (string) $size));
            self::assertSame(200, $r->getStatusCode(), (string) $r->getBody());
            $signed = $this->private->signed[count($this->private->signed) - 1];
            self::assertSame($ttl, $signed['ttl'], (string) $size);
            self::assertSame($size, $signed['size']);
            $end = gmdate('Y-m-d\TH:i:s\Z', $this->clock->now()->getTimestamp() + $ttl);
            self::assertSame($end, self::json($r)['expires_at']);
            self::assertSame($end, $this->tickets->peek($issued['url_token'])['expires_at'] ?? null, 'the ticket lives as long as the link');
        }
    }

    public function test_a_file_above_the_limit_gets_no_link(): void
    {
        $issued = $this->tickets->issue(self::ALICE, 'A file', 'test');
        $r = $this->c->request($this->requestLink($issued['url_token'], '5000000001'));
        self::assertSame(422, $r->getStatusCode());
        $body = self::json($r);
        self::assertSame('refused', $body['status']);
        self::assertSame('too_large', $body['reason']);
        self::assertStringContainsString('This file is too large; the limit is', $body['message']);

        $r = $this->c->request($this->requestLink($issued['url_token'], '0'));
        self::assertSame(422, $r->getStatusCode());
        self::assertSame('empty', self::json($r)['reason']);

        foreach ([null, '', 'abc', '-5', '1e9', '12a'] as $bad) {
            $r = $this->c->request($this->requestLink($issued['url_token'], $bad));
            self::assertSame(400, $r->getStatusCode(), var_export($bad, true));
            $body = self::json($r);
            self::assertSame(['refused', 'bad_request'], [$body['status'], $body['reason']]);
            self::assertNotSame('', $body['message']);
        }
        self::assertSame([], $this->private->signed);
        self::assertSame([], $this->public->signed);
        self::assertSame(['status' => 'waiting', 'attempts_left' => 3], $this->tickets->status($issued['upload_id']));
        self::assertSame('2026-12-12T10:15:00Z', $this->tickets->peek($issued['url_token'])['expires_at'] ?? null);
    }

    public function test_an_unknown_or_used_ticket_gets_no_link(): void
    {
        $r = $this->c->request($this->requestLink(str_repeat('a', 32), '100'));
        self::assertSame(410, $r->getStatusCode());
        self::assertSame('expired', self::json($r)['status']);
        self::assertSame(410, $this->c->request($this->requestLink('nope', '100'))->getStatusCode());
        self::assertSame(410, $this->c->complete($this->completeRequest(str_repeat('a', 32)))->getStatusCode());

        // the ticket is checked before the size: a used one is gone whatever size it announces
        $used = $this->tickets->issue(self::ALICE, 'A file', 'test');
        $this->tickets->complete($used['url_token'], $used['upload_id'], 'm_0123456789ab', []);
        foreach (['100', '5000000001', '0', 'abc', null] as $size) {
            $r = $this->c->request($this->requestLink($used['url_token'], $size));
            self::assertSame(410, $r->getStatusCode(), var_export($size, true));
            self::assertSame('expired', self::json($r)['status']);
            self::assertSame(410, $this->c->request($this->requestLink(str_repeat('b', 32), $size))->getStatusCode(), var_export($size, true));
        }
        self::assertSame([], $this->private->signed);
    }

    public function test_repeated_requests_never_move_the_link_past_its_cap(): void
    {
        $issued = $this->tickets->issue(self::ALICE, 'A file', 'test');
        $cap = $this->clock->now()->getTimestamp() + UploadTickets::TTL + UploadTickets::MAX_PUT_TTL;
        $answered = 0;
        for ($n = 1; $n <= UploadTickets::MAX_PENDS; $n++) {
            $r = $this->c->request($this->requestLink($issued['url_token'], '5000000000'));
            if ($r->getStatusCode() === 200) {
                $answered++;
                self::assertLessThanOrEqual($cap, strtotime(self::json($r)['expires_at']), "request $n");
            }
            $end = $this->tickets->peek($issued['url_token'])['expires_at'] ?? null;
            self::assertTrue($end === null || strtotime($end) <= $cap, "request $n: the ticket ends at $end");
            $this->clock->advance('+4999 seconds');
        }
        self::assertGreaterThan(1, $answered);
        self::assertNull($this->tickets->peek($issued['url_token']), 'the link is over after its cap');
    }

    public function test_the_eleventh_request_is_refused(): void
    {
        $issued = $this->tickets->issue(self::ALICE, 'A file', 'test');
        for ($n = 1; $n <= UploadTickets::MAX_PENDS; $n++) {
            $this->link($issued['url_token'], ImageFixtures::pdf());
        }
        $signed = count($this->private->signed);
        $end = $this->tickets->peek($issued['url_token'])['expires_at'] ?? null;
        $r = $this->c->request($this->requestLink($issued['url_token'], '5000000000'));
        self::assertSame(429, $r->getStatusCode());
        self::assertSame([
            'status' => 'too_many_links',
            'message' => 'This upload link has asked for too many upload addresses. Ask the chat for a new link.',
        ], self::json($r));
        self::assertCount($signed, $this->private->signed, 'nothing signed');
        self::assertSame([], $this->public->signed);
        self::assertSame($end, $this->tickets->peek($issued['url_token'])['expires_at'] ?? null);
        self::assertSame(['status' => 'waiting', 'attempts_left' => 3], $this->tickets->status($issued['upload_id']));
    }

    public function test_a_removed_user_gets_no_link(): void
    {
        $issued = $this->tickets->issue(self::BOB, 'A file', 'test');
        // a pending upload from before the removal
        $key = $this->app->directStore()?->incomingKey($issued['upload_id']) ?? '';
        $this->tickets->pend($issued['url_token'], ['key' => $key, 'name' => null, 'size' => 3], $this->clock->now()->getTimestamp() + 900);
        $this->put($key, 'abc');

        $r = $this->c->request($this->requestLink($issued['url_token'], '100'));
        self::assertSame(403, $r->getStatusCode());
        self::assertSame(['status' => 'refused', 'message' => UploadAnswers::NOT_ALLOWED], self::json($r));
        self::assertSame([], $this->private->signed, 'nothing signed');
        self::assertSame([], $this->public->signed);
        self::assertSame([], $this->incoming(), 'the pending object is deleted');
        self::assertSame(['status' => 'rejected', 'reason' => 'not_allowed', 'attempts_left' => 0], $this->tickets->status($issued['upload_id']));
        self::assertSame(410, $this->c->request($this->requestLink($issued['url_token'], '100'))->getStatusCode(), 'the link died');
    }

    public function test_complete_without_an_upload_is_not_uploaded(): void
    {
        // step 1 without the PUT
        $issued = $this->tickets->issue(self::ALICE, 'A file', 'test');
        [, $key] = $this->link($issued['url_token'], ImageFixtures::pdf());
        $r = $this->c->complete($this->completeRequest($issued['url_token']));
        self::assertSame(422, $r->getStatusCode());
        $body = self::json($r);
        self::assertSame(['rejected', 'not_uploaded', 2], [$body['status'], $body['reason'], $body['attempts_left']]);
        self::assertSame(['status' => 'rejected', 'reason' => 'not_uploaded', 'attempts_left' => 2], $this->tickets->status($issued['upload_id']));
        self::assertArrayNotHasKey($key, $this->private->objects);

        // no step 1 at all
        $issued = $this->tickets->issue(self::ALICE, 'A file', 'test');
        $r = $this->c->complete($this->completeRequest($issued['url_token']));
        self::assertSame(422, $r->getStatusCode());
        $body = self::json($r);
        self::assertSame(['rejected', 'not_uploaded', 2], [$body['status'], $body['reason'], $body['attempts_left']]);
        self::assertNotSame('', $body['message']);
        self::assertSame(0, $this->mediaCount());
    }

    public function test_a_second_request_replaces_the_pending_upload(): void
    {
        $issued = $this->tickets->issue(self::ALICE, 'A file', 'test');
        $first = ImageFixtures::jpeg(40, 20);
        [, $firstKey] = $this->link($issued['url_token'], $first);
        $this->put($firstKey, $first);

        $second = ImageFixtures::pdf();
        [, $secondKey] = $this->link($issued['url_token'], $second, 'Report.pdf');
        self::assertNotSame($firstKey, $secondKey);
        self::assertArrayNotHasKey($firstKey, $this->private->objects, 'the first object is deleted');
        $this->put($secondKey, $second);

        $r = $this->c->complete($this->completeRequest($issued['url_token']));
        self::assertSame(201, $r->getStatusCode(), (string) $r->getBody());
        $id = self::json($r)['media_id'];
        self::assertSame('application/pdf', $this->app->media->get($id)['mime'] ?? null);
        self::assertSame([], $this->incoming());
        self::assertSame(1, $this->mediaCount());
    }

    public function test_a_second_complete_is_told_processing(): void
    {
        $issued = $this->tickets->issue(self::ALICE, 'A file', 'test');
        $bytes = ImageFixtures::pdf();
        [, $key] = $this->link($issued['url_token'], $bytes);
        $this->put($key, $bytes);
        self::assertIsArray($this->tickets->claim($issued['url_token']));

        $r = $this->c->complete($this->completeRequest($issued['url_token']));
        self::assertSame(409, $r->getStatusCode());
        self::assertSame(['status' => 'processing', 'message' => 'This file is still being checked.'], self::json($r));
        self::assertSame(0, $this->mediaCount());
        self::assertArrayHasKey($key, $this->private->objects, 'the running check keeps its object');
        self::assertSame(['status' => 'processing', 'attempts_left' => 3], $this->tickets->status($issued['upload_id']));
    }

    public function test_request_during_processing_is_refused(): void
    {
        $issued = $this->tickets->issue(self::ALICE, 'A file', 'test');
        $bytes = ImageFixtures::pdf();
        [, $key] = $this->link($issued['url_token'], $bytes);
        $this->put($key, $bytes);
        $this->tickets->claim($issued['url_token']);
        $signed = count($this->private->signed);

        $r = $this->c->request($this->requestLink($issued['url_token'], '100'));
        self::assertSame(409, $r->getStatusCode());
        self::assertSame('processing', self::json($r)['status']);
        self::assertCount($signed, $this->private->signed, 'no new link');
        self::assertArrayHasKey($key, $this->private->objects);
    }

    /** Runs $fn with error_log going to a temporary file; returns what was logged. */
    private function captureErrorLog(\Closure $fn, mixed &$result): string
    {
        $log = $this->site->root() . '/php-error.log';
        @unlink($log);
        $before = ini_set('error_log', $log);
        try {
            $result = $fn();
        } finally {
            ini_set('error_log', $before === false ? '' : $before);
        }
        return (string) @file_get_contents($log);
    }

    public function test_a_storage_error_gives_the_attempt_back(): void
    {
        $issued = $this->tickets->issue(self::ALICE, 'A file', 'test');
        $bytes = ImageFixtures::pdf();
        [, $key] = $this->link($issued['url_token'], $bytes, 'Report.pdf');
        $this->put($key, $bytes);
        $fail = static fn (string $method): ?StorageError => $method === 'copy' ? new StorageError('AccessDenied') : null;
        $this->public->failOn = $fail;
        $this->private->failOn = $fail;

        $logged = $this->captureErrorLog(fn () => $this->c->complete($this->completeRequest($issued['url_token'])), $res);
        self::assertSame(502, $res->getStatusCode());
        $raw = (string) $res->getBody();
        $body = self::json($res);
        self::assertSame(['rejected', 'storage_error', 2], [$body['status'], $body['reason'], $body['attempts_left']]);
        self::assertSame("The media storage refused the file (AccessDenied). Ask the site's developer to run the health check.", $body['message']);
        self::assertSame(['status' => 'rejected', 'reason' => 'storage_error', 'attempts_left' => 2], $this->tickets->status($issued['upload_id']));
        self::assertStringContainsString('S3: AccessDenied', $logged);
        foreach ([$raw, $logged] as $text) {
            self::assertStringNotContainsString($key, $text);
            self::assertStringNotContainsString('incoming/', $text);
            self::assertStringNotContainsString(self::ACCESS_KEY, $text);
            self::assertStringNotContainsString(self::SECRET_KEY, $text);
        }
        self::assertSame([], $this->incoming(), 'the incoming object is gone');
        self::assertSame(0, $this->mediaCount());
    }

    public function test_a_refused_file_gives_the_attempt_back_with_its_reason(): void
    {
        $issued = $this->tickets->issue(self::ALICE, 'A file', 'test');
        $bytes = "just some text\n";
        [, $key] = $this->link($issued['url_token'], $bytes, 'notes.txt');
        $this->put($key, $bytes);
        $r = $this->c->complete($this->completeRequest($issued['url_token']));
        self::assertSame(422, $r->getStatusCode());
        $body = self::json($r);
        self::assertSame(['rejected', 'unsupported_type', 2], [$body['status'], $body['reason'], $body['attempts_left']]);
        self::assertSame([], $this->incoming());
        self::assertSame(0, $this->mediaCount());

        // the link works again for the attempts left
        $bytes = ImageFixtures::pdf();
        [, $key] = $this->link($issued['url_token'], $bytes);
        $this->put($key, $bytes);
        self::assertSame(201, $this->c->complete($this->completeRequest($issued['url_token']))->getStatusCode());
    }

    public function test_a_file_of_another_size_is_not_complete(): void
    {
        $issued = $this->tickets->issue(self::ALICE, 'A file', 'test');
        $bytes = ImageFixtures::pdf();
        [, $key] = $this->link($issued['url_token'], $bytes);
        $this->put($key, substr($bytes, 0, 40));
        $r = $this->c->complete($this->completeRequest($issued['url_token']));
        self::assertSame(422, $r->getStatusCode());
        $body = self::json($r);
        self::assertSame(['rejected', 'empty', 2], [$body['status'], $body['reason'], $body['attempts_left']]);
        self::assertSame([], $this->incoming(), 'the object that was never checked is deleted too');
        self::assertSame(0, $this->mediaCount());
    }

    public function test_a_removed_user_cannot_complete(): void
    {
        $issued = $this->tickets->issue(self::BOB, 'A file', 'test');
        $bytes = ImageFixtures::pdf();
        // step 1 ran while the user was still allowed
        $key = $this->app->directStore()?->incomingKey($issued['upload_id']) ?? '';
        $this->tickets->pend($issued['url_token'], ['key' => $key, 'name' => null, 'size' => strlen($bytes)], $this->clock->now()->getTimestamp() + 900);
        $this->put($key, $bytes);
        $r = $this->c->complete($this->completeRequest($issued['url_token']));
        self::assertSame(403, $r->getStatusCode());
        self::assertSame('refused', self::json($r)['status']);
        self::assertArrayNotHasKey($key, $this->private->objects, 'the pending object is deleted');
        self::assertSame(0, $this->mediaCount());
        self::assertSame(['status' => 'rejected', 'reason' => 'not_allowed', 'attempts_left' => 0], $this->tickets->status($issued['upload_id']));
    }

    public function test_the_outcome_is_on_the_status_route(): void
    {
        $issued = $this->tickets->issue(self::ALICE, 'A file', 'test');
        $t = $issued['url_token'];
        $status = fn (): array => self::json($this->upload->status(
            $this->f->createServerRequest('GET', 'https://cms.example.com/upload/status?t=' . $t)->withQueryParams(['t' => $t]),
        ));
        $bytes = ImageFixtures::pdf();
        [, $key] = $this->link($t, $bytes);
        self::assertSame(['status' => 'waiting', 'attempts_left' => 3], $status());
        $this->put($key, $bytes);
        $id = self::json($this->c->complete($this->completeRequest($t)))['media_id'];
        self::assertSame(['status' => 'done', 'media_id' => $id, 'warnings' => []], $status());
    }
}
