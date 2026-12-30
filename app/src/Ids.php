<?php

declare(strict_types=1);

namespace ChatCms;

use ChatCms\Error\InvalidId;

final class Ids
{
    public const array RESERVED = ['mcp','oauth','upload','media','_files','releases','_preview','.well-known','signin','signout','setup','export','_health','_tick'];

    public static function entryId(string $v): string
    {
        return preg_match('/^[a-z0-9-]{1,64}$/D', $v) === 1 ? $v : throw new InvalidId('entry', $v);
    }

    public static function slug(string $v): string
    {
        if ($v === '') {
            return $v;
        }
        if (preg_match('#^[a-z0-9-]+(/[a-z0-9-]+)*$#D', $v) !== 1) {
            throw new InvalidId('slug', $v);
        }
        if (in_array(explode('/', $v)[0], self::RESERVED, true)) {
            throw new InvalidId('slug', $v);
        }
        return $v;
    }

    public static function isMediaId(string $v): bool
    {
        return preg_match('/^m_[0-9a-f]{12}$/D', $v) === 1;
    }

    public static function mediaId(string $v): string
    {
        return self::isMediaId($v) ? $v : throw new InvalidId('media', $v);
    }

    public static function release(int $n): string
    {
        return sprintf('r_%04d', $n);
    }

    public static function releaseNumber(string $id): int
    {
        if (preg_match('/^r_([0-9]{4,})$/D', $id, $m) !== 1) {
            throw new InvalidId('release', $id);
        }
        return (int) $m[1];
    }

    public static function typeName(string $v): string
    {
        return preg_match('/^[a-z][a-zA-Z0-9]{0,31}$/D', $v) === 1 ? $v : throw new InvalidId('type', $v);
    }
}
