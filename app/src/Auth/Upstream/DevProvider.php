<?php

declare(strict_types=1);

namespace ChatCms\Auth\Upstream;

use ChatCms\Auth\AuthStore;
use ChatCms\Error\UpstreamFailed;

/** Development sign-in (CHATCMS_DEV_AUTH=1): a local page mints a single-use code for a chosen user. */
final class DevProvider implements UpstreamProvider
{
    private const string KIND = 'dev_codes';
    private const int TTL = 120;

    public function __construct(private AuthStore $store, private string $baseUrl)
    {
    }

    #[\Override]
    public function name(): string
    {
        return 'dev';
    }

    #[\Override]
    public function authorizationUrl(string $state, string $redirectUri): array
    {
        return [
            'url' => rtrim($this->baseUrl, '/') . '/signin/dev?state=' . rawurlencode($state),
            'verifier' => bin2hex(random_bytes(16)),
        ];
    }

    #[\Override]
    public function identity(string $code, string $verifier, string $redirectUri): Identity
    {
        $rec = $this->store->take(self::KIND, $code);
        $provider = $rec['provider'] ?? null;
        $uid = $rec['uid'] ?? null;
        $name = $rec['name'] ?? null;
        if (!is_string($provider) || !is_string($uid) || $uid === '' || !is_string($name)) {
            throw new UpstreamFailed();
        }
        return new Identity($provider, $uid, $name);
    }

    public function mintCode(string $provider, string $uid, string $name): string
    {
        $code = bin2hex(random_bytes(24));
        $this->store->put(self::KIND, $code, ['provider' => $provider, 'uid' => $uid, 'name' => $name], self::TTL);
        return $code;
    }
}
