<?php

declare(strict_types=1);

namespace ChatCms\Install;

/** Reads the content a fresh site starts with from app/seed.php; it must fit app/schema.php. */
final class SeedFile
{
    /** @return list<array{type: string, id: string, data: array<string, mixed>}> */
    public static function load(string $file): array
    {
        if (!is_file($file)) {
            throw new \RuntimeException("Seed file not found: $file");
        }
        try {
            $entries = (static fn () => require $file)();
        } catch (\ParseError $e) {
            throw new \RuntimeException("Seed file has a PHP error: $file: " . $e->getMessage(), 0, $e);
        }
        if (!is_array($entries) || !array_is_list($entries)) {
            throw new \RuntimeException("Seed file must return a list of entries: $file");
        }
        foreach ($entries as $i => $e) {
            if (!is_array($e) || !is_string($e['type'] ?? null) || !is_string($e['id'] ?? null) || !is_array($e['data'] ?? null)) {
                throw new \RuntimeException("Seed entry #$i needs a string type, a string id and an array data: $file");
            }
        }
        return $entries;
    }
}
