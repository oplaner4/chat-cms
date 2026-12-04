<?php

declare(strict_types=1);

namespace ChatCms\Auth;

use ChatCms\Auth\Http\Cookies;
use ChatCms\Clock;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * A sign-in in progress (authorize → consent → upstream → callback → continue), AuthStore kind 'flows',
 * keyed by a random flow id that only this browser holds (cookie chatcms_flow). A flow lives 10 minutes
 * from its start; updates never extend it.
 */
final class Flows
{
    public const string KIND = 'flows';
    public const string COOKIE = 'chatcms_flow';
    public const int TTL = 600;

    public function __construct(private AuthStore $store, private Cookies $cookies, private Clock $clock)
    {
    }

    /** @param array<string, mixed> $data @return string the flow id */
    public function create(array $data): string
    {
        $id = bin2hex(random_bytes(32));
        $data['expires_at'] = $this->now() + self::TTL;
        $this->store->put(self::KIND, $id, $data, self::TTL);
        return $id;
    }

    /** The flow id from this browser's cookie (not checked against the store). */
    public function idFrom(ServerRequestInterface $r): ?string
    {
        $id = $this->cookies->read($r, self::COOKIE);
        return $id !== null && preg_match('/^[0-9a-f]{64}$/D', $id) === 1 ? $id : null;
    }

    /** @return array<string, mixed>|null */
    public function get(string $id): ?array
    {
        return $this->store->get(self::KIND, $id);
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $fn
     * @return array<string, mixed>|null null when the flow is gone or expired
     */
    public function update(string $id, callable $fn): ?array
    {
        $expiresAt = $this->get($id)['expires_at'] ?? null;
        if (!is_int($expiresAt) || $expiresAt <= $this->now()) {
            return null;
        }
        return $this->store->updateExisting(self::KIND, $id, static function (array $d) use ($fn, $expiresAt): array {
            $d = $fn($d);
            $d['expires_at'] = $expiresAt;
            return $d;
        }, $expiresAt - $this->now());
    }

    /** Remove and return the flow: whoever takes it first completes it. @return array<string, mixed>|null */
    public function take(string $id): ?array
    {
        return $this->store->take(self::KIND, $id);
    }

    public function delete(string $id): void
    {
        $this->store->delete(self::KIND, $id);
    }

    /** Seconds the flow has left; 0 when gone. */
    public function remaining(string $id): int
    {
        $expiresAt = $this->get($id)['expires_at'] ?? null;
        return is_int($expiresAt) ? max(0, $expiresAt - $this->now()) : 0;
    }

    public function setCookie(ResponseInterface $r, string $id): ResponseInterface
    {
        return $this->cookies->set($r, self::COOKIE, $id, self::TTL);
    }

    public function clearCookie(ResponseInterface $r): ResponseInterface
    {
        return $this->cookies->clear($r, self::COOKIE);
    }

    /** What upstream states store instead of the flow id itself. */
    public static function ref(string $id): string
    {
        return hash('sha256', 'flow|' . $id);
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }
}
