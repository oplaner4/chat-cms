<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Auth;

use ChatCms\Auth\Keys;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class KeysTest extends TestCase
{
    public function test_keys_generated_once_with_strict_permissions(): void
    {
        $site = TempSite::create();
        try {
            $p = $site->paths;
            $k = new Keys($p);
            $priv = $k->privateKeyPath();
            self::assertSame(0600, fileperms($priv) & 0777);
            self::assertSame(0644, fileperms($k->publicKeyPath()) & 0777);
            self::assertSame(0700, fileperms($p->data . '/auth/keys') & 0777);
            self::assertSame(0770, fileperms($p->data . '/auth') & 0777);
            self::assertSame(0600, fileperms($p->data . '/auth/keys/encryption.key') & 0777);
            self::assertSame(file_get_contents($priv), file_get_contents((new Keys($p))->privateKeyPath()));
            self::assertSame(32, strlen(base64_decode($k->encryptionKey(), true)));
            self::assertSame($k->encryptionKey(), (new Keys($p))->encryptionKey());
            $res = openssl_pkey_get_private('file://' . $priv);
            self::assertNotFalse($res);
            self::assertSame(2048, openssl_pkey_get_details($res)['bits']);
            self::assertSame(openssl_pkey_get_details($res)['key'], file_get_contents($k->publicKeyPath()));
        } finally {
            $site->destroy();
        }
    }
}
