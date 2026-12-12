<?php

declare(strict_types=1);

namespace ChatCms\Auth\Controllers;

use ChatCms\Auth\AuthStore;
use ChatCms\Auth\Clients\ClientRegistry;
use ChatCms\Auth\Entities\ScopeEntity;
use ChatCms\Auth\Entities\UserEntity;
use ChatCms\Auth\Flows;
use ChatCms\Auth\Http\Csrf;
use ChatCms\Auth\Http\ErrorPages;
use ChatCms\Auth\Http\Html;
use ChatCms\Auth\Http\Requests;
use ChatCms\Auth\Repositories\ClientRepository;
use ChatCms\Auth\Repositories\ScopeRepository;
use ChatCms\Auth\ServerFactory;
use ChatCms\Auth\Sessions\BrowserSessions;
use ChatCms\Auth\Upstream\Identity;
use ChatCms\Auth\Upstream\UpstreamProvider;
use ChatCms\Actor;
use ChatCms\Clock;
use ChatCms\Config;
use ChatCms\Error\NotAllowed;
use ChatCms\Error\UpstreamFailed;
use ChatCms\Mcp\ActorResolver;
use ChatCms\Role;
use ChatCms\Store\AuditLog;
use ChatCms\Users\EmailTrust;
use ChatCms\Users\UserLinker;
use ChatCms\Users\UserStore;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * GET /oauth/callback (back from the upstream sign-in: allow-list check; for an OAuth flow the issued
 * page, for a browser flow a session and a redirect to its return path) and
 * POST /oauth/continue (issues the authorization code to the client).
 */
final class CallbackController
{
    private const string NOT_ALLOWED = 'This account is not allowed to edit this site.';
    private const string EXPIRED = 'This sign-in has expired or was started in another browser. Go back to the application and connect again.';

    private readonly Psr17Factory $http;
    private readonly ActorResolver $resolver;
    /** @var \Closure(Identity): bool */
    private readonly \Closure $link;

    /**
     * @param \Closure(): UpstreamProvider     $upstream
     * @param (\Closure(Identity): bool)|null $link     tests inject one; otherwise UserLinker::link()
     */
    public function __construct(
        private readonly Config $config,
        private readonly UserStore $users,
        private readonly ClientRegistry $clients,
        private readonly ServerFactory $server,
        private readonly Flows $flows,
        private readonly AuthStore $store,
        private readonly BrowserSessions $sessions,
        private readonly AuditLog $audit,
        Clock $clock,
        private readonly Html $html,
        private readonly ErrorPages $errors,
        private readonly \Closure $upstream,
        ?\Closure $link = null,
    ) {
        $this->http = new Psr17Factory();
        $this->resolver = new ActorResolver($config, $users);
        $this->link = $link ?? (new UserLinker($users, $config, $audit, $clock))->link(...);
    }

    public function callback(ServerRequestInterface $r): ResponseInterface
    {
        try {
            return $this->doCallback($r);
        } catch (\Throwable $e) {
            return $this->errors->unexpected($e);
        }
    }

    public function continue(ServerRequestInterface $r): ResponseInterface
    {
        try {
            return $this->doContinue($r);
        } catch (\Throwable $e) {
            return $this->errors->unexpected($e);
        }
    }

    private function doCallback(ServerRequestInterface $r): ResponseInterface
    {
        $q = $r->getQueryParams();
        $state = Requests::str($q, 'state');
        $rec = $state === null || $state === '' ? null : $this->store->take(AuthorizeController::STATE_KIND, $state);
        $flowId = $this->flows->idFrom($r);
        $verifier = self::stateVerifier($rec, $flowId);
        if ($verifier === null || $flowId === null) {
            return $this->errors->badRequest(self::EXPIRED, 'callback: unknown state or state of another flow');
        }
        $flow = $this->flows->get($flowId);
        $kind = $flow['kind'] ?? null;
        if ($flow === null || !self::awaitsCallback($flow)) {
            return $this->errors->badRequest(self::EXPIRED, 'callback: flow missing, not approved or already signed in');
        }

        $provider = ($this->upstream)();
        $code = Requests::str($q, 'code');
        if (isset($q['error']) || $code === null || $code === '') {
            return $this->deny($flowId, new UpstreamFailed('The sign-in at ' . self::providerLabel($provider->name()) . ' was cancelled or did not complete. Go back to the application and try again.'), $provider->name());
        }
        try {
            $who = $provider->identity($code, $verifier, $this->config->baseUrl . '/oauth/callback');
        } catch (UpstreamFailed $e) {
            return $this->deny($flowId, $e, $provider->name());
        }

        $clientId = $kind === 'oauth' ? (string) $flow['client_id'] : BrowserSignInController::CLIENT;
        try {
            $actor = $this->resolveOrLink($who, $clientId);
        } catch (NotAllowed) {
            return $this->deny($flowId, null, $who->provider, $who, $this->untrustedPending($who));
        }
        if ($kind === 'browser') {
            return $this->finishBrowserSignIn($r, $flowId, $flow, $actor, $who);
        }
        $client = $this->clients->find($clientId);
        if ($client === null) {
            $this->flows->delete($flowId);
            return $this->flows->clearCookie($this->errors->badRequest(self::EXPIRED, 'callback: client vanished'));
        }

        $csrf = Csrf::token();
        $updated = $this->flows->update($flowId, static function (array $d) use ($who, $csrf): array {
            $d['identity'] = ['provider' => $who->provider, 'uid' => $who->uid, 'name' => $who->displayName];
            $d['csrf'] = $csrf;
            return $d;
        });
        if ($updated === null) {
            return $this->errors->badRequest(self::EXPIRED, 'callback: flow expired during sign-in');
        }
        $this->audit->append($actor, 'signin', ['provider' => $who->provider, 'uid' => $who->uid, 'client_id' => $clientId]);

        $res = $this->html->page('issued.html.twig', [
            'name' => $who->displayName,
            'provider' => self::providerLabel($who->provider),
            'role' => $actor->role->value,
            'client_name' => $client->name,
            'csrf' => $csrf,
        ], 200, AuthorizeController::origin((string) $flow['redirect_uri']));
        return $this->sessions->start($res, $who, $r);
    }

    /**
     * The upstream PKCE verifier the state carries, or null when the state is unknown or not of this flow.
     *
     * @param array<string, mixed>|null $rec
     */
    private static function stateVerifier(?array $rec, ?string $flowId): ?string
    {
        // The state is single use and must belong to the flow of this very browser; it carries the
        // upstream PKCE verifier issued with it.
        if ($rec === null || $flowId === null || !is_string($rec['flow_ref'] ?? null) || !hash_equals($rec['flow_ref'], Flows::ref($flowId))
            || !is_string($rec['verifier'] ?? null)) {
            return null;
        }
        return $rec['verifier'];
    }

    /**
     * An OAuth or browser flow that was approved, sent to the upstream sign-in and is not signed in yet.
     *
     * @param array<string, mixed> $flow
     */
    private static function awaitsCallback(array $flow): bool
    {
        $kind = $flow['kind'] ?? null;
        return in_array($kind, ['oauth', 'browser'], true) && ($flow['upstream_started'] ?? null) === true && !isset($flow['identity']);
    }

    /**
     * Browser sign-in: the flow ends here; a session, then back to the page that asked.
     *
     * @param array<string, mixed> $flow
     */
    private function finishBrowserSignIn(ServerRequestInterface $r, string $flowId, array $flow, Actor $actor, Identity $who): ResponseInterface
    {
        if ($this->flows->take($flowId) === null) {
            return $this->errors->badRequest(self::EXPIRED, 'callback: browser flow already used');
        }
        $this->audit->append($actor, 'signin', ['provider' => $who->provider, 'uid' => $who->uid, 'client_id' => null]);
        $return = BrowserSignInController::safeReturn(is_string($flow['return'] ?? null) ? $flow['return'] : null) ?? '/';
        $res = $this->http->createResponse(302)->withHeader('Location', $return)->withHeader('Cache-Control', 'no-store');
        return $this->sessions->start($this->flows->clearCookie($res), $who, $r);
    }

    /** @throws NotAllowed */
    private function resolveOrLink(Identity $who, string $clientId): Actor
    {
        $subject = ['provider' => $who->provider, 'uid' => $who->uid, 'client' => $clientId];
        try {
            return $this->resolver->resolve($subject);
        } catch (NotAllowed $e) {
            // Not allowed yet: maybe a person added from the chat whose e-mail this sign-in proves.
            // When nothing was linked, a second callback of the same identity may have linked it just now:
            // resolving again either finds that or denies.
            ($this->link)($who);
            return $this->resolver->resolve($subject);
        }
    }

    /** True when a pending entry exists for the identity's e-mail but the provider did not vouch for it. */
    private function untrustedPending(Identity $who): bool
    {
        if ($who->email === null || EmailTrust::trusted($who, $this->config->trustedEmailDomains()) !== null) {
            return false;
        }
        $pending = $this->users->findByEmail($who->email);
        return $pending !== null && $pending->pending();
    }

    private function doContinue(ServerRequestInterface $r): ResponseInterface
    {
        $flowId = $this->flows->idFrom($r);
        $flow = $flowId === null ? null : $this->flows->get($flowId);
        if ($flowId === null || $flow === null || !self::signedInOAuthFlow($flow)) {
            return $this->errors->badRequest(self::EXPIRED, 'continue: no signed-in flow');
        }
        if (!Csrf::matches(is_string($flow['csrf'] ?? null) ? $flow['csrf'] : null, Requests::str(Requests::form($r), 'csrf'))) {
            return $this->errors->badRequest('This page has expired. Go back to the application and connect again.', 'continue: CSRF mismatch');
        }
        // Single use: whoever takes the flow first completes it.
        $flow = $this->flows->take($flowId);
        if ($flow === null || !is_array($flow['identity'] ?? null)) {
            return $this->flows->clearCookie($this->errors->badRequest(self::EXPIRED, 'continue: flow already used'));
        }
        $identity = $flow['identity'];
        $provider = (string) ($identity['provider'] ?? '');
        $uid = (string) ($identity['uid'] ?? '');
        $clientId = (string) $flow['client_id'];
        $redirect = (string) $flow['redirect_uri'];

        try {
            $this->resolver->resolve(['provider' => $provider, 'uid' => $uid, 'client' => $clientId]);
        } catch (NotAllowed) {
            return $this->denyRemoved($r, $identity, $provider, $uid, $clientId);
        }
        $client = $this->clients->find($clientId);
        $entity = (new ClientRepository($this->clients))->getClientEntity($clientId);
        if ($client === null || $entity === null || ClientRegistry::matchRedirect($redirect, $client->redirectUris) === null) {
            return $this->flows->clearCookie($this->errors->badRequest(self::EXPIRED, 'continue: client or redirect no longer registered'));
        }

        $request = self::approvedRequest($entity, $redirect, $flow, $provider, $uid);

        $res = $this->server->authorizationServer((string) $flow['resource'])
            ->completeAuthorizationRequest($request, $this->http->createResponse());
        $location = $res->getHeaderLine('Location');
        $location .= (str_contains($location, '?') ? '&' : '?') . 'iss=' . rawurlencode($this->config->baseUrl);
        $this->clients->markUsed($clientId);

        return $this->flows->clearCookie(
            $this->http->createResponse(302)->withHeader('Location', $location)->withHeader('Cache-Control', 'no-store'),
        );
    }

    /**
     * A flow of the OAuth kind that holds a signed-in identity.
     *
     * @param array<string, mixed> $flow
     */
    private static function signedInOAuthFlow(array $flow): bool
    {
        return ($flow['kind'] ?? null) === 'oauth' && is_array($flow['identity'] ?? null);
    }

    /**
     * Removed from the allow-list since the callback: audited, and the browser session ends too.
     *
     * @param array<mixed> $identity
     */
    private function denyRemoved(ServerRequestInterface $r, array $identity, string $provider, string $uid, string $clientId): ResponseInterface
    {
        $this->audit->append(null, 'signin.denied', [
            'provider' => $provider,
            'uid' => $uid,
            'display_name' => is_string($identity['name'] ?? null) ? $identity['name'] : null,
            'client_id' => $clientId,
        ]);
        $res = $this->html->page('denied.html.twig', ['title' => 'Access denied', 'message' => self::NOT_ALLOWED], 403);
        return $this->sessions->end($r, $this->flows->clearCookie($res));
    }

    /**
     * The approved authorization request the code is issued for.
     *
     * @param array<string, mixed> $flow
     */
    private static function approvedRequest(ClientEntityInterface $entity, string $redirect, array $flow, string $provider, string $uid): AuthorizationRequest
    {
        $request = new AuthorizationRequest();
        $request->setGrantTypeId('authorization_code');
        $request->setClient($entity);
        $request->setRedirectUri($redirect);
        if (is_string($flow['state'] ?? null) && $flow['state'] !== '') {
            $request->setState($flow['state']);
        }
        $request->setScopes([new ScopeEntity(ScopeRepository::SCOPE)]);
        $request->setCodeChallenge((string) $flow['code_challenge']);
        $request->setCodeChallengeMethod('S256');
        $request->setUser(UserEntity::of($provider, $uid));
        $request->setAuthorizationApproved(true);
        return $request;
    }

    /** Ends the flow with the denied page; audit signin.denied (no actor); the cause of a failure goes to the auth error log. */
    private function deny(string $flowId, ?UpstreamFailed $e, string $provider, ?Identity $who = null, bool $emailNotTrusted = false): ResponseInterface
    {
        $this->flows->delete($flowId);
        if ($e?->detail !== null) {
            $this->errors->log(UpstreamFailed::class, "callback ({$provider}): {$e->detail}");
        }
        $this->audit->append(null, 'signin.denied', [
            'provider' => $who?->provider ?? $provider,
            'uid' => $who?->uid,
            'display_name' => $who?->displayName,
        ] + ($emailNotTrusted ? ['reason' => 'email_not_trusted'] : []));
        $res = $this->html->page('denied.html.twig', [
            'title' => $e === null ? 'Access denied' : 'Sign-in did not complete',
            'message' => $e === null ? self::NOT_ALLOWED : $e->getMessage(),
            'config_line' => $who !== null && !$this->anyAdmin() ? self::configLine($who) : null,
        ], 403);
        return $this->flows->clearCookie($res);
    }

    /**
     * Whether the site has an admin: in config.php, or linked from the chat (a pending invitation is none yet). Until
     * it has one, the denied page offers the person's own account as the config.php line that makes them admin.
     * A list that cannot be read counts as having one, so the account is then not shown.
     */
    private function anyAdmin(): bool
    {
        foreach ($this->config->users as $u) {
            if ($u['role'] === Role::Admin->value) {
                return true;
            }
        }
        try {
            foreach ($this->users->all() as $m) {
                if ($m->role === Role::Admin && !$m->pending()) {
                    return true;
                }
            }
        } catch (\RuntimeException) {
            return true;
        }
        return false;
    }

    private static function configLine(Identity $who): string
    {
        return "['provider' => " . var_export($who->provider, true) . ", 'id' => " . var_export($who->uid, true)
            . ", 'name' => " . var_export($who->displayName, true) . ", 'role' => 'admin'],";
    }

    private static function providerLabel(string $name): string
    {
        return match ($name) {
            'github' => 'GitHub',
            'oidc' => 'your sign-in provider',
            'dev' => 'the development sign-in',
            default => $name,
        };
    }
}
