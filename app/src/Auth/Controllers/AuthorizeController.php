<?php

declare(strict_types=1);

namespace ChatCms\Auth\Controllers;

use ChatCms\Auth\AuthStore;
use ChatCms\Auth\Clients\ClientRecord;
use ChatCms\Auth\Clients\ClientRegistry;
use ChatCms\Auth\Flows;
use ChatCms\Auth\Http\Cookies;
use ChatCms\Auth\Http\Csrf;
use ChatCms\Auth\Http\ErrorPages;
use ChatCms\Auth\Http\Html;
use ChatCms\Auth\Http\Requests;
use ChatCms\Auth\RateLimiter;
use ChatCms\Auth\Repositories\ScopeRepository;
use ChatCms\Auth\ServerFactory;
use ChatCms\Auth\Upstream\UpstreamProvider;
use ChatCms\Config;
use ChatCms\Store\AuditLog;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * GET /oauth/authorize and POST /oauth/consent. The person approves the client (for this exact
 * client_id and redirect URI) before they are sent to the upstream sign-in; no code without that.
 */
final class AuthorizeController
{
    public const string CONSENT_KIND = 'consents';
    public const string CONSENT_COOKIE = 'chatcms_consent';
    public const int CONSENT_TTL = 30 * 86400;
    public const string STATE_KIND = 'states';

    private const int RATE_LIMIT = 60;
    private const int RATE_WINDOW = 600;
    private const int MAX_STATE = 1024;
    private const string CHALLENGE = '/^[A-Za-z0-9\-._~]{43,128}$/D';

    private readonly Psr17Factory $http;

    /** @param \Closure(): UpstreamProvider $upstream */
    public function __construct(
        private readonly Config $config,
        private readonly ClientRegistry $clients,
        private readonly ServerFactory $server,
        private readonly RateLimiter $limiter,
        private readonly Flows $flows,
        private readonly AuthStore $store,
        private readonly Cookies $cookies,
        private readonly Html $html,
        private readonly ErrorPages $errors,
        private readonly \Closure $upstream,
        private readonly AuditLog $audit,
    ) {
        $this->http = new Psr17Factory();
    }

    public function authorize(ServerRequestInterface $r): ResponseInterface
    {
        try {
            return $this->doAuthorize($r);
        } catch (\Throwable $e) {
            return $this->errors->unexpected($e);
        }
    }

    public function consent(ServerRequestInterface $r): ResponseInterface
    {
        try {
            return $this->doConsent($r);
        } catch (\Throwable $e) {
            return $this->errors->unexpected($e);
        }
    }

    private function doAuthorize(ServerRequestInterface $r): ResponseInterface
    {
        $wait = $this->limiter->hit('authorize', Requests::ip($r, $this->config->trustedProxies), self::RATE_LIMIT, self::RATE_WINDOW);
        if ($wait > 0) {
            return $this->html->page('error.html.twig', [
                'title' => 'Too many sign-in attempts',
                'message' => 'Please wait a few minutes and try again.',
            ], 429)->withHeader('Retry-After', (string) $wait);
        }

        $q = $r->getQueryParams();

        // Until client and redirect URI are known to match, errors are shown here, never redirected.
        $clientId = Requests::str($q, 'client_id');
        if ($clientId === null || $clientId === '') {
            return $this->errors->badRequest('The application did not say which application it is. Go back to it and connect again.', 'authorize: missing client_id');
        }
        $client = $this->clients->find($clientId);
        if ($client === null) {
            return $this->errors->badRequest('This application is not known to this site. Go back to it and connect again.', 'authorize: unknown client ' . $clientId);
        }
        $redirect = Requests::str($q, 'redirect_uri');
        // https: exact string equality; http loopback: any port (RFC 8252 §7.3), all else equal.
        $registered = $redirect === null ? null : ClientRegistry::matchRedirect($redirect, $client->redirectUris);
        if ($redirect === null || $registered === null) {
            return $this->errors->badRequest('The application asked to return to an address it did not register.', 'authorize: redirect_uri does not match client ' . $clientId);
        }

        $rawState = $q['state'] ?? null;
        if ($rawState !== null && (!is_string($rawState) || strlen($rawState) > self::MAX_STATE)) {
            return $this->redirectError($redirect, null, 'invalid_request', 'state must be a string of at most ' . self::MAX_STATE . ' characters');
        }
        $state = $rawState === '' ? null : $rawState;

        $invalid = $this->invalidParams($q, $redirect, $state);
        if ($invalid !== null) {
            return $invalid;
        }
        $challenge = (string) Requests::str($q, 'code_challenge');

        $leagueQuery = self::leagueQuery($q, $registered);
        try {
            $request = $this->server->authorizationServer()->validateAuthorizationRequest($r->withQueryParams($leagueQuery));
        } catch (OAuthServerException $e) {
            return $this->redirectError($redirect, $state, $e->getErrorType(), $e->getMessage());
        }

        $flowId = $this->flows->create([
            'kind' => 'oauth',
            'client_id' => $client->clientId,
            'redirect_uri' => $redirect,
            'state' => $state,
            'code_challenge' => $challenge,
            'scopes' => array_map(static fn (ScopeEntityInterface $s): string => $s->getIdentifier(), $request->getScopes()),
            'resource' => $this->resource(),
            'csrf' => Csrf::token(),
        ]);
        $flow = $this->flows->get($flowId) ?? throw new \RuntimeException('Flow vanished');

        if ($this->hasConsent($r, $client->clientId, $redirect)) {
            $res = $this->toUpstream($flowId);
        } else {
            $res = $this->consentPage($client, $redirect, (string) $flow['csrf']);
        }
        return $this->flows->setCookie($res, $flowId);
    }

    /**
     * The error redirect for the first unsupported or invalid parameter after state, null when all are valid.
     *
     * @param array<mixed> $q
     */
    private function invalidParams(array $q, string $redirect, ?string $state): ?ResponseInterface
    {
        if (Requests::str($q, 'response_type') !== 'code') {
            return $this->redirectError($redirect, $state, 'unsupported_response_type', 'response_type must be code');
        }
        // PKCE: S256 only, and the method must be explicit (league would default a bare challenge to plain).
        if (Requests::str($q, 'code_challenge_method') !== 'S256') {
            return $this->redirectError($redirect, $state, 'invalid_request', 'code_challenge_method must be S256');
        }
        $challenge = Requests::str($q, 'code_challenge');
        if ($challenge === null || preg_match(self::CHALLENGE, $challenge) !== 1) {
            return $this->redirectError($redirect, $state, 'invalid_request', 'code_challenge must be 43 to 128 characters of A-Z a-z 0-9 - . _ ~');
        }
        if (Requests::str($q, 'resource') !== $this->resource()) {
            return $this->redirectError($redirect, $state, 'invalid_target', 'resource must be ' . $this->resource());
        }
        return null;
    }

    /**
     * league sees the registered URI (its own loopback rule leaves out localhost) and only the scopes
     * this server knows: unknown ones (offline_access, openid, ...) are ignored, the token gets 'site'.
     *
     * @param array<mixed> $q
     * @return array<mixed>
     */
    private static function leagueQuery(array $q, string $registered): array
    {
        $leagueQuery = ['redirect_uri' => $registered] + $q;
        $scope = ScopeRepository::knownScopes(Requests::str($q, 'scope'));
        if ($scope === null) {
            unset($leagueQuery['scope']);
        } else {
            $leagueQuery['scope'] = $scope;
        }
        return $leagueQuery;
    }

    private function doConsent(ServerRequestInterface $r): ResponseInterface
    {
        $flowId = $this->flows->idFrom($r);
        $flow = $flowId === null ? null : $this->flows->get($flowId);
        if ($flowId === null || $flow === null || ($flow['kind'] ?? null) !== 'oauth') {
            return $this->errors->badRequest('This sign-in has expired or was started in another browser. Go back to the application and connect again.', 'consent: no flow');
        }
        $form = Requests::form($r);
        if (!Csrf::matches(is_string($flow['csrf'] ?? null) ? $flow['csrf'] : null, Requests::str($form, 'csrf'))) {
            return $this->errors->badRequest('This page has expired. Go back to the application and connect again.', 'consent: CSRF mismatch');
        }
        if (isset($flow['identity'])) {
            return $this->errors->badRequest('This sign-in was already completed. Go back to the application and connect again.', 'consent: flow already signed in');
        }
        if (isset($flow['upstream_started'])) {
            return $this->errors->badRequest('This sign-in was already approved. Finish it in the window that opened, or go back to the application and connect again.', 'consent: flow already approved');
        }
        $redirect = (string) $flow['redirect_uri'];
        $state = is_string($flow['state'] ?? null) ? $flow['state'] : null;

        return match (Requests::str($form, 'decision')) {
            'deny' => $this->denyConsent($flowId, $redirect, $state),
            'approve' => $this->approveConsent($flowId, (string) $flow['client_id'], $redirect),
            default => $this->errors->badRequest('Choose Approve or Deny.', 'consent: no decision'),
        };
    }

    private function denyConsent(string $flowId, string $redirect, ?string $state): ResponseInterface
    {
        $this->flows->delete($flowId);
        return $this->flows->clearCookie($this->redirectError($redirect, $state, 'access_denied', 'The person declined to connect the application'));
    }

    /** Remembers the consent for this browser, then continues to the upstream sign-in. */
    private function approveConsent(string $flowId, string $clientId, string $redirect): ResponseInterface
    {
        $consentId = bin2hex(random_bytes(32));
        $this->store->put(self::CONSENT_KIND, $consentId, [
            'client_id' => $clientId,
            'redirect_uris_hash' => hash('sha256', ClientRegistry::redirectKey($redirect)),
        ], self::CONSENT_TTL);
        $client = $this->clients->find($clientId);
        $this->audit->append(null, 'consent.given', ['client_id' => $clientId, 'client_name' => $client?->name]);
        $res = $this->toUpstream($flowId);
        return $this->cookies->set($res, self::CONSENT_COOKIE, $consentId, self::CONSENT_TTL);
    }

    /** This browser approved this client_id and redirect URI (loopback: any port) within the last 30 days. */
    private function hasConsent(ServerRequestInterface $r, string $clientId, string $redirect): bool
    {
        $id = $this->cookies->read($r, self::CONSENT_COOKIE);
        $rec = $id === null ? null : $this->store->get(self::CONSENT_KIND, $id);
        return $rec !== null
            && ($rec['client_id'] ?? null) === $clientId
            && is_string($rec['redirect_uris_hash'] ?? null)
            && hash_equals($rec['redirect_uris_hash'], hash('sha256', ClientRegistry::redirectKey($redirect)));
    }

    /**
     * A single-use upstream state bound to the flow, carrying the upstream PKCE verifier issued with it
     * ({flow_ref, verifier}). The flow is marked upstream_started once: a second approval is refused.
     */
    private function toUpstream(string $flowId): ResponseInterface
    {
        $remaining = $this->flows->remaining($flowId);
        if ($remaining <= 0) {
            return $this->errors->badRequest('This sign-in has expired. Go back to the application and connect again.', 'consent: flow expired');
        }
        $provider = ($this->upstream)();
        $first = false;
        $updated = $this->flows->update($flowId, static function (array $d) use ($provider, &$first): array {
            if (!isset($d['upstream_started'])) {
                $first = true;
                $d['upstream_started'] = true;
                $d['upstream_provider'] = $provider->name();
            }
            return $d;
        });
        if ($updated === null) {
            return $this->errors->badRequest('This sign-in has expired. Go back to the application and connect again.', 'consent: flow expired');
        }
        if (!$first) {
            return $this->errors->badRequest('This sign-in was already approved. Finish it in the window that opened, or go back to the application and connect again.', 'consent: flow already approved');
        }
        $upstreamState = bin2hex(random_bytes(32));
        $auth = $provider->authorizationUrl($upstreamState, $this->callbackUrl());
        $this->store->put(self::STATE_KIND, $upstreamState, ['flow_ref' => Flows::ref($flowId), 'verifier' => $auth['verifier']], $remaining);
        return $this->http->createResponse(302)
            ->withHeader('Location', $auth['url'])
            ->withHeader('Cache-Control', 'no-store');
    }

    private function consentPage(ClientRecord $client, string $redirect, string $csrf): ResponseInterface
    {
        $host = (string) parse_url($redirect, PHP_URL_HOST);
        $prefix = strtolower((string) parse_url($redirect, PHP_URL_SCHEME)) . '://';
        $parts = ['prefix' => '', 'host' => '', 'rest' => $redirect];
        if ($host !== '' && strcasecmp(substr($redirect, 0, strlen($prefix)), $prefix) === 0
            && strcasecmp(substr($redirect, strlen($prefix), strlen($host)), $host) === 0) {
            $parts = [
                'prefix' => substr($redirect, 0, strlen($prefix)),
                'host' => substr($redirect, strlen($prefix), strlen($host)),
                'rest' => substr($redirect, strlen($prefix) + strlen($host)),
            ];
        }
        $loopback = in_array(strtolower(trim($host, '[]')), ['localhost', '127.0.0.1', '::1'], true);

        // Chrome applies form-action to the redirect answering the POST: upstream (approve), client (deny).
        $origins = array_values(array_filter([$this->upstreamOrigin(), self::origin($redirect)]));
        return $this->html->page('consent.html.twig', [
            'client_name' => $client->name,
            'client_kind' => $client->kind,
            'cimd_host' => $client->kind === 'cimd' ? (string) parse_url($client->clientId, PHP_URL_HOST) : '',
            'redirect' => $parts,
            'loopback' => $loopback,
            'csrf' => $csrf,
        ], 200, $origins);
    }

    /** The origin the upstream sign-in lives on, from a URL built with a throwaway state (never stored). */
    private function upstreamOrigin(): ?string
    {
        try {
            return self::origin(($this->upstream)()->authorizationUrl(bin2hex(random_bytes(16)), $this->callbackUrl())['url']);
        } catch (\Throwable) {
            return null;
        }
    }

    /** scheme://host[:port] of a URL when it is a plain origin CSP can carry; null otherwise. */
    public static function origin(string $url): ?string
    {
        $p = parse_url($url);
        if (!is_array($p) || !isset($p['scheme'], $p['host'])) {
            return null;
        }
        $origin = strtolower($p['scheme']) . '://' . strtolower($p['host']) . (isset($p['port']) ? ':' . $p['port'] : '');
        return preg_match('#^https?://[A-Za-z0-9.\-\[\]:]+$#D', $origin) === 1 ? $origin : null;
    }

    /** RFC 6749 §4.1.2.1 error redirect, with iss (RFC 9207); state only when the client sent one. */
    private function redirectError(string $redirect, ?string $state, string $error, string $description): ResponseInterface
    {
        $params = ['error' => $error, 'error_description' => $description];
        if ($state !== null && $state !== '') {
            $params['state'] = $state;
        }
        $params['iss'] = $this->config->baseUrl;
        return $this->http->createResponse(302)
            ->withHeader('Location', $redirect . (str_contains($redirect, '?') ? '&' : '?') . http_build_query($params, '', '&', PHP_QUERY_RFC3986))
            ->withHeader('Cache-Control', 'no-store');
    }

    private function resource(): string
    {
        return $this->config->baseUrl . '/mcp';
    }

    private function callbackUrl(): string
    {
        return $this->config->baseUrl . '/oauth/callback';
    }
}
