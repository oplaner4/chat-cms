<?php

declare(strict_types=1);

namespace ChatCms\Auth\Upstream;

use ChatCms\Auth\AuthStore;
use ChatCms\Config;
use ChatCms\Error\SchemaError;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;

final class UpstreamFactory
{
    /** @param (\Closure(): ClientInterface)|null $httpClientFactory */
    public function __construct(
        private Config $config,
        private bool $devAuth,
        private AuthStore $store,
        private ?\Closure $httpClientFactory = null,
    ) {
    }

    public function provider(): UpstreamProvider
    {
        $s = $this->config->signin;
        if ($s === null) {
            throw new SchemaError('Sign-in is not configured');
        }
        switch ($s['provider']) {
            case 'github':
                return new GitHubProvider($s['client_id'] ?? '', $s['client_secret'] ?? '', $this->http());
            case 'oidc':
                return new OidcProvider(
                    $s['discovery_url'] ?? '',
                    $s['client_id'] ?? '',
                    $s['client_secret'] ?? '',
                    $s['require_verified_email'] ?? true,
                    $this->http(),
                    $this->store,
                );
            default:
                if (!$this->devAuth) {
                    throw new SchemaError('The dev sign-in provider needs CHATCMS_DEV_AUTH=1');
                }
                return new DevProvider($this->store, $this->config->baseUrl);
        }
    }

    private function http(): ClientInterface
    {
        return $this->httpClientFactory !== null
            ? ($this->httpClientFactory)()
            : new Client(['timeout' => 10, 'connect_timeout' => 5, 'allow_redirects' => false]);
    }
}
