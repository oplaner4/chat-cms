<?php

declare(strict_types=1);

namespace ChatCms\Auth;

use ChatCms\Paths;
use ChatCms\Store\LockFile;
use Defuse\Crypto\Encoding;
use Defuse\Crypto\Key;

/** Signing key pair and encryption key under {data}/auth/keys, generated on first use. */
final class Keys
{
    public function __construct(private Paths $p)
    {
    }

    public function privateKeyPath(): string
    {
        $this->ensure();
        return $this->dir() . '/private.pem';
    }

    public function publicKeyPath(): string
    {
        $this->ensure();
        return $this->dir() . '/public.pem';
    }

    /**
     * The encryption key for auth codes and refresh tokens, from the stored 32 random bytes (base64 in
     * encryption.key). A Key object, not a password string: with a string, defuse/php-encryption would stretch it
     * with 100 000 PBKDF2 rounds on every encrypt and decrypt, which costs CPU and adds nothing to a random key.
     */
    public function encryptionKey(): Key
    {
        $this->ensure();
        $stored = @file_get_contents($this->dir() . '/encryption.key');
        $raw = $stored === false ? false : base64_decode(trim($stored), true);
        if ($raw === false || strlen($raw) !== Key::KEY_BYTE_SIZE) {
            throw new \RuntimeException('Cannot read encryption key');
        }
        return Key::loadFromAsciiSafeString(Encoding::saveBytesToChecksummedAsciiSafeString(Key::KEY_CURRENT_VERSION, $raw));
    }

    private function dir(): string
    {
        return $this->p->data . '/auth/keys';
    }

    private function complete(): bool
    {
        $d = $this->dir();
        return is_file("$d/private.pem") && is_file("$d/public.pem") && is_file("$d/encryption.key");
    }

    private function ensure(): void
    {
        if ($this->complete()) {
            return;
        }
        $h = LockFile::open($this->p->locks() . '/auth-keys.lock');
        try {
            if (!flock($h, LOCK_EX)) {
                throw new \RuntimeException('Cannot lock key generation');
            }
            if ($this->complete()) {
                return;
            }
            $d = $this->dir();
            if (!is_dir($d)) {
                $old = umask(0);
                try {
                    $auth = dirname($d);
                    if (!is_dir($auth) && !@mkdir($auth, 0770, true) && !is_dir($auth)) {
                        throw new \RuntimeException("Cannot create directory $auth");
                    }
                    if (!@mkdir($d, 0700) && !is_dir($d)) {
                        throw new \RuntimeException("Cannot create directory $d");
                    }
                } finally {
                    umask($old);
                }
            }
            @chmod($d, 0700);
            $res = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            if ($res === false || !openssl_pkey_export($res, $private)) {
                throw new \RuntimeException('Cannot generate signing key');
            }
            $public = openssl_pkey_get_details($res)['key'] ?? throw new \RuntimeException('Cannot derive public key');
            // Written last-to-first so a reader never sees a half set: public.pem and encryption.key are only
            // trusted together with private.pem, and complete() needs all three.
            $this->write("$d/encryption.key", base64_encode(random_bytes(32)), 0600);
            $this->write("$d/private.pem", $private, 0600);
            $this->write("$d/public.pem", $public, 0644);
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }

    private function write(string $path, string $content, int $mode): void
    {
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(6));
        $old = umask(0177);
        try {
            if (file_put_contents($tmp, $content) === false) {
                throw new \RuntimeException("Cannot write $tmp");
            }
        } finally {
            umask($old);
        }
        chmod($tmp, $mode);
        if (!rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException("Cannot move $tmp to $path");
        }
    }
}
