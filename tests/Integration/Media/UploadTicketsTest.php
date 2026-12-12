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
        self::assertSame('processing', $this->t->claim($ticket));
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
        $this->t->complete($issued['url_token'], $issued['upload_id'], 'm_0123456789ab', ['orientation_not_checked']);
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

    /** @return array{upload_id:string, url_token:string, expires_at:string} */
    private function issued(): array
    {
        return $this->t->issue(self::CLAIMS, 'A red door', 'hero image');
    }

    public function test_claim_marks_processing(): void
    {
        $i = $this->issued();
        $data = $this->t->claim($i['url_token']);
        self::assertIsArray($data);
        self::assertSame($i['upload_id'], $data['upload_id']);
        self::assertSame(['status' => 'processing', 'attempts_left' => 3], $this->t->status($i['upload_id']));
    }

    public function test_second_claim_while_processing(): void
    {
        $i = $this->issued();
        self::assertIsArray($this->t->claim($i['url_token']));
        self::assertSame('processing', $this->t->claim($i['url_token']));
        self::assertSame('processing', $this->t->claim($i['url_token']));
        self::assertSame(['status' => 'processing', 'attempts_left' => 3], $this->t->status($i['upload_id']));
    }

    public function test_progress_keeps_a_slow_upload_alive(): void
    {
        $i = $this->issued();
        $this->t->claim($i['url_token']);
        $this->clock->advance('+800 seconds');
        $this->t->progress($i['url_token']);
        $this->clock->advance('+800 seconds');
        self::assertSame('processing', $this->t->claim($i['url_token']));
        self::assertSame('processing', $this->t->status($i['upload_id'])['status']);
    }

    /** A link with more time than PROCESSING_TIMEOUT left: the issued one lasts 900 s, so extend it in the stores. */
    private function longLink(int $attemptsLeft = 3): array
    {
        $i = $this->issued();
        $store = new AuthStore($this->site->paths, $this->clock);
        $later = gmdate('Y-m-d\TH:i:s\Z', $this->clock->now()->getTimestamp() + 7200);
        $store->update('upload_tickets', $i['url_token'], static fn (?array $r): array => ['expires_at' => $later, 'attempts_left' => $attemptsLeft] + (array) $r, 7200);
        $store->update('uploads', $i['upload_id'], static fn (?array $r): array => ['expires_at' => $later, 'attempts_left' => $attemptsLeft] + (array) $r, 7200);
        return $i;
    }

    public function test_stale_processing_is_a_failed_attempt(): void
    {
        $i = $this->longLink();
        $this->t->claim($i['url_token']);
        $this->clock->advance('+' . (UploadTickets::PROCESSING_TIMEOUT + 1) . ' seconds');
        self::assertSame(['status' => 'rejected', 'reason' => 'server_error', 'attempts_left' => 2], $this->t->status($i['upload_id']));
        $data = $this->t->claim($i['url_token']);
        self::assertIsArray($data);
        self::assertSame(2, $data['attempts_left']);
        self::assertSame(['status' => 'processing', 'attempts_left' => 2], $this->t->status($i['upload_id']));
    }

    public function test_peek_after_a_crashed_run_offers_the_link_with_one_attempt_fewer(): void
    {
        $i = $this->longLink();
        $this->t->claim($i['url_token']);
        self::assertNull($this->t->peek($i['url_token']), 'fresh: being checked');
        self::assertSame(3, $this->t->peekProcessing($i['url_token'])['attempts_left'] ?? null);
        $this->clock->advance('+' . (UploadTickets::PROCESSING_TIMEOUT + 1) . ' seconds');
        self::assertSame(2, $this->t->peek($i['url_token'])['attempts_left'] ?? null);
        self::assertNull($this->t->peekProcessing($i['url_token']));
    }

    public function test_peek_after_a_crashed_last_attempt_or_a_passed_link_is_null(): void
    {
        $i = $this->longLink(1);
        $this->t->claim($i['url_token']);
        $this->clock->advance('+' . (UploadTickets::PROCESSING_TIMEOUT + 1) . ' seconds');
        self::assertNull($this->t->peek($i['url_token']));

        $j = $this->issued();
        $this->t->claim($j['url_token']);
        $this->clock->advance('+' . (UploadTickets::PROCESSING_TIMEOUT + 1) . ' seconds');
        self::assertNull($this->t->peek($j['url_token']), 'the link time has passed');
    }

    public function test_stale_processing_on_the_last_attempt(): void
    {
        $i = $this->longLink(1);
        self::assertIsArray($this->t->claim($i['url_token']));
        $this->clock->advance('+' . (UploadTickets::PROCESSING_TIMEOUT + 1) . ' seconds');
        self::assertSame(['status' => 'rejected', 'reason' => 'server_error', 'attempts_left' => 0], $this->t->status($i['upload_id']));
        self::assertNull($this->t->claim($i['url_token']));
        self::assertSame(['status' => 'rejected', 'reason' => 'server_error', 'attempts_left' => 0], $this->t->status($i['upload_id']));
    }

    public function test_stale_processing_after_the_link_time_is_expired(): void
    {
        $i = $this->issued();
        $this->t->claim($i['url_token']);
        $this->clock->advance('+' . (UploadTickets::PROCESSING_TIMEOUT + 1) . ' seconds');
        self::assertSame('expired', $this->t->status($i['upload_id'])['status']);
        self::assertNull($this->t->claim($i['url_token']));
    }

    public function test_ticket_outlives_its_link_time_while_processing(): void
    {
        $i = $this->issued();
        $this->clock->advance('+890 seconds');
        self::assertIsArray($this->t->claim($i['url_token']));
        $this->clock->advance('+600 seconds');
        self::assertSame('processing', $this->t->claim($i['url_token']));
        self::assertSame('processing', $this->t->status($i['upload_id'])['status']);
        self::assertSame($i['upload_id'], $this->t->uploadIdOf($i['url_token']));
    }

    public function test_ticket_readable_after_done(): void
    {
        $i = $this->issued();
        $this->t->claim($i['url_token']);
        $this->t->complete($i['url_token'], $i['upload_id'], 'm_0123456789ab', []);
        self::assertSame($i['upload_id'], $this->t->uploadIdOf($i['url_token']));
        self::assertNull($this->t->claim($i['url_token']));
        self::assertSame('done', $this->t->status($i['upload_id'])['status']);
        self::assertNull($this->t->uploadIdOf(str_repeat('a', 32)));
    }

    public function test_give_back_ends_processing(): void
    {
        $i = $this->issued();
        $data = $this->t->claim($i['url_token']);
        self::assertIsArray($data);
        $this->t->giveBack($i['url_token'], $data, 'corrupt');
        self::assertSame(['status' => 'rejected', 'reason' => 'corrupt', 'attempts_left' => 2], $this->t->status($i['upload_id']));
        self::assertIsArray($this->t->claim($i['url_token']));
    }

    public function test_expired_link_cannot_be_claimed_after_a_stale_claim(): void
    {
        $i = $this->issued();
        self::assertIsArray($this->t->claim($i['url_token']));
        $this->clock->advance('+500 seconds');
        self::assertSame('processing', $this->t->claim($i['url_token']));
        $this->clock->advance('+401 seconds');
        self::assertNull($this->t->claim($i['url_token']));
        $this->clock->advance('+1 seconds');
        self::assertNull($this->t->claim($i['url_token']));
        self::assertNull($this->t->peek($i['url_token']));
        self::assertNotSame('processing', $this->t->status($i['upload_id'])['status']);
    }

    public function test_rejection_on_the_last_attempt_stays_readable(): void
    {
        $i = $this->longLink(1);
        $data = $this->t->claim($i['url_token']);
        self::assertIsArray($data);
        $this->t->giveBack($i['url_token'], $data, 'corrupt');
        self::assertSame($i['upload_id'], $this->t->uploadIdOf($i['url_token']));
        self::assertSame(['status' => 'rejected', 'reason' => 'corrupt', 'attempts_left' => 0], $this->t->status($i['upload_id']));
        self::assertNull($this->t->claim($i['url_token']));

        $j = $this->issued();
        $d = $this->t->claim($j['url_token']);
        self::assertIsArray($d);
        $this->t->refuse($d, 'not_allowed', $j['url_token']);
        self::assertSame($j['upload_id'], $this->t->uploadIdOf($j['url_token']));
        self::assertSame('not_allowed', $this->t->status($j['upload_id'])['reason'] ?? null);
    }
}
