<?php

declare(strict_types=1);

namespace ChatCms\Auth\Sessions;

use ChatCms\Auth\AuthStore;
use ChatCms\Auth\Http\Cookies;
use ChatCms\Auth\Http\Csrf;
use ChatCms\Auth\Upstream\Identity;
use ChatCms\Clock;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Signed-in browsers: AuthStore kind 'sessions' keyed by the session id from the cookie chatcms_session (8 h).
 * The sign-out form's CSRF token lives in kind 'csrf' under the same session id (1 h, created on demand),
 * so it needs no extra cookie and dies with the session.
 */
final class BrowserSessions
{
    private const string KIND = 'sessions';
    private const string COOKIE = 'chatcms_session';
    private const int TTL = 8 * 3600;
    private const string CSRF_KIND = 'csrf';
    private const int CSRF_TTL = 3600;

    public function __construct(private AuthStore $s, private Cookies $c, private Clock $clock)
    {
    }

    /**
     * A new session for $who. Pass the request to drop the session this browser had before
     * (a new sign-in always gets a fresh id).
     */
    public function start(ResponseInterface $r, Identity $who, ?ServerRequestInterface $previous = null): ResponseInterface
    {
        if ($previous !== null && ($old = $this->c->read($previous, self::COOKIE)) !== null) {
            $this->s->delete(self::KIND, $old);
            $this->s->delete(self::CSRF_KIND, $old);
        }
        $id = bin2hex(random_bytes(32));
        $this->s->put(self::KIND, $id, [
            'provider' => $who->provider,
            'uid' => $who->uid,
            'name' => $who->displayName,
            'created_at' => $this->clock->now()->getTimestamp(),
        ], self::TTL);
        return $this->c->set($r, self::COOKIE, $id, self::TTL);
    }

    /** @return array{provider:string, uid:string, name:string}|null */
    public function current(ServerRequestInterface $r): ?array
    {
        $id = $this->c->read($r, self::COOKIE);
        $d = $id === null ? null : $this->s->get(self::KIND, $id);
        if ($d === null || !is_string($d['provider'] ?? null) || !is_string($d['uid'] ?? null) || !is_string($d['name'] ?? null)) {
            return null;
        }
        return ['provider' => $d['provider'], 'uid' => $d['uid'], 'name' => $d['name']];
    }

    public function end(ServerRequestInterface $r, ResponseInterface $resp): ResponseInterface
    {
        $id = $this->c->read($r, self::COOKIE);
        if ($id !== null) {
            $this->s->delete(self::KIND, $id);
            $this->s->delete(self::CSRF_KIND, $id);
        }
        return $this->c->clear($resp, self::COOKIE);
    }

    /**
     * Ends every session of the person (provider:uid). Their CSRF records (1 h) are unusable without a session
     * and expire by themselves. @return int how many sessions
     */
    public function endAllFor(string $userId): int
    {
        return $this->s->deleteWhere(self::KIND, static fn (array $rec): bool => is_string($rec['provider'] ?? null)
            && is_string($rec['uid'] ?? null) && $rec['provider'] . ':' . $rec['uid'] === $userId);
    }

    /** The CSRF token for forms of the current session (stable for an hour); null without a session. */
    public function csrfToken(ServerRequestInterface $r): ?string
    {
        $id = $this->c->read($r, self::COOKIE);
        if ($id === null || $this->current($r) === null) {
            return null;
        }
        $token = $this->s->get(self::CSRF_KIND, $id)['token'] ?? null;
        if (is_string($token) && $token !== '') {
            return $token;
        }
        $token = Csrf::token();
        $this->s->put(self::CSRF_KIND, $id, ['token' => $token], self::CSRF_TTL);
        return $token;
    }

    /** The given token is the current session's CSRF token. */
    public function csrfMatches(ServerRequestInterface $r, ?string $given): bool
    {
        $id = $this->c->read($r, self::COOKIE);
        if ($id === null || $this->current($r) === null) {
            return false;
        }
        $token = $this->s->get(self::CSRF_KIND, $id)['token'] ?? null;
        return Csrf::matches(is_string($token) ? $token : null, $given);
    }
}
