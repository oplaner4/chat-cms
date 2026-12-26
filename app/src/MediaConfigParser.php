<?php

declare(strict_types=1);

namespace ChatCms;

use ChatCms\Error\SchemaError;
use ChatCms\Media\DownloadExtensions;
use ChatCms\Media\MediaTypes;
use ChatCms\Media\S3\StorageConfig;

/** Checks the 'media' part of app/config.php (media.storage included). */
final class MediaConfigParser
{
    /** @return array{max_bytes:int, max_pixels:int, variant_widths:list<int>, allow_http_import:bool, types:list<string>, download_extensions:list<string>} */
    public static function parse(mixed $raw): array
    {
        if (!is_array($raw)) {
            throw new SchemaError('Config: media must be an array');
        }
        $out = Config::MEDIA_DEFAULTS;
        foreach (['max_bytes', 'max_pixels'] as $k) {
            if (!array_key_exists($k, $raw)) {
                continue;
            }
            if (!is_int($raw[$k]) || $raw[$k] < 1) {
                throw new SchemaError("Config: media.$k must be a positive integer");
            }
            $out[$k] = $raw[$k];
        }
        if (array_key_exists('variant_widths', $raw)) {
            $out['variant_widths'] = self::variantWidths($raw['variant_widths']);
        }
        if (array_key_exists('allow_http_import', $raw)) {
            if (!is_bool($raw['allow_http_import'])) {
                throw new SchemaError('Config: media.allow_http_import must be true or false');
            }
            $out['allow_http_import'] = $raw['allow_http_import'];
        }
        if (array_key_exists('types', $raw)) {
            $out['types'] = self::mediaTypes($raw['types']);
        }
        if (array_key_exists('download_extensions', $raw)) {
            $out['download_extensions'] = self::downloadExtensions($raw['download_extensions']);
        }
        return $out;
    }

    /** @return list<int> */
    private static function variantWidths(mixed $w): array
    {
        $valid = is_array($w) && array_is_list($w) && count($w) >= 1 && count($w) <= 4
            && count(array_unique($w)) === count($w);
        foreach ($valid ? $w : [] as $n) {
            $valid = $valid && is_int($n) && $n >= 100 && $n <= 4000;
        }
        if (!$valid) {
            throw new SchemaError('Config: media.variant_widths must be 1 to 4 distinct integers between 100 and 4000');
        }
        return $w;
    }

    /** @return list<string> */
    private static function downloadExtensions(mixed $list): array
    {
        $msg = DownloadExtensions::configError($list);
        if ($msg !== null) {
            throw new SchemaError('Config: ' . $msg);
        }
        return $list;
    }

    /** @return list<string> */
    private static function mediaTypes(mixed $t): array
    {
        $known = MediaTypes::catalogueNames();
        $valid = is_array($t) && $t !== [] && array_is_list($t);
        foreach ($valid ? $t : [] as $name) {
            $valid = $valid && is_string($name) && in_array($name, $known, true);
        }
        if (!$valid || count(array_unique($t)) !== count($t)) {
            throw new SchemaError('Config: media.types must be a non-empty list of distinct names from: ' . implode(', ', $known));
        }
        return $t;
    }

    public static function storage(mixed $raw, string $baseUrl): StorageConfig
    {
        if (!is_array($raw)) {
            throw new SchemaError('Config: media.storage must be an array');
        }
        return StorageConfig::fromArray($raw, $baseUrl);
    }

    /** S3 takes a single PUT of 5 GB at most; direct uploads are one PUT. Checked with any driver so the switch to s3 cannot fail on it. */
    public static function directMaxBytes(?StorageConfig $storage, int $maxBytes): void
    {
        if ($storage !== null && $storage->access === 'direct' && $maxBytes > 5_000_000_000) {
            throw new SchemaError("Config: media.max_bytes can be at most 5000000000 (5 GB) with media.storage.access 'direct'");
        }
    }
}
