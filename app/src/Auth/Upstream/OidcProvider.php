<?php

declare(strict_types=1);

namespace ChatCms\Auth\Upstream;

use ChatCms\Auth\AuthStore;
use ChatCms\Error\UpstreamFailed;
use GuzzleHttp\ClientInterface;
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
        $p = $this->league($redirectUri);
        try {
            $p->setPkceCode($verifier);
            $token = $p->getAccessToken('authorization_code', ['code' => $code]);
            $user = $p->getResourceOwner($token)->toArray();
            // One provider per site: an ID token or userinfo from another issuer is refused (the identity is
            // ('oidc', sub), which is only unique within one issuer). The ID token came straight from the token endpoint.
            $issuer = $this->discovery()['issuer'];
            $idToken = $token->getValues()['id_token'] ?? null;
            if (($idToken !== null && self::issuerOf($idToken) !== $issuer) || (array_key_exists('iss', $user) && $user['iss'] !== $issuer)) {
                throw new UpstreamFailed();
            }
        } catch (\Throwable) {
            throw new UpstreamFailed();
        }
        $sub = $user['sub'] ?? null;
        if (!is_string($sub) || $sub === '') {
            throw new UpstreamFailed();
        }
        $str = static fn (mixed $v): ?string => is_string($v) && $v !== '' ? $v : null;
        $email = $str($user['email'] ?? null);
        // Entra ID reports a verified e-mail domain as xms_edov rather than email_verified.
        $verified = ($user['email_verified'] ?? null) === true || ($user['xms_edov'] ?? null) === true;
        if ($this->requireVerifiedEmail && !$verified) {
            throw new UpstreamFailed('Your e-mail address is not verified with the sign-in provider.');
        }
        $name = $str($user['name'] ?? null) ?? $str($user['preferred_username'] ?? null) ?? $email ?? $sub;
        return new Identity('oidc', $sub, $name, $email, $verified);
    }

    /** The 'iss' claim of a JWT's payload (not verified here), or null. */
    private static function issuerOf(mixed $jwt): ?string
    {
        $parts = is_string($jwt) ? explode('.', $jwt) : [];
        $payload = count($parts) === 3 ? base64_decode(strtr($parts[1], '-_', '+/'), true) : false;
        $claims = $payload === false ? null : json_decode($payload, true, 8);
        return is_array($claims) && is_string($claims['iss'] ?? null) ? $claims['iss'] : null;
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
        } catch (\Throwable) {
            throw new UpstreamFailed();
        }
        $valid = is_array($doc) ? self::validate($doc) : null;
        if ($valid === null) {
            throw new UpstreamFailed();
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
