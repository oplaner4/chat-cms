<?php

declare(strict_types=1);

namespace ChatCms\Auth;

use ChatCms\Auth\Clients\ClientRegistry;
use ChatCms\Clock;
use ChatCms\Config;
use ChatCms\Mcp\Auth\TokenValidator;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Constraint\StrictValidAt;
use Lcobucci\JWT\Validation\Validator;
use Psr\Clock\ClockInterface;

/**
 * Accepts the access tokens our authorization server issues: an RS256 JWT signed with our key, within
 * exp/nbf (no leeway), carrying the site scope, whose jti is still active and whose family was granted
 * for this site's /mcp to the same person (sub) and client (aud). Any doubt → null. The token is never logged.
 */
final class OAuthTokenValidator implements TokenValidator
{
    private const MAX_LENGTH = 8192;
    private const SHAPE = '/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/D';

    public function __construct(
        private readonly string $publicKeyPath,
        private readonly TokenFamilies $families,
        private readonly ClientRegistry $clients,
        private readonly Config $config,
        private readonly Clock $clock,
    ) {
    }

    public function validate(string $bearer): ?array
    {
        if (strlen($bearer) > self::MAX_LENGTH || preg_match(self::SHAPE, $bearer) !== 1) {
            return null;
        }
        try {
            return $this->check($bearer);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array{provider:string, uid:string, client:string}|null */
    private function check(string $bearer): ?array
    {
        $jwt = (new Parser(new JoseEncoder()))->parse($bearer);
        if (!$jwt instanceof UnencryptedToken || $jwt->headers()->get('alg') !== 'RS256') {
            return null;
        }
        $valid = (new Validator())->validate(
            $jwt,
            new SignedWith(new Sha256(), InMemory::file($this->publicKeyPath)),
            new StrictValidAt(self::psrClock($this->clock)),
        );
        if (!$valid) {
            return null;
        }

        $claims = $jwt->claims();
        $scopes = $claims->get('scopes');
        if (!is_array($scopes) || !in_array('site', $scopes, true)) {
            return null;
        }
        $jti = $claims->get('jti');
        $sub = $claims->get('sub');
        $aud = $claims->get('aud');
        if (is_array($aud) && count($aud) === 1) {
            $aud = $aud[array_key_first($aud)];
        }
        if (!is_string($jti) || $jti === '' || !is_string($sub) || !is_string($aud) || $aud === '') {
            return null;
        }
        if (preg_match('/^([^:]+):(.+)$/sD', $sub, $m) !== 1) {
            return null;
        }

        if (!$this->families->isAccessTokenActive($jti)) {
            return null;
        }
        $family = $this->families->familyOfAccessToken($jti);
        if (
            $family === null
            || $family['resource'] !== $this->config->baseUrl . '/mcp'
            || $family['user_id'] !== $sub
            || $family['client_id'] !== $aud
        ) {
            return null;
        }

        return ['provider' => $m[1], 'uid' => $m[2], 'client' => $this->clients->find($aud)?->name ?? $aud];
    }

    private static function psrClock(Clock $clock): ClockInterface
    {
        return new class ($clock) implements ClockInterface {
            public function __construct(private readonly Clock $clock)
            {
            }

            public function now(): \DateTimeImmutable
            {
                return $this->clock->now();
            }
        };
    }
}
