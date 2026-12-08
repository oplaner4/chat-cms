<?php

declare(strict_types=1);

namespace ChatCms\Auth;

use ChatCms\Auth\Clients\ClientRegistry;
use ChatCms\Auth\Repositories\AccessTokenRepository;
use ChatCms\Auth\Repositories\AuthCodeRepository;
use ChatCms\Auth\Repositories\ClientRepository;
use ChatCms\Auth\Repositories\RefreshTokenRepository;
use ChatCms\Auth\Repositories\ScopeRepository;
use ChatCms\Clock;
use ChatCms\Config;
use ChatCms\Paths;
use ChatCms\Store\AuditLog;
use ChatCms\Users\UserStore;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\CryptKey;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use League\OAuth2\Server\Grant\RefreshTokenGrant;

/**
 * Builds league's AuthorizationServer: authorization code grant (60 s codes, PKCE required for our
 * public clients) and refresh token grant (rotation on every use); access tokens 1 h, refresh tokens 30 d.
 */
final class ServerFactory
{
    private Keys $keys;

    public function __construct(
        private Paths $p,
        private Config $c,
        private AuthStore $s,
        private TokenFamilies $f,
        private ClientRegistry $clients,
        private Clock $clock,
        private UserStore $users,
    ) {
        $this->keys = new Keys($p);
    }

    /**
     * One server per HTTP request: its repositories share a fresh ExchangeContext.
     *
     * @param string|null $resource the pending authorization's resource; required when the server
     *                              completes an authorization request (issues a code), unused otherwise
     */
    public function authorizationServer(?string $resource = null): AuthorizationServer
    {
        $context = new ExchangeContext($resource);
        $accessTokens = new AccessTokenRepository($this->s, $this->f, $context, $this->clients, $this->clock);
        $refreshTokens = new RefreshTokenRepository($this->f, $context, $this->clock, $this->c, $this->users);
        $codes = new AuthCodeRepository($this->s, $this->f, $context, $this->clock, new AuditLog($this->p, $this->clock));

        $server = new AuthorizationServer(
            new ClientRepository($this->clients),
            $accessTokens,
            new ScopeRepository(),
            new CryptKey($this->keys->privateKeyPath(), null, true),
            $this->keys->encryptionKey(),
        );
        $server->setDefaultScope(ScopeRepository::SCOPE);

        $codeGrant = new AuthCodeGrant($codes, $refreshTokens, new \DateInterval('PT60S'));
        $codeGrant->setRefreshTokenTTL(new \DateInterval('P30D'));
        $server->enableGrantType($codeGrant, new \DateInterval('PT1H'));

        $refreshGrant = new RefreshTokenGrant($refreshTokens);
        $refreshGrant->setRefreshTokenTTL(new \DateInterval('P30D'));
        $server->enableGrantType($refreshGrant, new \DateInterval('PT1H'));

        return $server;
    }

    public function publicKeyPath(): string
    {
        return $this->keys->publicKeyPath();
    }
}
