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
        self::assertSame($peek + ['pending' => null], $data);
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

    private const PENDING = ['key' => 'incoming/u1/aaa', 'name' => 'model.ifc', 'size' => 812345678];

    private function at(int $seconds): int
    {
        return $this->clock->now()->getTimestamp() + $seconds;
    }

    public function test_pend_records_one_upload_and_returns_the_replaced_one(): void
    {
        $i = $this->issued();
        self::assertNull($this->t->pend($i['url_token'], self::PENDING, $this->at(900)));
        $next = ['key' => 'incoming/u1/bbb', 'name' => null, 'size' => 12];
        self::assertSame(self::PENDING, $this->t->pend($i['url_token'], $next, $this->at(900)));
        self::assertSame($next, $this->t->claim($i['url_token'])['pending'] ?? null);
        self::assertSame(['status' => 'processing', 'attempts_left' => 3], $this->t->status($i['upload_id']));
    }

    public function test_pend_extends_the_link(): void
    {
        $i = $this->issued();
        $this->clock->advance('+300 seconds');   // 10 minutes left
        self::assertNull($this->t->pend($i['url_token'], self::PENDING, $this->at(3000)));
        $until = gmdate('Y-m-d\TH:i:s\Z', $this->at(3000));
        self::assertSame($until, $this->t->peek($i['url_token'])['expires_at'] ?? null);
        // an earlier end shortens nothing
        self::assertSame(self::PENDING, $this->t->pend($i['url_token'], self::PENDING, $this->at(60)));
        $this->clock->advance('+2400 seconds');
        self::assertSame($until, $this->t->peek($i['url_token'])['expires_at'] ?? null);
        self::assertSame(['status' => 'waiting', 'attempts_left' => 3], $this->t->status($i['upload_id']));
        $this->clock->advance('+601 seconds');
        self::assertNull($this->t->peek($i['url_token']));
        self::assertSame('expired', $this->t->status($i['upload_id'])['status']);
    }

    public function test_pend_is_refused_for_a_dead_or_busy_ticket(): void
    {
        self::assertFalse($this->t->pend(str_repeat('a', 32), self::PENDING, $this->at(900)));

        $claimed = $this->issued();
        $this->t->claim($claimed['url_token']);
        self::assertFalse($this->t->pend($claimed['url_token'], self::PENDING, $this->at(900)));

        $spent = $this->longLink(1);
        $this->t->giveBack($spent['url_token'], $this->t->claim($spent['url_token']), 'corrupt');
        self::assertFalse($this->t->pend($spent['url_token'], self::PENDING, $this->at(900)));

        $done = $this->issued();
        $this->t->complete($done['url_token'], $done['upload_id'], 'm_0123456789ab', []);
        self::assertFalse($this->t->pend($done['url_token'], self::PENDING, $this->at(900)));

        $expired = $this->issued();
        $this->clock->advance('+901 seconds');
        self::assertFalse($this->t->pend($expired['url_token'], self::PENDING, $this->at(900)));
        self::assertNull($this->t->peek($expired['url_token']), 'a refused pend does not revive the link');
        self::assertSame('expired', $this->t->status($expired['upload_id'])['status']);
    }

    public function test_pend_after_a_stale_claim_counts_that_attempt(): void
    {
        $i = $this->longLink();
        $this->t->claim($i['url_token']);
        $this->clock->advance('+' . (UploadTickets::PROCESSING_TIMEOUT + 1) . ' seconds');
        self::assertNull($this->t->pend($i['url_token'], self::PENDING, $this->at(900)));
        self::assertSame(2, $this->t->peek($i['url_token'])['attempts_left'] ?? null);
        self::assertSame(['status' => 'rejected', 'reason' => 'server_error', 'attempts_left' => 2], $this->t->status($i['upload_id']));

        $j = $this->longLink(1);
        $this->t->claim($j['url_token']);
        $this->clock->advance('+' . (UploadTickets::PROCESSING_TIMEOUT + 1) . ' seconds');
        self::assertFalse($this->t->pend($j['url_token'], self::PENDING, $this->at(900)));
    }

    public function test_claim_hands_out_the_pending_upload(): void
    {
        $i = $this->issued();
        $this->t->pend($i['url_token'], self::PENDING, $this->at(900));
        $data = $this->t->claim($i['url_token']);
        self::assertIsArray($data);
        self::assertSame(self::PENDING, $data['pending']);
        self::assertSame($i['upload_id'], $data['upload_id']);
        self::assertArrayNotHasKey('pending', $this->t->peekProcessing($i['url_token']) ?? []);
    }

    public function test_a_given_back_ticket_has_no_pending_upload(): void
    {
        $i = $this->issued();
        $this->t->pend($i['url_token'], self::PENDING, $this->at(900));
        $this->t->giveBack($i['url_token'], $this->t->claim($i['url_token']), 'corrupt');
        self::assertArrayNotHasKey('pending', $this->t->peek($i['url_token']) ?? []);
        $again = $this->t->claim($i['url_token']);
        self::assertIsArray($again);
        self::assertArrayHasKey('pending', $again);
        self::assertNull($again['pending']);

        $j = $this->longLink(1);
        $this->t->pend($j['url_token'], self::PENDING, $this->at(900));
        $this->t->giveBack($j['url_token'], $this->t->claim($j['url_token']), 'corrupt');
        $store = new AuthStore($this->site->paths, $this->clock);
        self::assertArrayNotHasKey('pending', $store->get('upload_tickets', $j['url_token']) ?? []);

        foreach (['refuse', 'complete'] as $outcome) {
            $k = $this->issued();
            $this->t->pend($k['url_token'], self::PENDING, $this->at(900));
            $d = $this->t->claim($k['url_token']);
            self::assertIsArray($d);
            $outcome === 'refuse'
                ? $this->t->refuse($d, 'not_allowed', $k['url_token'])
                : $this->t->complete($k['url_token'], $k['upload_id'], 'm_0123456789ab', []);
            self::assertArrayNotHasKey('pending', $store->get('upload_tickets', $k['url_token']) ?? [], $outcome);
        }
    }

    public function test_pend_uses_no_attempt(): void
    {
        $i = $this->issued();
        foreach ([1, 2, 3, 4] as $n) {
            $this->t->pend($i['url_token'], ['key' => "incoming/u1/$n", 'name' => null, 'size' => $n], $this->at(900));
        }
        self::assertSame(3, $this->t->peek($i['url_token'])['attempts_left'] ?? null);
        self::assertSame(['status' => 'waiting', 'attempts_left' => 3], $this->t->status($i['upload_id']));
        self::assertSame(3, $this->t->claim($i['url_token'])['attempts_left'] ?? null);
    }

    public function test_pend_never_moves_the_link_past_its_cap(): void
    {
        $i = $this->issued();
        $cap = $this->at(UploadTickets::TTL + UploadTickets::MAX_PUT_TTL);
        foreach ([1 => 0, 2 => 15000, 3 => 15000] as $n => $later) {
            $this->clock->advance("+$later seconds");
            self::assertNotFalse($this->t->pend($i['url_token'], self::PENDING, $this->at(UploadTickets::MAX_PUT_TTL)), "pend $n");
            $end = self::unix($this->t->peek($i['url_token'])['expires_at'] ?? '');
            self::assertLessThanOrEqual($cap, $end, "pend $n");
            self::assertLessThanOrEqual($cap, self::unix($this->uploadRecord($i['upload_id'])['expires_at'] ?? ''), "upload record, pend $n");
        }
        self::assertSame(gmdate('Y-m-d\TH:i:s\Z', $cap), $this->t->peek($i['url_token'])['expires_at'] ?? null);
        $this->clock->advance('+' . ($cap - $this->at(0)) . ' seconds');
        self::assertNull($this->t->peek($i['url_token']), 'the link ends at its cap');
    }

    public function test_an_older_ticket_without_a_cap_gets_one_from_its_end(): void
    {
        $i = $this->issued();
        $store = new AuthStore($this->site->paths, $this->clock);
        $store->updateExisting('upload_tickets', $i['url_token'], static function (array $r): array {
            unset($r['max_until'], $r['pends']);
            return $r;
        }, UploadTickets::TTL);
        $cap = $this->at(UploadTickets::TTL + UploadTickets::MAX_PUT_TTL);
        self::assertNull($this->t->pend($i['url_token'], self::PENDING, $this->at(2 * UploadTickets::MAX_PUT_TTL)));
        self::assertSame(gmdate('Y-m-d\TH:i:s\Z', $cap), $this->t->peek($i['url_token'])['expires_at'] ?? null);
        $this->clock->advance('+20000 seconds');
        $this->t->pend($i['url_token'], self::PENDING, $this->at(UploadTickets::MAX_PUT_TTL));
        self::assertSame(gmdate('Y-m-d\TH:i:s\Z', $cap), $this->t->peek($i['url_token'])['expires_at'] ?? null, 'the cap is kept, not renewed');
    }

    public function test_the_eleventh_pend_is_refused(): void
    {
        $i = $this->issued();
        for ($n = 1; $n <= UploadTickets::MAX_PENDS; $n++) {
            self::assertNotFalse($this->t->pend($i['url_token'], ['key' => "incoming/u1/$n", 'name' => null, 'size' => $n], $this->at(900)), "pend $n");
        }
        $end = $this->t->peek($i['url_token'])['expires_at'] ?? null;
        self::assertSame(UploadTickets::TOO_MANY, $this->t->pend($i['url_token'], self::PENDING, $this->at(UploadTickets::MAX_PUT_TTL)));
        self::assertSame($end, $this->t->peek($i['url_token'])['expires_at'] ?? null, 'a refused pend leaves the link time');
        self::assertSame(3, $this->t->peek($i['url_token'])['attempts_left'] ?? null);
        self::assertSame(['key' => 'incoming/u1/10', 'name' => null, 'size' => 10], $this->t->claim($i['url_token'])['pending'] ?? null, 'the last pending upload stays');
    }

    public function test_a_refused_pend_leaves_the_ticket_lifetime(): void
    {
        $i = $this->issued();
        for ($n = 1; $n <= UploadTickets::MAX_PENDS; $n++) {
            $this->t->pend($i['url_token'], self::PENDING, $this->at(900));
        }
        self::assertSame(UploadTickets::TOO_MANY, $this->t->pend($i['url_token'], self::PENDING, $this->at(UploadTickets::MAX_PUT_TTL)));
        $this->clock->advance('+901 seconds');
        $store = new AuthStore($this->site->paths, $this->clock);
        self::assertNull($store->get('upload_tickets', $i['url_token']), 'the refused pend did not keep the record alive');
    }

    public function test_a_rejection_keeps_the_cap_and_the_count(): void
    {
        $i = $this->issued();
        for ($n = 1; $n <= UploadTickets::MAX_PENDS; $n++) {
            $this->t->pend($i['url_token'], self::PENDING, $this->at(900));
        }
        $this->t->giveBack($i['url_token'], $this->t->claim($i['url_token']), 'corrupt');
        self::assertSame(2, $this->t->peek($i['url_token'])['attempts_left'] ?? null);
        self::assertSame(UploadTickets::TOO_MANY, $this->t->pend($i['url_token'], self::PENDING, $this->at(900)));
        $raw = (new AuthStore($this->site->paths, $this->clock))->get('upload_tickets', $i['url_token']) ?? [];
        self::assertSame($this->at(UploadTickets::TTL + UploadTickets::MAX_PUT_TTL), $raw['max_until'] ?? null);
    }

    /** @return array<mixed> */
    private function uploadRecord(string $uploadId): array
    {
        return (new AuthStore($this->site->paths, $this->clock))->get('uploads', $uploadId) ?? [];
    }

    private static function unix(string $iso): int
    {
        return (int) strtotime($iso);
    }
}
