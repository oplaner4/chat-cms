<?php

declare(strict_types=1);

namespace ChatCms\Media;

use ChatCms\Auth\AuthStore;
use ChatCms\Clock;

/**
 * One-time upload links. The ticket (url_token) is the secret in /upload?t=…; it lives in the AuthStore
 * kind `upload_tickets` for 15 minutes and is claimed by claim(). The upload_id is the non-secret handle the
 * agent polls; its status record (kind `uploads`, one day) also keeps the requesting user's claims.
 *
 * A rejected upload gives the ticket back with one fewer attempt and the time it had left; three attempts
 * in total. status(): `waiting` until the first attempt; `rejected` (with the last reason and the attempts
 * left) after a rejection; `done` with the media id; `expired` once the link's time is up without success,
 * or when the record is unknown. claim() does not consume the ticket: it marks it (and the upload) `processing`
 * until complete(), giveBack() or refuse(); a second claim meanwhile is told so, and a claimed upload that shows no
 * progress for PROCESSING_TIMEOUT counts as a failed attempt. Large files take minutes to check, and a dropped
 * connection must not lose the outcome: status() answers for the ticket's upload (uploadIdOf).
 *
 * A direct upload (S3 `direct` mode) is announced first: pend() records it as the ticket's one pending upload and
 * extends the link to the signed PUT's end, never past TTL + MAX_PUT_TTL after the issue (max_until), and at most
 * MAX_PENDS times per ticket; claim() hands it out, and every outcome (giveBack, refuse, complete) clears it.
 */
final class UploadTickets
{
    public const int TTL = 900;
    public const int ATTEMPTS = 3;
    /** Seconds without a sign of life after which a claimed upload counts as a failed attempt. */
    public const int PROCESSING_TIMEOUT = 900;
    /** The longest a signed PUT link lives; a ticket's link never ends later than TTL + MAX_PUT_TTL after its issue. */
    public const int MAX_PUT_TTL = 43200;
    /** How many upload addresses one ticket may ask for. */
    public const int MAX_PENDS = 10;
    /** pend()'s answer once the ticket has asked for MAX_PENDS addresses. */
    public const string TOO_MANY = 'too_many';
    private const int STATUS_TTL = 86400;
    private const string TICKETS = 'upload_tickets';
    private const string UPLOADS = 'uploads';

    public function __construct(private AuthStore $s, private Clock $c)
    {
    }

    /**
     * @param array{provider:string, uid:string, client:string} $claims
     * @return array{upload_id:string, url_token:string, expires_at:string} url_token is the secret ticket; upload_id is the non-secret handle for check_upload
     */
    public function issue(array $claims, string $alt, string $purpose): array
    {
        $ticket = bin2hex(random_bytes(16));
        $uploadId = bin2hex(random_bytes(16));
        $expiresAt = self::iso($this->now() + self::TTL);
        $claims = ['provider' => (string) $claims['provider'], 'uid' => (string) $claims['uid'], 'client' => (string) $claims['client']];
        $this->s->put(self::UPLOADS, $uploadId, [
            'status' => 'waiting',
            'claims' => $claims,
            'attempts_left' => self::ATTEMPTS,
            'expires_at' => $expiresAt,
        ], self::STATUS_TTL);
        $this->s->put(self::TICKETS, $ticket, [
            'upload_id' => $uploadId,
            'claims' => $claims,
            'alt' => $alt,
            'purpose' => $purpose,
            'attempts_left' => self::ATTEMPTS,
            'expires_at' => $expiresAt,
            'max_until' => $this->now() + self::TTL + self::MAX_PUT_TTL,
        ], self::TTL);
        return ['upload_id' => $uploadId, 'url_token' => $ticket, 'expires_at' => $expiresAt];
    }

    /**
     * Ticket data without consuming it, or null (missing, expired, or being processed right now). A claim that
     * stalled for PROCESSING_TIMEOUT counts as a failed attempt, as claim() would count it: the link can be reopened.
     * @return ?array{upload_id:string, claims:array{provider:string, uid:string, client:string}, alt:string, purpose:string, attempts_left:int, expires_at:string}
     */
    public function peek(string $ticket): ?array
    {
        $rec = $this->s->get(self::TICKETS, $ticket);
        if ($rec === null || $this->linkOver($rec) || $this->isFresh($rec)) {
            return null;
        }
        if (isset($rec['processing_at'])) {
            $rec['attempts_left'] = max(0, (int) ($rec['attempts_left'] ?? 0) - 1);
        }
        return self::valid($rec);
    }

    /**
     * The ticket's data while its upload is being checked right now (a sign of life within PROCESSING_TIMEOUT), else null.
     * @return ?array{upload_id:string, claims:array{provider:string, uid:string, client:string}, alt:string, purpose:string, attempts_left:int, expires_at:string}
     */
    public function peekProcessing(string $ticket): ?array
    {
        $rec = $this->s->get(self::TICKETS, $ticket);
        return $rec !== null && $this->isFresh($rec) ? self::valid($rec) : null;
    }

    /**
     * Records the ticket's one pending direct upload, replacing any earlier one, and moves the link's end to $until
     * when that is later, but never past the ticket's max_until. Uses no attempt. A stale claim counts as a failed
     * attempt first, as in claim(). A refused pend leaves the link's end and the record's lifetime as they were.
     * @param array{key:string, name:?string, size:int} $pending
     * @return array{key:string, name:?string, size:int}|null|false|self::TOO_MANY the pending upload it replaced
     *     (its object is the caller's to delete), null when there was none, false when the ticket cannot take one
     *     (unknown, over, out of attempts, or being processed), TOO_MANY after MAX_PENDS pends on the ticket
     */
    public function pend(string $ticket, array $pending, int $until): array|null|false|string
    {
        if ($this->peek($ticket) === null) {
            return false;
        }
        $result = false;
        $failedLeft = null;
        $saved = $this->s->updateExisting(self::TICKETS, $ticket, function (array $rec) use ($pending, $until, &$result, &$failedLeft): array {
            [$next, $result, $failedLeft] = $this->pendRecord($rec, $pending, $until);
            return $next;
        }, fn (array $rec): int => $this->lifetime($rec, $this->isFresh($rec) ? (int) $rec['processing_at'] : $this->now()));
        $uploadId = (string) ($saved['upload_id'] ?? '');
        if ($failedLeft !== null) {
            $this->recordStaleFailure($uploadId, $failedLeft);
        }
        if ($result === null || is_array($result)) {
            $this->extendUpload($uploadId, self::unix((string) ($saved['expires_at'] ?? '')));
        }
        return $result;
    }

    /**
     * @param array<mixed> $rec
     * @param array{key:string, name:?string, size:int} $pending
     * @return array{array<mixed>, array<mixed>|null|false|string, ?int} the record to write, pend()'s answer, the attempts left when a stale claim was failed
     */
    private function pendRecord(array $rec, array $pending, int $until): array
    {
        if ($this->isFresh($rec)) {
            return [$rec, false, null];
        }
        [$rec, $failedLeft] = $this->dropStaleClaim($rec);
        if ($this->linkOver($rec) || self::valid($rec) === null) {
            return [$rec, false, $failedLeft];
        }
        $pends = is_int($rec['pends'] ?? null) ? $rec['pends'] : 0;
        if ($pends >= self::MAX_PENDS) {
            return [$rec, self::TOO_MANY, $failedLeft];
        }
        $end = self::unix((string) ($rec['expires_at'] ?? ''));
        // A ticket issued before the cap existed gets one from its end, kept from then on.
        $rec['max_until'] = is_int($rec['max_until'] ?? null) ? $rec['max_until'] : $end + self::MAX_PUT_TTL;
        $replaced = self::pendingOf($rec);
        $rec['pending'] = $pending;
        $rec['pends'] = $pends + 1;
        $rec['expires_at'] = self::iso(max($end, min($until, $rec['max_until'])));
        return [$rec, $replaced, $failedLeft];
    }

    private function extendUpload(string $uploadId, int $until): void
    {
        $this->s->updateExisting(self::UPLOADS, $uploadId, static function (array $rec) use ($until): array {
            $rec['expires_at'] = self::iso(max(self::unix((string) ($rec['expires_at'] ?? '')), $until));
            return $rec;
        }, self::STATUS_TTL);
    }

    /**
     * Claims the ticket atomically: of two concurrent claims only one gets the data, the other is told `processing`
     * (no attempt used). The ticket stays, marked, so a dropped connection loses nothing.
     * @return array{upload_id:string, claims:array{provider:string, uid:string, client:string}, alt:string, purpose:string, attempts_left:int, expires_at:string, pending:?array{key:string, name:?string, size:int}}|'processing'|null
     */
    public function claim(string $ticket): array|string|null
    {
        $rec = $this->s->get(self::TICKETS, $ticket);
        if ($rec === null || (!isset($rec['processing_at']) && ($this->linkOver($rec) || self::valid($rec) === null))) {
            return null;
        }
        $result = null;
        $failedLeft = null;
        $saved = $this->s->updateExisting(self::TICKETS, $ticket, function (array $rec) use (&$result, &$failedLeft): array {
            [$next, $result, $failedLeft] = $this->claimRecord($rec);
            return $next;
        }, $this->lifetime($rec, $this->isFresh($rec) ? (int) $rec['processing_at'] : $this->now()));
        if ($saved === null) {
            return null;
        }
        $uploadId = (string) ($saved['upload_id'] ?? '');
        if ($failedLeft !== null) {
            $this->recordStaleFailure($uploadId, $failedLeft);
        }
        if (is_array($result)) {
            $this->markUploadProcessing($uploadId);
        }
        return $result;
    }

    /**
     * @param array<mixed> $rec
     * @return array{array<mixed>, array<mixed>|string|null, ?int} the record to write, the claim's answer, the attempts left when a stale claim was failed
     */
    private function claimRecord(array $rec): array
    {
        if ($this->isFresh($rec)) {
            return [$rec, 'processing', null];
        }
        [$rec, $failedLeft] = $this->dropStaleClaim($rec);
        $data = $this->linkOver($rec) ? null : self::valid($rec);
        if ($data === null) {
            $rec['attempts_left'] = $this->linkOver($rec) ? 0 : $rec['attempts_left'] ?? 0;
            return [$rec, null, $failedLeft];
        }
        $rec['processing_at'] = $this->now();
        return [$rec, $data + ['pending' => self::pendingOf($rec)], $failedLeft];
    }

    /**
     * A claim that stalled for PROCESSING_TIMEOUT is over and counts as a failed attempt.
     * @param array<mixed> $rec
     * @return array{array<mixed>, ?int} the record, the attempts left when a stale claim was failed
     */
    private function dropStaleClaim(array $rec): array
    {
        if (!is_int($rec['processing_at'] ?? null) || $this->isFresh($rec)) {
            return [$rec, null];
        }
        unset($rec['processing_at']);
        $rec['attempts_left'] = max(0, (int) ($rec['attempts_left'] ?? 0) - 1);
        return [$rec, $rec['attempts_left']];
    }

    /**
     * @param array<mixed> $rec
     * @return ?array{key:string, name:?string, size:int}
     */
    private static function pendingOf(array $rec): ?array
    {
        $p = $rec['pending'] ?? null;
        if (!is_array($p) || !is_string($p['key'] ?? null) || !is_int($p['size'] ?? null)) {
            return null;
        }
        return ['key' => $p['key'], 'name' => is_string($p['name'] ?? null) ? $p['name'] : null, 'size' => $p['size']];
    }

    /** @param array<mixed> $rec */
    private function isFresh(array $rec): bool
    {
        return is_int($rec['processing_at'] ?? null) && $this->now() - $rec['processing_at'] < self::PROCESSING_TIMEOUT;
    }

    /** @param array<mixed> $rec */
    private function linkOver(array $rec): bool
    {
        return self::unix((string) ($rec['expires_at'] ?? '')) <= $this->now();
    }

    /** How long the ticket record lives: its link time, and while claimed until PROCESSING_TIMEOUT after the last sign of life $at. */
    private function lifetime(array $rec, int $at): int
    {
        return max(1, self::unix((string) ($rec['expires_at'] ?? '')) - $this->now(), $at + self::PROCESSING_TIMEOUT - $this->now());
    }

    /**
     * The ticket stays as a used-up one (no attempts, not processing, no pending upload), so the status route can still find the upload behind it.
     * @return ?array{key:string, name:?string, size:int} the pending upload it dropped
     */
    private function retire(string $ticket): ?array
    {
        $rec = $this->s->get(self::TICKETS, $ticket);
        if ($rec === null) {
            return null;
        }
        $dropped = null;
        $this->s->updateExisting(self::TICKETS, $ticket, static function (array $rec) use (&$dropped): array {
            $dropped = self::pendingOf($rec);
            unset($rec['processing_at'], $rec['pending']);
            return ['attempts_left' => 0] + $rec;
        }, max(1, self::unix((string) ($rec['expires_at'] ?? '')) - $this->now(), self::PROCESSING_TIMEOUT));
        return $dropped;
    }

    private function recordStaleFailure(string $uploadId, int $left): void
    {
        $this->s->updateExisting(self::UPLOADS, $uploadId, static function (array $rec) use ($left): array {
            if (($rec['status'] ?? null) === 'done') {
                return $rec;
            }
            unset($rec['processing_at']);
            return ['status' => 'rejected', 'reason' => 'server_error', 'attempts_left' => $left] + $rec;
        }, self::STATUS_TTL);
    }

    private function markUploadProcessing(string $uploadId): void
    {
        $now = $this->now();
        $this->s->updateExisting(self::UPLOADS, $uploadId, static function (array $rec) use ($now): array {
            unset($rec['reason']);
            return ['status' => 'processing', 'processing_at' => $now] + $rec;
        }, self::STATUS_TTL);
    }

    /** A sign of life from a claimed upload: keeps it from counting as stalled, and the ticket from expiring. */
    public function progress(string $ticket): void
    {
        $rec = $this->s->get(self::TICKETS, $ticket);
        if ($rec === null || !isset($rec['processing_at'])) {
            return;
        }
        $now = $this->now();
        $saved = $this->s->updateExisting(self::TICKETS, $ticket, static function (array $rec) use ($now): array {
            return isset($rec['processing_at']) ? ['processing_at' => $now] + $rec : $rec;
        }, $this->lifetime($rec, $now));
        $uploadId = (string) ($saved['upload_id'] ?? '');
        $this->s->updateExisting(self::UPLOADS, $uploadId, static function (array $rec) use ($now): array {
            return ($rec['status'] ?? null) === 'processing' ? ['processing_at' => $now] + $rec : $rec;
        }, self::STATUS_TTL);
    }

    /** The upload behind a ticket, also when the ticket is used up; null when the ticket is unknown or gone. */
    public function uploadIdOf(string $ticket): ?string
    {
        $id = $this->s->get(self::TICKETS, $ticket)['upload_id'] ?? null;
        return is_string($id) ? $id : null;
    }

    /**
     * After a rejected upload: one attempt fewer; the ticket is put back for the time it had left (without a
     * pending upload), unless that or the attempts ran out. The rejection is recorded on the upload status.
     * @param array<mixed> $data what claim() returned
     */
    public function giveBack(string $ticket, array $data, string $reason): void
    {
        unset($data['pending']);
        $left = max(0, (int) ($data['attempts_left'] ?? 0) - 1);
        $remaining = self::unix((string) ($data['expires_at'] ?? '')) - $this->now();
        if ($left > 0 && $remaining > 0) {
            // The cap on the link's end and the count of pends outlast a rejection.
            $kept = array_intersect_key($this->s->get(self::TICKETS, $ticket) ?? [], ['max_until' => true, 'pends' => true]);
            $this->s->put(self::TICKETS, $ticket, ['attempts_left' => $left] + $data + $kept, $remaining);
        } else {
            $this->retire($ticket);
        }
        $this->s->updateExisting(self::UPLOADS, (string) ($data['upload_id'] ?? ''), static function (array $rec) use ($left, $reason): array {
            if (($rec['status'] ?? null) === 'done') {
                return $rec;
            }
            unset($rec['processing_at']);
            return ['status' => 'rejected', 'reason' => $reason, 'attempts_left' => $left] + $rec;
        }, self::STATUS_TTL);
    }

    /**
     * The ticket is not put back: the requesting user may no longer upload. The status becomes `rejected`
     * with no attempts left.
     * @param array<mixed> $data what claim() or peek() returned
     * @return ?array{key:string, name:?string, size:int} the pending upload the ticket had (its object is the caller's to delete)
     */
    public function refuse(array $data, string $reason, string $ticket): ?array
    {
        $dropped = $this->retire($ticket);
        $this->s->updateExisting(self::UPLOADS, (string) ($data['upload_id'] ?? ''), static function (array $rec) use ($reason): array {
            if (($rec['status'] ?? null) === 'done') {
                return $rec;
            }
            unset($rec['processing_at']);
            return ['status' => 'rejected', 'reason' => $reason, 'attempts_left' => 0] + $rec;
        }, self::STATUS_TTL);
        return $dropped;
    }

    /** @param list<string> $warnings */
    public function complete(string $ticket, string $uploadId, string $mediaId, array $warnings): void
    {
        $this->s->update(self::UPLOADS, $uploadId, static function (?array $rec) use ($mediaId, $warnings): array {
            $rec ??= [];
            unset($rec['reason'], $rec['processing_at']);
            return ['status' => 'done', 'media_id' => $mediaId, 'warnings' => array_values($warnings)] + $rec;
        }, self::STATUS_TTL);
        $this->retire($ticket);
    }

    /** @return array{status:'waiting'|'processing'|'done'|'rejected'|'expired', media_id?:string, reason?:string, attempts_left?:int, warnings?:list<string>} */
    public function status(string $uploadId): array
    {
        $rec = $this->s->get(self::UPLOADS, $uploadId);
        if ($rec === null) {
            return ['status' => 'expired'];
        }
        $status = $rec['status'] ?? null;
        if ($status === 'done') {
            return ['status' => 'done', 'media_id' => (string) ($rec['media_id'] ?? ''), 'warnings' => array_values((array) ($rec['warnings'] ?? []))];
        }
        $left = (int) ($rec['attempts_left'] ?? 0);
        if ($status === 'processing') {
            if ($this->now() - (int) ($rec['processing_at'] ?? 0) < self::PROCESSING_TIMEOUT) {
                return ['status' => 'processing', 'attempts_left' => $left];
            }
            [$status, $left, $rec['reason']] = ['rejected', max(0, $left - 1), 'server_error'];   // no sign of life: that attempt failed
        }
        return $this->settledStatus($rec, $status, $left);
    }

    /**
     * The status of a record that is neither done nor still processing: rejected for good, expired, rejected
     * with attempts left, or waiting.
     *
     * @param array<mixed> $rec
     * @return array{status:'waiting'|'rejected'|'expired', reason?:string, attempts_left?:int}
     */
    private function settledStatus(array $rec, mixed $status, int $left): array
    {
        if ($status === 'rejected' && $left === 0) {
            return ['status' => 'rejected', 'reason' => (string) ($rec['reason'] ?? ''), 'attempts_left' => 0];
        }
        if (self::unix((string) ($rec['expires_at'] ?? '')) <= $this->now()) {
            return ['status' => 'expired'] + (isset($rec['reason']) ? ['reason' => (string) $rec['reason']] : []);
        }
        if ($status === 'rejected') {
            return ['status' => 'rejected', 'reason' => (string) ($rec['reason'] ?? ''), 'attempts_left' => $left];
        }
        return ['status' => 'waiting', 'attempts_left' => $left];
    }

    /**
     * The user who requested the upload, for reporting; null when the record is unknown.
     * @return ?array{provider:string, uid:string, client:string}
     */
    public function claims(string $uploadId): ?array
    {
        $claims = $this->s->get(self::UPLOADS, $uploadId)['claims'] ?? null;
        return is_array($claims) ? $claims : null;
    }

    /** @param array<mixed>|null $data */
    private static function valid(?array $data): ?array
    {
        if ($data === null || !is_string($data['upload_id'] ?? null) || !is_array($data['claims'] ?? null)
            || !is_int($data['attempts_left'] ?? null) || $data['attempts_left'] < 1) {
            return null;
        }
        return [
            'upload_id' => $data['upload_id'],
            'claims' => $data['claims'],
            'alt' => (string) ($data['alt'] ?? ''),
            'purpose' => (string) ($data['purpose'] ?? ''),
            'attempts_left' => $data['attempts_left'],
            'expires_at' => (string) ($data['expires_at'] ?? ''),
        ];
    }

    private function now(): int
    {
        return $this->c->now()->getTimestamp();
    }

    private static function iso(int $unix): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $unix);
    }

    private static function unix(string $iso): int
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $iso, new \DateTimeZone('UTC'));
        return $d === false ? 0 : $d->getTimestamp();
    }
}
