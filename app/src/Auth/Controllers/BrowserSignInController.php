<?php

declare(strict_types=1);

namespace ChatCms\Auth\Controllers;

use ChatCms\Auth\AuthStore;
use ChatCms\Auth\Flows;
use ChatCms\Auth\Http\Csrf;
use ChatCms\Auth\Http\ErrorPages;
use ChatCms\Auth\Http\Html;
use ChatCms\Auth\Http\Requests;
use ChatCms\Auth\RateLimiter;
use ChatCms\Auth\Sessions\BrowserSessions;
use ChatCms\Auth\Upstream\DevProvider;
use ChatCms\Auth\Upstream\UpstreamProvider;
use ChatCms\Config;
use ChatCms\Error\NotAllowed;
use ChatCms\Mcp\ActorResolver;
use ChatCms\Users\UserStore;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Browser sign-in for the site's own pages (the draft preview), no OAuth client involved:
 * GET /signin?return=… starts a flow of kind 'browser' and sends the person to the upstream login; the shared
 * GET /oauth/callback starts the session and redirects to the return path. Signed in already, GET /signin
 * shows who is signed in with the sign-out form (POST /signout, CSRF from BrowserSessions::csrfToken).
 * GET|POST /signin/dev is the dev provider's user picker (dev provider and CHATCMS_DEV_AUTH=1 only, else 404).
 */
final class BrowserSignInController
{
    /** The client name of a browser sign-in's actor (audit rows carry client_id null). */
    public const string CLIENT = 'browser';

    private const int RATE_LIMIT = 60;
    private const int RATE_WINDOW = 600;
    private const int MAX_RETURN = 2000;
    private const string DEFAULT_RETURN = '/signin';
    private const string EXPIRED = 'This sign-in has expired or was started in another browser. Start again.';

    private readonly Psr17Factory $http;
    private readonly ActorResolver $resolver;

    /** @param \Closure(): UpstreamProvider $upstream */
    public function __construct(
        private readonly Config $config,
        UserStore $users,
        private readonly bool $devAuth,
        private readonly Flows $flows,
        private readonly AuthStore $store,
        private readonly BrowserSessions $sessions,
        private readonly RateLimiter $limiter,
        private readonly Html $html,
        private readonly ErrorPages $errors,
        private readonly \Closure $upstream,
    ) {
        $this->http = new Psr17Factory();
        $this->resolver = new ActorResolver($config, $users);
    }

    /**
     * Only a site-relative path is honoured: starts with one '/', no '\', no control characters, at most
     * 2000 bytes; anything else becomes '/'. Null stays null (no return asked for).
     */
    public static function safeReturn(?string $v): ?string
    {
        if ($v === null) {
            return null;
        }
        if ($v === '' || strlen($v) > self::MAX_RETURN || $v[0] !== '/' || str_starts_with($v, '//')
            || str_contains($v, '\\') || preg_match('/[\x00-\x1f\x7f]/', $v) === 1) {
            return '/';
        }
        return $v;
    }

    public function signin(ServerRequestInterface $r): ResponseInterface
    {
        return $this->guard(fn (): ResponseInterface => $this->doSignin($r));
    }

    public function signout(ServerRequestInterface $r): ResponseInterface
    {
        return $this->guard(fn (): ResponseInterface => $this->doSignout($r));
    }

    public function devPage(ServerRequestInterface $r): ResponseInterface
    {
        return $this->guard(fn (): ResponseInterface => $this->doDevPage($r));
    }

    public function devChoose(ServerRequestInterface $r): ResponseInterface
    {
        return $this->guard(fn (): ResponseInterface => $this->doDevChoose($r));
    }

    /** @param \Closure(): ResponseInterface $fn */
    private function guard(\Closure $fn): ResponseInterface
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            return $this->errors->unexpected($e);
        }
    }

    private function doSignin(ServerRequestInterface $r): ResponseInterface
    {
        $return = self::safeReturn(Requests::str($r->getQueryParams(), 'return'));
        $who = $this->signedIn($r);
        if ($who !== null) {
            if ($return !== null) {
                return $this->redirect($return);
            }
            return $this->html->page('signin.html.twig', [
                'state' => 'signed_in',
                'name' => $who['name'],
                'role' => $who['role'],
                'csrf' => (string) $this->sessions->csrfToken($r),
            ]);
        }

        $wait = $this->limiter->hit('authorize', Requests::ip($r, $this->config->trustedProxies), self::RATE_LIMIT, self::RATE_WINDOW);
        if ($wait > 0) {
            return $this->html->page('error.html.twig', [
                'title' => 'Too many sign-in attempts',
                'message' => 'Please wait a few minutes and try again.',
            ], 429)->withHeader('Retry-After', (string) $wait);
        }

        $provider = ($this->upstream)();
        $flowId = $this->flows->create(['kind' => 'browser', 'return' => $return ?? self::DEFAULT_RETURN]);
        $state = bin2hex(random_bytes(32));
        $auth = $provider->authorizationUrl($state, $this->config->baseUrl . '/oauth/callback');
        $this->flows->update($flowId, static function (array $d) use ($provider): array {
            $d['upstream_started'] = true;
            $d['upstream_provider'] = $provider->name();
            return $d;
        });
        // The upstream PKCE verifier lives with its state, as in AuthorizeController::toUpstream().
        $this->store->put(AuthorizeController::STATE_KIND, $state, ['flow_ref' => Flows::ref($flowId), 'verifier' => $auth['verifier']], $this->flows->remaining($flowId));
        return $this->flows->setCookie($this->redirect($auth['url']), $flowId);
    }

    private function doSignout(ServerRequestInterface $r): ResponseInterface
    {
        if ($this->sessions->current($r) !== null
            && !$this->sessions->csrfMatches($r, Requests::str(Requests::form($r), 'csrf'))) {
            return $this->errors->page(400, 'This page has expired', 'Open the sign-in page again and sign out from there.', 'signout: CSRF mismatch');
        }
        // Without a session there is nothing to protect: the cookie is cleared either way.
        return $this->sessions->end($r, $this->html->page('signin.html.twig', ['state' => 'signed_out']));
    }

    private function doDevPage(ServerRequestInterface $r): ResponseInterface
    {
        if (!$this->devEnabled()) {
            return $this->notFound();
        }
        $state = Requests::str($r->getQueryParams(), 'state');
        $flowId = $this->devFlow($r, $state);
        if ($flowId === null) {
            return $this->errors->badRequest(self::EXPIRED, 'signin/dev: unknown state or state of another flow');
        }
        $csrf = Csrf::token();
        if ($this->flows->update($flowId, static fn (array $d): array => ['dev_csrf' => $csrf] + $d) === null) {
            return $this->errors->badRequest(self::EXPIRED, 'signin/dev: flow expired');
        }
        $users = array_map(static fn (array $u): array => [
            'value' => $u['provider'] . ':' . $u['id'],
            'name' => $u['name'],
            'role' => $u['role'],
        ], $this->config->users);
        return $this->html->page('dev-signin.html.twig', ['state' => $state, 'csrf' => $csrf, 'users' => $users]);
    }

    private function doDevChoose(ServerRequestInterface $r): ResponseInterface
    {
        if (!$this->devEnabled()) {
            return $this->notFound();
        }
        $form = Requests::form($r);
        $state = Requests::str($form, 'state');
        $flowId = $this->devFlow($r, $state);
        $flow = $flowId === null ? null : $this->flows->get($flowId);
        if ($flowId === null || $flow === null || $state === null) {
            return $this->errors->badRequest(self::EXPIRED, 'signin/dev: unknown state or state of another flow');
        }
        if (!Csrf::matches(is_string($flow['dev_csrf'] ?? null) ? $flow['dev_csrf'] : null, Requests::str($form, 'csrf'))) {
            return $this->errors->badRequest(self::EXPIRED, 'signin/dev: CSRF mismatch');
        }
        $choice = Requests::str($form, 'user');
        foreach ($this->config->users as $u) {
            if ($choice === $u['provider'] . ':' . $u['id']) {
                $dev = ($this->upstream)();
                assert($dev instanceof DevProvider);
                $code = $dev->mintCode($u['provider'], (string) $u['id'], $u['name']);
                return $this->redirect($this->config->baseUrl . '/oauth/callback?' . http_build_query(['code' => $code, 'state' => $state]));
            }
        }
        return $this->errors->badRequest('Choose one of the listed people.', 'signin/dev: unknown user');
    }

    /** The flow id when $state is a live upstream state of this browser's flow (not consumed here). */
    private function devFlow(ServerRequestInterface $r, ?string $state): ?string
    {
        $rec = $state === null || $state === '' ? null : $this->store->get(AuthorizeController::STATE_KIND, $state);
        $flowId = $this->flows->idFrom($r);
        if ($rec === null || $flowId === null || !is_string($rec['flow_ref'] ?? null) || !hash_equals($rec['flow_ref'], Flows::ref($flowId))) {
            return null;
        }
        $flow = $this->flows->get($flowId);
        return $flow !== null && ($flow['upstream_started'] ?? null) === true && !isset($flow['identity']) ? $flowId : null;
    }

    /** The dev picker exists only with the dev provider configured and CHATCMS_DEV_AUTH=1. */
    private function devEnabled(): bool
    {
        if (!$this->devAuth || ($this->config->signin['provider'] ?? null) !== 'dev') {
            return false;
        }
        try {
            return ($this->upstream)() instanceof DevProvider;
        } catch (\Throwable) {
            return false;
        }
    }

    /** The session's person while still on the allow-list. @return array{name:string, role:string}|null */
    private function signedIn(ServerRequestInterface $r): ?array
    {
        $s = $this->sessions->current($r);
        if ($s === null) {
            return null;
        }
        try {
            $actor = $this->resolver->resolve(['provider' => $s['provider'], 'uid' => $s['uid'], 'client' => self::CLIENT]);
        } catch (NotAllowed) {
            return null;
        }
        return ['name' => $s['name'], 'role' => $actor->role->value];
    }

    private function redirect(string $location): ResponseInterface
    {
        return $this->http->createResponse(302)->withHeader('Location', $location)->withHeader('Cache-Control', 'no-store');
    }

    private function notFound(): ResponseInterface
    {
        return $this->http->createResponse(404)
            ->withHeader('Content-Type', 'text/plain; charset=utf-8')
            ->withBody($this->http->createStream('Not found'));
    }
}
