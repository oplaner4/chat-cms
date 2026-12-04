<?php

declare(strict_types=1);

namespace ChatCms\Mcp\Auth;

use ChatCms\Config;

/**
 * Static development tokens from config.php's dev_tokens. Accepts nothing unless enabled
 * (CHATCMS_DEV_AUTH=1, decided by the caller). Compares against every configured token in
 * constant time, without stopping at the first match.
 */
final class DevTokenValidator implements TokenValidator
{
    public function __construct(private readonly Config $config, private readonly bool $enabled)
    {
    }

    #[\Override]
    public function validate(string $bearer): ?array
    {
        if (!$this->enabled || $bearer === '') {
            return null;
        }
        $match = null;
        foreach ($this->config->devTokens as $token => $identity) {
            if (hash_equals((string) $token, $bearer) && $match === null) {
                $match = $identity;
            }
        }
        if ($match === null) {
            return null;
        }
        return ['provider' => $match['provider'], 'uid' => (string) $match['id'], 'client' => $match['client']];
    }
}
