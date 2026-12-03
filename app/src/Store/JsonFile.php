<?php

declare(strict_types=1);

namespace ChatCms\Store;

final class JsonFile
{
    public const FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    /** @return array<mixed>|null null when the file is missing */
    public static function read(string $path): ?array
    {
        $raw = @file_get_contents($path);
        if ($raw === false) {
            if (file_exists($path)) {
                throw new \RuntimeException("Cannot read $path");
            }
            return null;
        }
        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException("Invalid JSON in $path: " . $e->getMessage(), 0, $e);
        }
        if (!is_array($data)) {
            throw new \RuntimeException("Invalid JSON in $path: not an object or array");
        }
        return $data;
    }

    /** @param array<mixed> $data */
    public static function writeAtomic(string $path, array $data): void
    {
        $json = json_encode($data, self::FLAGS) . "\n";
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create directory $dir");
        }
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(6));
        $h = @fopen($tmp, 'xb');
        if ($h === false) {
            throw new \RuntimeException("Cannot write $tmp");
        }
        try {
            if (fwrite($h, $json) !== strlen($json) || !fflush($h)) {
                throw new \RuntimeException("Cannot write $tmp");
            }
            if (function_exists('fsync')) {
                fsync($h);
            }
            fclose($h);
            $h = null;
            if (!rename($tmp, $path)) {
                throw new \RuntimeException("Cannot move $tmp to $path");
            }
        } catch (\Throwable $e) {
            if (is_resource($h)) {
                fclose($h);
            }
            @unlink($tmp);
            throw $e;
        }
    }
}
