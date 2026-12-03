<?php

declare(strict_types=1);

namespace ChatCms\Store;

use ChatCms\Ids;
use ChatCms\Error\InvalidId;
use ChatCms\Paths;

final class EntryStore
{
    public function __construct(private Paths $p)
    {
    }

    /** Caller holds WriteLock. Never overwrites an existing version file. */
    public function append(string $type, string $id, array $data, VersionMeta $meta): int
    {
        $dir = $this->dir($type, $id);
        $json = json_encode(
            ['data' => $data, 'meta' => ['by' => $meta->by, 'byName' => $meta->byName, 'at' => $meta->at, 'client' => $meta->client, 'note' => $meta->note]],
            JsonFile::FLAGS,
        ) . "\n";
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create directory $dir");
        }
        $existing = $this->versions($type, $id);
        $v = ($existing === [] ? 0 : $existing[count($existing) - 1]) + 1;
        for ($attempt = 0; $attempt < 1000; $attempt++, $v++) {
            $file = "$dir/v$v.json";
            $h = @fopen($file, 'xb');
            if ($h === false) {
                if (file_exists($file)) {
                    continue;
                }
                throw new \RuntimeException("Cannot create $file");
            }
            try {
                if (fwrite($h, $json) !== strlen($json) || !fflush($h)) {
                    throw new \RuntimeException("Cannot write $file");
                }
                if (function_exists('fsync')) {
                    fsync($h);
                }
            } catch (\Throwable $e) {
                fclose($h);
                @unlink($file);
                throw $e;
            }
            fclose($h);
            return $v;
        }
        throw new \RuntimeException("Cannot allocate a version number in $dir");
    }

    public function get(string $type, string $id, int $version): ?EntryVersion
    {
        if ($version < 1) {
            return null;
        }
        $raw = JsonFile::read($this->dir($type, $id) . "/v$version.json");
        if ($raw === null) {
            return null;
        }
        $m = $raw['meta'] ?? [];
        return new EntryVersion(
            $type,
            $id,
            $version,
            $raw['data'] ?? [],
            new VersionMeta((string) ($m['by'] ?? ''), (string) ($m['byName'] ?? ''), (string) ($m['at'] ?? ''), (string) ($m['client'] ?? ''), $m['note'] ?? null),
        );
    }

    /** @return list<int> ascending */
    public function versions(string $type, string $id): array
    {
        $dir = $this->dir($type, $id);
        $out = [];
        foreach (is_dir($dir) ? scandir($dir) : [] as $f) {
            if (preg_match('/^v([1-9][0-9]*)\.json$/D', $f, $m) === 1) {
                $out[] = (int) $m[1];
            }
        }
        sort($out);
        return $out;
    }

    private function dir(string $type, string $id): string
    {
        Ids::typeName($type);
        if ($id !== $type) {
            try {
                Ids::entryId($id);
            } catch (InvalidId) {
                Ids::mediaId($id);
            }
        }
        return $this->p->entries() . "/$type/$id";
    }
}
