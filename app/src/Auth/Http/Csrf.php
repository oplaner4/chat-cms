<?php

declare(strict_types=1);

namespace ChatCms\Auth\Http;

final class Csrf
{
    public static function token(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function matches(?string $expected, ?string $given): bool
    {
        if ($expected === null || $expected === '' || $given === null || $given === '') {
            return false;
        }
        return hash_equals($expected, $given);
    }
}
