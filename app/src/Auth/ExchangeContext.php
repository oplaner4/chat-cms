<?php

declare(strict_types=1);

namespace ChatCms\Auth;

/**
 * Per-request state shared by the repositories of one AuthorizationServer (ServerFactory builds a
 * fresh server, and a fresh context, for every HTTP request).
 *
 * league's repository interfaces carry no request data, so the repositories pass it along here:
 * - authorize: `resource` is set by ServerFactory::authorizationServer($resource) before
 *   completeAuthorizationRequest(); AuthCodeRepository::persistNewAuthCode stores it on the code.
 * - code exchange: league calls AuthCodeRepository::isAuthCodeRevoked($codeId) before it issues the
 *   access token; the repository claims the code and records `codeId`; then
 *   AccessTokenRepository::persistNewAccessToken starts the family from that code's record.
 * - refresh: league calls RefreshTokenRepository::isRefreshTokenRevoked($id) first; an accepted token
 *   ('ok' or 'grace') is recorded as `refreshId`, and persistNewAccessToken joins its family.
 * The new refresh token always joins the family of the access token it is issued with.
 */
final class ExchangeContext
{
    public ?string $codeId = null;
    public ?string $refreshId = null;

    public function __construct(public readonly ?string $resource = null)
    {
    }
}
