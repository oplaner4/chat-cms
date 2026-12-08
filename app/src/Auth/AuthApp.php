<?php

declare(strict_types=1);

namespace ChatCms\Auth;

use ChatCms\App;
use ChatCms\Auth\Clients\ClientRegistry;
use ChatCms\Auth\Controllers\AuthorizeController;
use ChatCms\Auth\Controllers\BrowserSignInController;
use ChatCms\Auth\Controllers\CallbackController;
use ChatCms\Auth\Controllers\MetadataController;
use ChatCms\Auth\Controllers\PreviewController;
use ChatCms\Auth\Controllers\RegistrationController;
use ChatCms\Auth\Controllers\TokenController;
use ChatCms\Auth\Http\Cookies;
use ChatCms\Auth\Http\ErrorPages;
use ChatCms\Auth\Http\Html;
use ChatCms\Auth\Http\Router;
use ChatCms\Auth\Sessions\BrowserSessions;
use ChatCms\Auth\Upstream\UpstreamFactory;
use ChatCms\Auth\Upstream\UpstreamProvider;

/** Wires the OAuth authorization server and the browser sign-in, and registers their routes. */
final class AuthApp
{
    private ?UpstreamProvider $upstreamProvider;

    private function __construct(
        private readonly App $app,
        public readonly AuthStore $store,
        public readonly ClientRegistry $clients,
        public readonly TokenFamilies $families,
        public readonly BrowserSessions $sessions,
        public readonly ServerFactory $server,
        public readonly Cookies $cookies,
        public readonly Html $html,
        public readonly ErrorPages $errors,
        public readonly RateLimiter $limiter,
        public readonly Flows $flows,
        private readonly UpstreamFactory $upstreamFactory,
        private readonly bool $devAuth,
        ?UpstreamProvider $upstream,
    ) {
        $this->upstreamProvider = $upstream;
    }

    /** @param UpstreamProvider|null $upstream tests inject a fake; otherwise built from config on first use */
    public static function boot(App $app, bool $devAuth, ?UpstreamProvider $upstream = null): self
    {
        $clock = $app->clock;
        $store = new AuthStore($app->paths, $clock);
        $clients = new ClientRegistry($store, $clock);
        $families = new TokenFamilies($store, $clock, $app->audit);
        $cookies = new Cookies($app->config);
        $html = new Html($app->paths);
        return new self(
            $app,
            $store,
            $clients,
            $families,
            new BrowserSessions($store, $cookies, $clock),
            new ServerFactory($app->paths, $app->config, $store, $families, $clients, $clock, $app->users),
            $cookies,
            $html,
            new ErrorPages($html, $app->paths, $clock),
            new RateLimiter($store, $clock),
            new Flows($store, $cookies, $clock),
            new UpstreamFactory($app->config, $devAuth, $store),
            $devAuth,
            $upstream,
        );
    }

    /**
     * Ends every token family and browser session of "provider:id".
     *
     * @return array{families:int, sessions:int}
     */
    public function revokeUser(string $user): array
    {
        return (new UserRevocation($this->families, $this->sessions, $this->app->audit))->revoke($user);
    }

    /** The upstream sign-in provider (GitHub, OIDC or dev), built on first use. */
    public function upstream(): UpstreamProvider
    {
        return $this->upstreamProvider ??= $this->upstreamFactory->provider();
    }

    public function routes(Router $r): void
    {
        $config = $this->app->config;
        $upstream = fn (): UpstreamProvider => $this->upstream();

        $metadata = new MetadataController($config);
        $r->add('GET', '/.well-known/oauth-authorization-server', $metadata);
        $r->add('GET', '/.well-known/openid-configuration', $metadata);

        $r->add('POST', '/oauth/register', new RegistrationController($this->clients, $this->limiter, $config->trustedProxies));

        $authorize = new AuthorizeController($config, $this->clients, $this->server, $this->limiter, $this->flows, $this->store, $this->cookies, $this->html, $this->errors, $upstream, $this->app->audit);
        $r->add('GET', '/oauth/authorize', $authorize->authorize(...));
        $r->add('POST', '/oauth/consent', $authorize->consent(...));

        $callback = new CallbackController($config, $this->app->users, $this->clients, $this->server, $this->flows, $this->store, $this->sessions, $this->app->audit, $this->app->clock, $this->html, $this->errors, $upstream);
        $r->add('GET', '/oauth/callback', $callback->callback(...));
        $r->add('POST', '/oauth/continue', $callback->continue(...));

        $token = new TokenController($config, $this->server, $this->families, new Keys($this->app->paths), $this->limiter, $this->errors);
        $r->add('POST', '/oauth/token', $token->token(...));
        $r->add('POST', '/oauth/revoke', $token->revoke(...));

        $browser = new BrowserSignInController($config, $this->app->users, $this->devAuth, $this->flows, $this->store, $this->sessions, $this->limiter, $this->html, $this->errors, $upstream);
        $r->add('GET', '/signin', $browser->signin(...));
        $r->add('POST', '/signout', $browser->signout(...));
        $r->add('GET', '/signin/dev', $browser->devPage(...));
        $r->add('POST', '/signin/dev', $browser->devChoose(...));

        $preview = new PreviewController($this->app->paths, $config, $this->app->users, $this->sessions);
        $r->add('GET', '/_preview', $preview->root(...));
        $r->add('GET', '/_preview/*', $preview->serve(...));
    }
}
