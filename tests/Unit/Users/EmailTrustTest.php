<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Users;

use ChatCms\Auth\Upstream\Identity;
use ChatCms\Users\EmailTrust;
use PHPUnit\Framework\TestCase;

final class EmailTrustTest extends TestCase
{
    private static function who(?string $email, ?bool $verified): Identity
    {
        return new Identity('oidc', 'u1', 'Alice', $email, $verified);
    }

    public function test_verified_email_is_trusted(): void
    {
        self::assertSame('a@x.org', EmailTrust::trusted(self::who(' A@X.org ', true), []));
    }

    public function test_trusted_domain_without_verification(): void
    {
        self::assertSame('a@dlubal.com', EmailTrust::trusted(self::who('A@Dlubal.com', null), ['dlubal.com']));
        self::assertSame('a@dlubal.com', EmailTrust::trusted(self::who('a@dlubal.com', false), ['dlubal.com']));
    }

    public function test_neither_is_not_trusted(): void
    {
        self::assertNull(EmailTrust::trusted(self::who('a@x.org', null), ['dlubal.com']));
        self::assertNull(EmailTrust::trusted(self::who('a@x.org', false), []));
    }

    public function test_missing_email_is_not_trusted(): void
    {
        self::assertNull(EmailTrust::trusted(self::who(null, true), ['dlubal.com']));
        self::assertNull(EmailTrust::trusted(self::who('', true), ['dlubal.com']));
    }

    public function test_non_ascii_look_alikes_are_not_folded(): void
    {
        // U+212A KELVIN SIGN lower-cases to a plain k, so this would pass for dlubal.co.uk.
        $email = "x@dlubal.co.u\u{212A}";
        self::assertNull(EmailTrust::trusted(self::who($email, false), ['dlubal.co.uk']));
        self::assertNull(EmailTrust::trusted(self::who($email, true), ['dlubal.co.uk']));
    }

    public function test_domain_match_is_exact(): void
    {
        foreach (['x@evil-dlubal.com', 'x@mail.dlubal.com', 'x@dlubal.com.evil.org'] as $email) {
            self::assertNull(EmailTrust::trusted(self::who($email, false), ['dlubal.com']), $email);
        }
        self::assertSame('x@dlubal.com', EmailTrust::trusted(self::who('X@DLUBAL.COM', false), ['dlubal.com']));
    }
}
