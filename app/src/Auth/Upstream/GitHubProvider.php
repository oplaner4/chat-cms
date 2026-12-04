<?php

declare(strict_types=1);

namespace ChatCms\Auth\Upstream;

use ChatCms\Error\UpstreamFailed;
use GuzzleHttp\ClientInterface;
use League\OAuth2\Client\Provider\Github;
use League\OAuth2\Client\Token\AccessToken;

final class GitHubProvider implements UpstreamProvider
{
    public function __construct(
        private string $clientId,
        private string $clientSecret,
        private ClientInterface $http,
    ) {
    }

    #[\Override]
    public function name(): string
    {
        return 'github';
    }

    #[\Override]
    public function authorizationUrl(string $state, string $redirectUri): array
    {
        $p = $this->league($redirectUri);
        $url = $p->getAuthorizationUrl(['state' => $state, 'scope' => ['read:user']]);
        return ['url' => $url, 'verifier' => (string) $p->getPkceCode()];
    }

    #[\Override]
    public function identity(string $code, string $verifier, string $redirectUri): Identity
    {
        try {
            $p = $this->league($redirectUri);
            $p->setPkceCode($verifier);
            $token = $p->getAccessToken('authorization_code', ['code' => $code]);
            $user = $p->getResourceOwner($token)->toArray();
        } catch (\Throwable) {
            throw new UpstreamFailed();
        }
        $id = $user['id'] ?? null;
        $login = $user['login'] ?? null;
        $numeric = (is_int($id) && $id > 0) || (is_string($id) && preg_match('/^[1-9][0-9]*$/D', $id) === 1);
        if (!$numeric || !is_string($login) || $login === '') {
            throw new UpstreamFailed();
        }
        $email = $user['email'] ?? null;
        return new Identity('github', (string) $id, $login, is_string($email) && $email !== '' ? $email : null, null);
    }

    private function league(string $redirectUri): Github
    {
        return new class (
            ['clientId' => $this->clientId, 'clientSecret' => $this->clientSecret, 'redirectUri' => $redirectUri],
            ['httpClient' => $this->http],
        ) extends Github {
            #[\Override]
            protected function getPkceMethod()
            {
                return self::PKCE_METHOD_S256;
            }

            /** The parent would make a second call for /user/emails; the user payload is all we use. */
            #[\Override]
            protected function fetchResourceOwnerDetails(AccessToken $token)
            {
                $request = $this->getAuthenticatedRequest(self::METHOD_GET, $this->getResourceOwnerDetailsUrl($token), $token);
                return $this->getParsedResponse($request);
            }
        };
    }
}
