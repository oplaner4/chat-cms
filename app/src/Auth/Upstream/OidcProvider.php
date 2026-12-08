<?php

declare(strict_types=1);

namespace ChatCms\Auth\Upstream;

use ChatCms\Auth\AuthStore;
use ChatCms\Error\UpstreamFailed;
use GuzzleHttp\ClientInterface;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Provider\GenericProvider;

final class OidcProvider implements UpstreamProvider
{
    private const int CACHE_TTL = 3600;

    /** @var array<string, string>|null */
    private ?array $discovery = null;

    public function __construct(
        private string $discoveryUrl,
        private string $clientId,
        private string $clientSecret,
        private bool $requireVerifiedEmail,
        private ClientInterface $http,
        private AuthStore $store,
    ) {
    }

    #[\Override]
    public function name(): string
    {
        return 'oidc';
    }

    /** The issuer from the discovery document, for audit details. */
    public function issuer(): ?string
    {
        try {
            return $this->discovery()['issuer'];
        } catch (UpstreamFailed) {
            return null;
        }
    }

    #[\Override]
    public function authorizationUrl(string $state, string $redirectUri): array
    {
        $p = $this->league($redirectUri);
        $url = $p->getAuthorizationUrl(['state' => $state]);
        return ['url' => $url, 'verifier' => (string) $p->getPkceCode()];
    }

    #[\Override]
    public function identity(string $code, string $verifier, string $redirectUri): Identity
    {
        [$user, $id] = $this->exchange($code, $verifier, $redirectUri);
        $sub = $this->subject($user, $id);
        [$email, $verified] = self::email($user, $id);
        if ($this->requireVerifiedEmail && !$verified) {
            throw new UpstreamFailed('Your e-mail address is not verified with the sign-in provider.');
        }
        $name = self::str($user['name'] ?? null) ?? self::str($user['preferred_username'] ?? null) ?? $email ?? $sub;
        return new Identity('oidc', $sub, $name, $email, $verified);
    }

    /**
     * The code for tokens, then userinfo. The ID token came straight from the token endpoint over TLS, so its claims
     * are read without checking its signature (OpenID Connect Core 3.1.3.7).
     * @return array{0: array<mixed>, 1: array<mixed>|null} userinfo, and the ID token's claims (null: no ID token)
     */
    private function exchange(string $code, string $verifier, string $redirectUri): array
    {
        $p = $this->league($redirectUri);
        $p->setPkceCode($verifier);
        try {
            $token = $p->getAccessToken('authorization_code', ['code' => $code]);
        } catch (\Throwable $e) {
            throw self::failed('token endpoint', $e);
        }
        try {
            $user = $p->getResourceOwner($token)->toArray();
        } catch (\Throwable $e) {
            throw self::failed('userinfo', $e);
        }
        $idToken = $token->getValues()['id_token'] ?? null;
        return [$user, $idToken === null ? null : (self::claimsOf($idToken) ?? [])];
    }

    /**
     * One provider per site: an ID token or userinfo from another issuer is refused (the identity is ('oidc', sub),
     * which is only unique within one issuer), and so is userinfo about another subject than the ID token.
     * @param array<mixed> $user @param array<mixed>|null $id
     */
    private function subject(array $user, ?array $id): string
    {
        $issuer = $this->discovery()['issuer'];
        if ($id !== null && ($id['iss'] ?? null) !== $issuer) {
            throw self::refused("issuer mismatch: expected {$issuer}, the ID token has " . self::shown($id['iss'] ?? null));
        }
        if (array_key_exists('iss', $user) && $user['iss'] !== $issuer) {
            throw self::refused("issuer mismatch: expected {$issuer}, userinfo has " . self::shown($user['iss']));
        }
        $sub = self::str($user['sub'] ?? null);
        if ($sub === null) {
            throw self::refused('userinfo has no subject (sub)');
        }
        if (isset($id['sub']) && $id['sub'] !== $sub) {
            throw self::refused('the userinfo subject differs from the ID token subject');
        }
        return $sub;
    }

    /**
     * The e-mail and whether the provider vouches for it. Entra ID reports a verified e-mail domain as xms_edov rather
     * than email_verified, and only in the ID token (its userinfo carries neither). The ID token's flag counts only
     * for the address in that same token.
     * @param array<mixed> $user @param array<mixed>|null $id
     * @return array{0: ?string, 1: bool}
     */
    private static function email(array $user, ?array $id): array
    {
        $vouches = static fn (array $c): bool => ($c['email_verified'] ?? null) === true || ($c['xms_edov'] ?? null) === true;
        $idEmail = self::str($id['email'] ?? null);
        $email = self::str($user['email'] ?? null) ?? $idEmail;
        $idVouches = $id !== null && $email !== null && $idEmail === $email && $vouches($id);
        return [$email, $vouches($user) || $idVouches];
    }

    private static function str(mixed $v): ?string
    {
        return is_string($v) && $v !== '' ? $v : null;
    }

    /** The claims of a JWT's payload (its signature is not checked here), or null when it cannot be read. */
    private static function claimsOf(mixed $jwt): ?array
    {
        $parts = is_string($jwt) ? explode('.', $jwt) : [];
        $payload = count($parts) === 3 ? base64_decode(strtr($parts[1], '-_', '+/'), true) : false;
        $claims = $payload === false ? null : json_decode($payload, true, 8);
        return is_array($claims) ? $claims : null;
    }

    /** A refusal of what the provider answered; the person sees the generic message, the log the reason. */
    private static function refused(string $reason): UpstreamFailed
    {
        return new UpstreamFailed(UpstreamFailed::GENERIC, $reason);
    }

    /** A failed call to the provider, with its own error (Entra: the AADSTS code and text) for the log. */
    private static function failed(string $step, \Throwable $e): UpstreamFailed
    {
        $why = $e->getMessage();
        $body = $e instanceof IdentityProviderException ? $e->getResponseBody() : null;
        if (is_array($body) && is_string($body['error_description'] ?? null)) {
            $why .= ': ' . $body['error_description'];
        }
        return self::refused($step . ': ' . mb_substr($why, 0, 500));
    }

    /** A claim value for a log line. */
    private static function shown(mixed $v): string
    {
        return is_string($v) ? $v : '(none)';
    }

    private function league(string $redirectUri): GenericProvider
    {
        $d = $this->discovery();
        return new GenericProvider([
            'clientId' => $this->clientId,
            'clientSecret' => $this->clientSecret,
            'redirectUri' => $redirectUri,
            'urlAuthorize' => $d['authorization_endpoint'],
            'urlAccessToken' => $d['token_endpoint'],
            'urlResourceOwnerDetails' => $d['userinfo_endpoint'],
            'scopes' => ['openid', 'email', 'profile'],
            'scopeSeparator' => ' ',
            'pkceMethod' => GenericProvider::PKCE_METHOD_S256,
            'responseResourceOwnerId' => 'sub',
        ], ['httpClient' => $this->http]);
    }

    /** @return array{issuer:string, authorization_endpoint:string, token_endpoint:string, userinfo_endpoint:string} */
    private function discovery(): array
    {
        if ($this->discovery !== null) {
            return $this->discovery;
        }
        $cached = $this->store->get('oidc', $this->discoveryUrl);
        if ($cached !== null && ($valid = self::validate($cached)) !== null) {
            return $this->discovery = $valid;
        }
        try {
            $res = $this->http->request('GET', $this->discoveryUrl, ['headers' => ['Accept' => 'application/json'], 'allow_redirects' => false]);
            $doc = json_decode((string) $res->getBody(), true, 16, JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            throw self::failed('discovery', $e);
        }
        $valid = is_array($doc) ? self::validate($doc) : null;
        if ($valid === null) {
            throw self::refused("discovery: {$this->discoveryUrl} does not name an https issuer, authorization, token and userinfo endpoint");
        }
        $this->store->put('oidc', $this->discoveryUrl, $valid, self::CACHE_TTL);
        return $this->discovery = $valid;
    }

    /** @param array<mixed> $doc @return array{issuer:string, authorization_endpoint:string, token_endpoint:string, userinfo_endpoint:string}|null */
    private static function validate(array $doc): ?array
    {
        $out = [];
        foreach (['issuer', 'authorization_endpoint', 'token_endpoint', 'userinfo_endpoint'] as $k) {
            $v = $doc[$k] ?? null;
            if (!is_string($v) || preg_match('#^https://[^\s/]+\S*$#D', $v) !== 1) {
                return null;
            }
            $out[$k] = $v;
        }
        return $out;
    }
}
