<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Mcp;

use ChatCms\Config;
use ChatCms\Mcp\Auth\DevTokenValidator;
use PHPUnit\Framework\TestCase;

final class DevTokenValidatorTest extends TestCase
{
    private Config $cfg;
    private string $token;

    protected function setUp(): void
    {
        $this->token = str_repeat('a', 40);
        $this->cfg = new Config('https://example.com', false, 20, [], [
            str_repeat('b', 40) => ['provider' => 'oidc', 'id' => 'sub-1', 'client' => 'other'],
            $this->token => ['provider' => 'github', 'id' => 7, 'client' => 'dev'],
        ]);
    }

    public function test_disabled_validator_accepts_nothing(): void
    {
        self::assertNull((new DevTokenValidator($this->cfg, false))->validate($this->token));
    }

    public function test_enabled_validator_maps_token_to_claims(): void
    {
        self::assertSame(['provider' => 'github', 'uid' => '7', 'client' => 'dev'], (new DevTokenValidator($this->cfg, true))->validate($this->token));
        self::assertSame(['provider' => 'oidc', 'uid' => 'sub-1', 'client' => 'other'], (new DevTokenValidator($this->cfg, true))->validate(str_repeat('b', 40)));
        self::assertNull((new DevTokenValidator($this->cfg, true))->validate($this->token . 'x'));
        self::assertNull((new DevTokenValidator($this->cfg, true))->validate(substr($this->token, 1)));
        self::assertNull((new DevTokenValidator($this->cfg, true))->validate(''));
    }

    public function test_no_configured_tokens_accepts_nothing(): void
    {
        $cfg = new Config('https://example.com', false, 20, []);
        self::assertNull((new DevTokenValidator($cfg, true))->validate($this->token));
    }
}
