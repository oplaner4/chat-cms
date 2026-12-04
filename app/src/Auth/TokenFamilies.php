<?php

declare(strict_types=1);

namespace ChatCms\Auth;

use ChatCms\Clock;
use ChatCms\Store\AuditLog;

/**
 * Token families: every access and refresh token issued from one authorization code belongs to the
 * family started at the code exchange. Revoking a family kills all of them at once.
 *
 * AuthStore kinds:
 *   oauth_families  family id  {family_id, user_id, client_id, client_name|null, resource, revoked_at|null, reason|null, created_at}
 *   oauth_access    jti        {family_id, expires_at}
 *   oauth_refresh   refresh id {family_id, expires_at, rotated_at|null}
 *
 * Rotated refresh tokens are kept (rotated_at set) until they expire, so a replay can be recognised:
 * within GRACE seconds of the first rotation it is a client retry, after that the family is revoked.
 */
final class TokenFamilies
{
    public const GRACE = 30;
    private const FAMILY_TTL = 30 * 86400;

    public function __construct(private AuthStore $s, private Clock $c, private AuditLog $audit)
    {
    }

    /**
     * @param string|null $clientName the client's name at sign-in, kept so /mcp never has to look the client up
     * @return string family id f_ + 24 hex
     */
    public function start(string $userId, string $clientId, string $resource, ?string $clientName = null): string
    {
        $id = 'f_' . bin2hex(random_bytes(12));
        $this->s->put('oauth_families', $id, [
            'family_id' => $id,
            'user_id' => $userId,
            'client_id' => $clientId,
            'client_name' => $clientName,
            'resource' => $resource,
            'revoked_at' => null,
            'reason' => null,
            'created_at' => $this->now(),
        ], self::FAMILY_TTL);
        return $id;
    }

    public function addAccessToken(string $familyId, string $jti, int $expiresAt): void
    {
        $this->s->put('oauth_access', $jti, ['family_id' => $familyId, 'expires_at' => $expiresAt], $this->ttlUntil($expiresAt));
    }

    /** Also extends the family's record to live as long as this refresh token. */
    public function addRefreshToken(string $familyId, string $refreshId, int $expiresAt): void
    {
        $this->s->put('oauth_refresh', $refreshId, ['family_id' => $familyId, 'expires_at' => $expiresAt, 'rotated_at' => null], $this->ttlUntil($expiresAt));
        $this->s->updateExisting('oauth_families', $familyId, static fn (array $f): array => $f, max(self::FAMILY_TTL, $this->ttlUntil($expiresAt)));
    }

    /**
     * Called when a refresh token is presented.
     *
     * @return 'ok'|'grace'|'reused'|'unknown' 'unknown' also covers expired tokens and revoked families
     */
    public function presentRefreshToken(string $refreshId): string
    {
        $rec = $this->s->get('oauth_refresh', $refreshId);
        if ($rec === null || $rec['expires_at'] <= $this->now()) {
            return 'unknown';
        }
        $family = $this->family($rec['family_id']);
        if ($family === null || $family['revoked_at'] !== null) {
            return 'unknown';
        }
        if ($rec['rotated_at'] === null) {
            return 'ok';
        }
        if ($this->now() - $rec['rotated_at'] <= self::GRACE) {
            return 'grace';
        }
        $this->revokeFamily($family['family_id'], 'refresh token reuse');
        $this->audit->append(null, 'oauth.refresh_reuse', [
            'family_id' => $family['family_id'],
            'client_id' => $family['client_id'],
            'user_id' => $family['user_id'],
        ]);
        return 'reused';
    }

    /** Marks rotated_at = now; a retry within the grace window does not move it. */
    public function rotate(string $oldRefreshId): void
    {
        $rec = $this->s->get('oauth_refresh', $oldRefreshId);
        if ($rec === null) {
            return;
        }
        $this->s->updateExisting('oauth_refresh', $oldRefreshId, function (array $r): array {
            $r['rotated_at'] ??= $this->now();
            return $r;
        }, $this->ttlUntil($rec['expires_at']));
    }

    /** Exists, not expired, family not revoked. */
    public function isAccessTokenActive(string $jti): bool
    {
        $rec = $this->s->get('oauth_access', $jti);
        if ($rec === null || $rec['expires_at'] <= $this->now()) {
            return false;
        }
        $family = $this->family($rec['family_id']);
        return $family !== null && $family['revoked_at'] === null;
    }

    /** @return array{family_id:string, user_id:string, client_id:string, resource:string, client_name:?string}|null */
    public function familyOfAccessToken(string $jti): ?array
    {
        $rec = $this->s->get('oauth_access', $jti);
        $family = $rec === null ? null : $this->family($rec['family_id']);
        if ($family === null) {
            return null;
        }
        return [
            'family_id' => $family['family_id'],
            'user_id' => $family['user_id'],
            'client_id' => $family['client_id'],
            'resource' => $family['resource'],
            'client_name' => is_string($family['client_name'] ?? null) ? $family['client_name'] : null,
        ];
    }

    /** The family's person ("provider:uid"), or null when the family is not stored. */
    public function userOfFamily(string $familyId): ?string
    {
        $user = $this->family($familyId)['user_id'] ?? null;
        return is_string($user) ? $user : null;
    }

    /** The family a (possibly rotated) refresh token belongs to, or null if it is not stored. */
    public function familyIdOfRefreshToken(string $refreshId): ?string
    {
        return $this->s->get('oauth_refresh', $refreshId)['family_id'] ?? null;
    }

    /** Drops a single access token (league does this for the old access token on refresh). */
    public function forgetAccessToken(string $jti): void
    {
        $this->s->delete('oauth_access', $jti);
    }

    public function revokeFamily(string $familyId, string $reason): void
    {
        $this->s->updateExisting('oauth_families', $familyId, function (array $f) use ($reason): array {
            if ($f['revoked_at'] === null) {
                $f['revoked_at'] = $this->now();
                $f['reason'] = $reason;
            }
            return $f;
        }, self::FAMILY_TTL);
    }

    /** Revokes every unrevoked family of the person. @return int how many */
    public function revokeByUser(string $userId): int
    {
        $ids = [];
        foreach ($this->s->all('oauth_families') as $f) {
            if (($f['user_id'] ?? null) === $userId && ($f['revoked_at'] ?? null) === null && is_string($f['family_id'] ?? null)) {
                $ids[] = $f['family_id'];
            }
        }
        foreach ($ids as $id) {
            $this->revokeFamily($id, 'user revoked');
        }
        return count($ids);
    }

    /**
     * RFC 7009: a refresh token id or an access token jti; revokes its whole family. Unknown ids are ignored.
     * Audit 'token.revoked' {client_id} when a family was found.
     */
    public function revokeToken(string $tokenIdOrJti): void
    {
        $familyId = $this->familyIdOfRefreshToken($tokenIdOrJti)
            ?? ($this->s->get('oauth_access', $tokenIdOrJti)['family_id'] ?? null);
        if (is_string($familyId)) {
            $this->revokeFamily($familyId, 'token revoked');
            $clientId = $this->family($familyId)['client_id'] ?? null;
            if (is_string($clientId)) {
                $this->audit->append(null, 'token.revoked', ['client_id' => $clientId]);
            }
        }
    }

    /** An authorization code was presented a second time (audit 'auth_code.reused'). */
    public function codeReused(string $clientId): void
    {
        $this->audit->append(null, 'auth_code.reused', ['client_id' => $clientId]);
    }

    /** @return array<mixed>|null */
    private function family(mixed $familyId): ?array
    {
        return is_string($familyId) ? $this->s->get('oauth_families', $familyId) : null;
    }

    private function ttlUntil(int $expiresAt): int
    {
        return max(1, $expiresAt - $this->now());
    }

    private function now(): int
    {
        return $this->c->now()->getTimestamp();
    }
}

