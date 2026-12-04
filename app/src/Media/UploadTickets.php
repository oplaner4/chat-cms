<?php

declare(strict_types=1);

namespace ChatCms\Media;

use ChatCms\Auth\AuthStore;
use ChatCms\Clock;

/**
 * One-time upload links. The ticket (url_token) is the secret in /upload?t=…; it lives in the AuthStore
 * kind `upload_tickets` for 15 minutes and is consumed by claim(). The upload_id is the non-secret handle the
 * agent polls; its status record (kind `uploads`, one day) also keeps the requesting user's claims.
 *
 * A rejected upload gives the ticket back with one fewer attempt and the time it had left; three attempts
 * in total. status(): `waiting` until the first attempt; `rejected` (with the last reason and the attempts
 * left) after a rejection; `done` with the media id; `expired` once the link's time is up without success,
 * or when the record is unknown.
 */
final class UploadTickets
{
    public const int TTL = 900;
    public const int ATTEMPTS = 3;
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
        ], self::TTL);
        return ['upload_id' => $uploadId, 'url_token' => $ticket, 'expires_at' => $expiresAt];
    }

    /**
     * Ticket data without consuming it, or null (missing/expired).
     * @return ?array{upload_id:string, claims:array{provider:string, uid:string, client:string}, alt:string, purpose:string, attempts_left:int, expires_at:string}
     */
    public function peek(string $ticket): ?array
    {
        return self::valid($this->s->get(self::TICKETS, $ticket));
    }

    /**
     * Takes the ticket atomically: of two concurrent claims only one gets the data.
     * @return ?array{upload_id:string, claims:array{provider:string, uid:string, client:string}, alt:string, purpose:string, attempts_left:int, expires_at:string}
     */
    public function claim(string $ticket): ?array
    {
        return self::valid($this->s->take(self::TICKETS, $ticket));
    }

    /**
     * After a rejected upload: one attempt fewer; the ticket is put back for the time it had left, unless
     * that or the attempts ran out. The rejection is recorded on the upload status.
     * @param array<mixed> $data what claim() returned
     */
    public function giveBack(string $ticket, array $data, string $reason): void
    {
        $left = max(0, (int) ($data['attempts_left'] ?? 0) - 1);
        $remaining = self::unix((string) ($data['expires_at'] ?? '')) - $this->now();
        if ($left > 0 && $remaining > 0) {
            $this->s->put(self::TICKETS, $ticket, ['attempts_left' => $left] + $data, $remaining);
        }
        $this->s->updateExisting(self::UPLOADS, (string) ($data['upload_id'] ?? ''), static function (array $rec) use ($left, $reason): array {
            if (($rec['status'] ?? null) === 'done') {
                return $rec;
            }
            return ['status' => 'rejected', 'reason' => $reason, 'attempts_left' => $left] + $rec;
        }, self::STATUS_TTL);
    }

    /**
     * The ticket is not put back: the requesting user may no longer upload. The status becomes `rejected`
     * with no attempts left.
     * @param array<mixed> $data what claim() returned
     */
    public function refuse(array $data, string $reason): void
    {
        $this->s->updateExisting(self::UPLOADS, (string) ($data['upload_id'] ?? ''), static function (array $rec) use ($reason): array {
            if (($rec['status'] ?? null) === 'done') {
                return $rec;
            }
            return ['status' => 'rejected', 'reason' => $reason, 'attempts_left' => 0] + $rec;
        }, self::STATUS_TTL);
    }

    /** @param list<string> $warnings */
    public function complete(string $uploadId, string $mediaId, array $warnings): void
    {
        $this->s->update(self::UPLOADS, $uploadId, static function (?array $rec) use ($mediaId, $warnings): array {
            $rec ??= [];
            unset($rec['reason']);
            return ['status' => 'done', 'media_id' => $mediaId, 'warnings' => array_values($warnings)] + $rec;
        }, self::STATUS_TTL);
    }

    /** @return array{status:'waiting'|'done'|'rejected'|'expired', media_id?:string, reason?:string, attempts_left?:int, warnings?:list<string>} */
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
