<?php

declare(strict_types=1);

namespace ChatCms\Auth\Repositories;

use ChatCms\Auth\AuthStore;
use ChatCms\Auth\Entities\AuthCodeEntity;
use ChatCms\Auth\ExchangeContext;
use ChatCms\Auth\TokenFamilies;
use ChatCms\Clock;
use ChatCms\Store\AuditLog;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use League\OAuth2\Server\Exception\UniqueTokenIdentifierConstraintViolationException;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;

/**
 * Auth codes are league's encrypted payloads; their record, keyed by code id, is
 * {client_id, user_id, resource, expires_at, used, family_id|null} in AuthStore kind oauth_codes (60 s).
 */
final class AuthCodeRepository implements AuthCodeRepositoryInterface
{
    public const int TTL = 60;

    public function __construct(
        private readonly AuthStore $store,
        private readonly TokenFamilies $families,
        private readonly ExchangeContext $context,
        private readonly Clock $clock,
        private readonly AuditLog $audit,
    ) {
    }

    #[\Override]
    public function getNewAuthCode(): AuthCodeEntityInterface
    {
        return new AuthCodeEntity();
    }

    #[\Override]
    public function persistNewAuthCode(AuthCodeEntityInterface $authCodeEntity): void
    {
        $resource = $this->context->resource
            ?? throw new \LogicException('An auth code needs the resource of the pending authorization');
        $id = $authCodeEntity->getIdentifier();
        if ($this->store->get('oauth_codes', $id) !== null) {
            throw UniqueTokenIdentifierConstraintViolationException::create();
        }
        $this->store->put('oauth_codes', $id, [
            'client_id' => $authCodeEntity->getClient()->getIdentifier(),
            'user_id' => (string) $authCodeEntity->getUserIdentifier(),
            'resource' => $resource,
            'expires_at' => $this->now() + self::TTL,
            'used' => false,
            'family_id' => null,
        ], self::TTL);
    }

    /** Codes are claimed in isAuthCodeRevoked(); this only makes sure the record says so. */
    #[\Override]
    public function revokeAuthCode(string $codeId): void
    {
        $this->store->updateExisting('oauth_codes', $codeId, static function (array $r): array {
            $r['used'] = true;
            return $r;
        }, self::TTL);
    }

    /**
     * league calls this once per exchange, before issuing tokens. The code is claimed here, atomically,
     * so two concurrent exchanges of one code cannot both pass. A code presented again revokes the
     * family it already produced (RFC 6749 section 4.1.2).
     */
    #[\Override]
    public function isAuthCodeRevoked(string $codeId): bool
    {
        $claimed = false;
        $issuedFamily = null;
        $reusedBy = null;
        $now = $this->now();
        $this->store->updateExisting('oauth_codes', $codeId, static function (array $r) use (&$claimed, &$issuedFamily, &$reusedBy, $now): array {
            if ($r['used'] === true) {
                $issuedFamily = $r['family_id'] ?? null;
                $reusedBy = $r['client_id'] ?? null;
            } elseif ($r['expires_at'] > $now) {
                $r['used'] = true;
                $claimed = true;
            }
            return $r;
        }, self::TTL);
        if (is_string($issuedFamily)) {
            $this->families->revokeFamily($issuedFamily, 'auth code reuse');
        }
        if (is_string($reusedBy)) {
            $this->audit->append(null, 'auth_code.reused', ['client_id' => $reusedBy]);
        }
        if ($claimed) {
            $this->context->codeId = $codeId;
        }
        return !$claimed;
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }
}
