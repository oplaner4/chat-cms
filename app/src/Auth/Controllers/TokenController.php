<?php

declare(strict_types=1);

namespace ChatCms\Auth\Controllers;

use ChatCms\Auth\Http\ErrorPages;
use ChatCms\Auth\Http\Requests;
use ChatCms\Auth\Keys;
use ChatCms\Auth\RateLimiter;
use ChatCms\Auth\Repositories\ScopeRepository;
use ChatCms\Auth\ServerFactory;
use ChatCms\Auth\TokenFamilies;
use ChatCms\Config;
use Defuse\Crypto\Crypto;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Validator;
use League\OAuth2\Server\Exception\OAuthServerException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** POST /oauth/token (league's grants) and POST /oauth/revoke (RFC 7009); JSON errors per RFC 6749. */
final class TokenController
{
    private const RATE_LIMIT = 120;
    private const RATE_WINDOW = 600;
    private const MAX_TOKEN = 8192;

    private readonly Psr17Factory $http;

    public function __construct(
        private readonly Config $config,
        private readonly ServerFactory $server,
        private readonly TokenFamilies $families,
        private readonly Keys $keys,
        private readonly RateLimiter $limiter,
        private readonly ErrorPages $errors,
    ) {
        $this->http = new Psr17Factory();
    }

    public function token(ServerRequestInterface $r): ResponseInterface
    {
        if (($limited = $this->limited($r)) !== null) {
            return $limited;
        }
        $form = Requests::form($r);
        // Unknown scopes (offline_access, openid, ...) are ignored, not refused; the token gets 'site'.
        if (array_key_exists('scope', $form)) {
            $scope = ScopeRepository::knownScopes(is_string($form['scope']) ? $form['scope'] : null);
            if ($scope === null) {
                unset($form['scope']);
            } else {
                $form['scope'] = $scope;
            }
        }
        $r = $r->withParsedBody($form);
        if (array_key_exists('resource', $form) && $form['resource'] !== $this->config->baseUrl . '/mcp') {
            return $this->json(400, ['error' => 'invalid_target', 'error_description' => 'resource must be ' . $this->config->baseUrl . '/mcp']);
        }
        try {
            $res = $this->server->authorizationServer()->respondToAccessTokenRequest($r, $this->http->createResponse());
        } catch (OAuthServerException $e) {
            $res = $e->generateHttpResponse($this->http->createResponse());
        } catch (\Throwable $e) {
            $incident = $this->errors->log(get_class($e), 'token: ' . $e->getMessage());
            return $this->json(500, ['error' => 'server_error', 'error_description' => 'Unexpected error, incident ' . $incident]);
        }
        return self::noStore($res);
    }

    public function revoke(ServerRequestInterface $r): ResponseInterface
    {
        if (($limited = $this->limited($r)) !== null) {
            return $limited;
        }
        $token = Requests::str(Requests::form($r), 'token');
        if ($token === null || $token === '') {
            return $this->json(400, ['error' => 'invalid_request', 'error_description' => 'token is required']);
        }
        // token_type_hint is only a hint (RFC 7009 §2.1): both kinds are tried.
        if (strlen($token) <= self::MAX_TOKEN) {
            try {
                $id = $this->refreshTokenId($token) ?? $this->accessTokenJti($token);
                if ($id !== null) {
                    $this->families->revokeToken($id);
                }
            } catch (\Throwable $e) {
                $this->errors->log(get_class($e), 'revoke: ' . $e->getMessage());
            }
        }
        // Unknown and invalid tokens get 200 as well (RFC 7009 §2.2).
        return self::noStore($this->http->createResponse(200));
    }

    /** A refresh token is league's encrypted payload (CryptTrait with a password key): its refresh_token_id. */
    private function refreshTokenId(string $token): ?string
    {
        if (preg_match('/^[0-9a-f]+$/D', $token) !== 1) {
            return null;
        }
        try {
            $payload = json_decode(Crypto::decryptWithPassword($token, $this->keys->encryptionKey()), true, 8, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }
        $id = is_array($payload) ? ($payload['refresh_token_id'] ?? null) : null;
        return is_string($id) && $id !== '' ? $id : null;
    }

    /** An access token is a JWT signed with our private key: its jti, only when the signature verifies. */
    private function accessTokenJti(string $token): ?string
    {
        if (substr_count($token, '.') !== 2) {
            return null;
        }
        try {
            $jwt = (new Parser(new JoseEncoder()))->parse($token);
            $key = InMemory::file($this->keys->publicKeyPath());
            if (!$jwt instanceof UnencryptedToken || !(new Validator())->validate($jwt, new SignedWith(new Sha256(), $key))) {
                return null;
            }
            $jti = $jwt->claims()->get('jti');
        } catch (\Throwable) {
            return null;
        }
        return is_string($jti) && $jti !== '' ? $jti : null;
    }

    private function limited(ServerRequestInterface $r): ?ResponseInterface
    {
        $wait = $this->limiter->hit('token', Requests::ip($r, $this->config->trustedProxies), self::RATE_LIMIT, self::RATE_WINDOW);
        return $wait > 0 ? $this->json(429, ['error' => 'slow_down'])->withHeader('Retry-After', (string) $wait) : null;
    }

    /** @param array<string, string> $data */
    private function json(int $status, array $data): ResponseInterface
    {
        return self::noStore($this->http->createResponse($status)
            ->withHeader('Content-Type', 'application/json')
            ->withBody($this->http->createStream((string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))));
    }

    private static function noStore(ResponseInterface $r): ResponseInterface
    {
        return $r->withHeader('Cache-Control', 'no-store')->withHeader('Pragma', 'no-cache');
    }
}
