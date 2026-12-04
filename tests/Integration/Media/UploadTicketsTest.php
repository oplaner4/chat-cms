<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Media;

use ChatCms\Auth\AuthStore;
use ChatCms\Media\UploadTickets;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class UploadTicketsTest extends TestCase
{
    private const CLAIMS = ['provider' => 'github', 'uid' => '7', 'client' => 'test'];

    private TempSite $site;
    private FixedClock $clock;
    private UploadTickets $t;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
        $this->clock = new FixedClock('2026-12-04T10:00:00Z');
        $this->t = new UploadTickets(new AuthStore($this->site->paths, $this->clock), $this->clock);
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    public function test_ticket_rules(): void
    {
        $issued = $this->t->issue(self::CLAIMS, 'A red door', 'hero image');
        $ticket = $issued['url_token'];
        $uploadId = $issued['upload_id'];
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $ticket);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $uploadId);
        self::assertNotSame($ticket, $uploadId);
        self::assertSame('2026-12-04T10:15:00Z', $issued['expires_at']);
        self::assertSame(['status' => 'waiting', 'attempts_left' => 3], $this->t->status($uploadId));
        self::assertSame(self::CLAIMS, $this->t->claims($uploadId));

        // peek does not consume
        $peek = $this->t->peek($ticket);
        self::assertSame([
            'upload_id' => $uploadId, 'claims' => self::CLAIMS, 'alt' => 'A red door', 'purpose' => 'hero image',
            'attempts_left' => 3, 'expires_at' => '2026-12-04T10:15:00Z',
        ], $peek);
        self::assertSame($peek, $this->t->peek($ticket));

        // claim is single use
        $data = $this->t->claim($ticket);
        self::assertSame($peek, $data);
        self::assertNull($this->t->claim($ticket));
        self::assertNull($this->t->peek($ticket));

        // a rejection gives it back with one fewer attempt and the remaining TTL
        $this->clock->advance('+300 seconds');
        $this->t->giveBack($ticket, $data, 'unsupported_type');
        self::assertSame(2, $this->t->peek($ticket)['attempts_left'] ?? null);
        self::assertSame('2026-12-04T10:15:00Z', $this->t->peek($ticket)['expires_at'] ?? null);
        self::assertSame(['status' => 'rejected', 'reason' => 'unsupported_type', 'attempts_left' => 2], $this->t->status($uploadId));

        $this->t->giveBack($ticket, $this->t->claim($ticket), 'corrupt');
        self::assertSame(1, $this->t->peek($ticket)['attempts_left'] ?? null);
        $this->t->giveBack($ticket, $this->t->claim($ticket), 'too_large');
        self::assertNull($this->t->peek($ticket), 'three attempts in total');
        self::assertNull($this->t->claim($ticket));
        self::assertSame(['status' => 'rejected', 'reason' => 'too_large', 'attempts_left' => 0], $this->t->status($uploadId));
        // still rejected (not expired) once the time is up: the attempts ran out first
        $this->clock->advance('+3600 seconds');
        self::assertSame('rejected', $this->t->status($uploadId)['status']);
    }

    public function test_ticket_expires_after_15_minutes(): void
    {
        $issued = $this->t->issue(self::CLAIMS, 'alt', 'purpose');
        $this->clock->advance('+899 seconds');
        self::assertNotNull($this->t->peek($issued['url_token']));
        $this->clock->advance('+2 seconds');
        self::assertNull($this->t->peek($issued['url_token']));
        self::assertNull($this->t->claim($issued['url_token']));
        self::assertSame('expired', $this->t->status($issued['upload_id'])['status']);
    }

    public function test_give_back_after_expiry_does_not_revive_the_ticket(): void
    {
        $issued = $this->t->issue(self::CLAIMS, 'alt', 'purpose');
        $data = $this->t->claim($issued['url_token']);
        $this->clock->advance('+901 seconds');
        $this->t->giveBack($issued['url_token'], $data, 'corrupt');
        self::assertNull($this->t->peek($issued['url_token']));
        self::assertSame('expired', $this->t->status($issued['upload_id'])['status']);
    }

    public function test_status_after_complete(): void
    {
        $issued = $this->t->issue(self::CLAIMS, 'alt', 'purpose');
        $this->t->claim($issued['url_token']);
        $this->t->complete($issued['upload_id'], 'm_0123456789ab', ['orientation_not_checked']);
        self::assertSame(['status' => 'done', 'media_id' => 'm_0123456789ab', 'warnings' => ['orientation_not_checked']], $this->t->status($issued['upload_id']));
        // done stays done after the ticket's time is up
        $this->clock->advance('+3600 seconds');
        self::assertSame('done', $this->t->status($issued['upload_id'])['status']);
        self::assertSame(self::CLAIMS, $this->t->claims($issued['upload_id']));
    }

    public function test_unknown_upload_id_is_expired(): void
    {
        self::assertSame(['status' => 'expired'], $this->t->status(str_repeat('a', 32)));
        self::assertNull($this->t->claims(str_repeat('a', 32)));
        self::assertNull($this->t->peek(str_repeat('b', 32)));
    }
}
