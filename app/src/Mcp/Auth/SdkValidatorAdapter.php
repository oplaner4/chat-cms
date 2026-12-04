<?php

declare(strict_types=1);

namespace ChatCms\Mcp\Auth;

use Mcp\Server\Authorization\AccessToken;
use Mcp\Server\Transport\Http\OAuth\AuthorizationResult;
use Mcp\Server\Transport\Http\OAuth\AuthorizationTokenValidatorInterface;

/** Lets the SDK's AuthorizationMiddleware ask our TokenValidator. Every accepted token carries the one scope, site. */
final class SdkValidatorAdapter implements AuthorizationTokenValidatorInterface
{
    public function __construct(private readonly TokenValidator $tokens)
    {
    }

    #[\Override]
    public function validate(string $accessToken): AuthorizationResult
    {
        $claims = $this->tokens->validate($accessToken);
        if ($claims === null) {
            return AuthorizationResult::unauthorized('invalid_token', 'The access token is invalid or expired.');
        }
        // sub and client_id give the SDK a principal for the token; the runner reads provider, uid and client.
        return AuthorizationResult::allow(new AccessToken(['site'], $claims + [
            'sub' => $claims['provider'] . ':' . $claims['uid'],
            'client_id' => $claims['client'],
        ]));
    }
}
