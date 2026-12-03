<?php

declare(strict_types=1);

namespace ChatCms\Auth\Sessions;

use ChatCms\Auth\AuthStore;
use ChatCms\Auth\Http\Cookies;
use ChatCms\Auth\Upstream\Identity;
use ChatCms\Clock;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class BrowserSessions
{
    private const KIND = 'sessions';
    private const COOKIE = 'chatcms_session';
    private const TTL = 8 * 3600;

    public function __construct(private AuthStore $s, private Cookies $c, private Clock $clock)
    {
    }

    public function start(ResponseInterface $r, Identity $who): ResponseInterface
    {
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
        }
        return $this->c->clear($resp, self::COOKIE);
    }
}
