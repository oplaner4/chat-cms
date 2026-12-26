<?php

declare(strict_types=1);

namespace ChatCms;

use ChatCms\Error\SchemaError;

/** Checks the 'signin' part of app/config.php. */
final class SigninConfigParser
{
    /** @return array<string, mixed>|null */
    public static function parse(mixed $raw): ?array
    {
        if ($raw === null) {
            return null;
        }
        if (!is_array($raw)) {
            throw new SchemaError('Config: signin must be an array');
        }
        $provider = $raw['provider'] ?? null;
        if ($provider === 'dev') {
            return ['provider' => 'dev', 'trusted_email_domains' => []];
        }
        if ($provider !== 'github' && $provider !== 'oidc') {
            throw new SchemaError("Config: signin.provider must be 'github', 'oidc' or 'dev'");
        }
        $out = ['provider' => $provider];
        if ($provider === 'oidc') {
            $out['discovery_url'] = self::signinDiscoveryUrl($raw);
        }
        foreach (['client_id', 'client_secret'] as $f) {
            $out[$f] = self::signinSecret($raw, $f);
        }
        if ($provider === 'oidc') {
            $out['require_verified_email'] = self::signinRequireVerifiedEmail($raw);
        }
        $out['trusted_email_domains'] = self::trustedEmailDomainList($raw['trusted_email_domains'] ?? []);
        return $out;
    }

    /** @param array<mixed> $raw */
    private static function signinDiscoveryUrl(array $raw): string
    {
        $url = $raw['discovery_url'] ?? null;
        if (!is_string($url) || preg_match('#^https://[^\s/]+\S*$#D', $url) !== 1) {
            throw new SchemaError('Config: signin.discovery_url must be an https:// URL');
        }
        return $url;
    }

    /** @param array<mixed> $raw */
    private static function signinSecret(array $raw, string $f): string
    {
        $v = $raw[$f] ?? null;
        if (!is_string($v) || $v === '') {
            throw new SchemaError("Config: signin.$f must be a non-empty string");
        }
        return $v;
    }

    /** @param array<mixed> $raw */
    private static function signinRequireVerifiedEmail(array $raw): bool
    {
        $verified = $raw['require_verified_email'] ?? true;
        if (!is_bool($verified)) {
            throw new SchemaError('Config: signin.require_verified_email must be true or false');
        }
        return $verified;
    }

    /** @return list<string> */
    private static function trustedEmailDomainList(mixed $raw): array
    {
        $valid = is_array($raw) && array_is_list($raw);
        if ($valid) {
            foreach ($raw as $domain) {
                if (!is_string($domain) || preg_match('#^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$#D', $domain) !== 1) {
                    $valid = false;
                    break;
                }
            }
        }
        if (!$valid) {
            throw new SchemaError('Config: signin.trusted_email_domains must be a list of lower-case domain names');
        }
        return $raw;
    }
}
