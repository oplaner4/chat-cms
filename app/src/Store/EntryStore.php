<?php

declare(strict_types=1);

namespace ChatCms\Store;

use ChatCms\Ids;
use ChatCms\Error\InvalidId;
use ChatCms\Paths;

final class EntryStore
{
    /** @var \Closure(string,string):bool */
    private \Closure $linker;

    /** @param (callable(string,string):bool)|null $linker hard-link function; injectable for tests */
    public function __construct(private Paths $p, ?callable $linker = null)
    {
        $this->linker = $linker !== null ? \Closure::fromCallable($linker) : static fn(string $a, string $b): bool => @link($a, $b);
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
        $tmp = "$dir/.v$v.tmp." . bin2hex(random_bytes(6));
        $h = @fopen($tmp, 'xb');
        if ($h === false) {
            throw new \RuntimeException("Cannot create $tmp");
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
            for ($attempt = 0; $attempt < 1000; $attempt++, $v++) {
                $file = "$dir/v$v.json";
                if (file_exists($file)) {
                    continue;
                }
                // link() fails atomically when the target exists, so a complete file appears or nothing does.
                if (($this->linker)($tmp, $file)) {
                    return $v;
                }
                if (file_exists($file)) {
                    continue;
                }
                // No hard links on this filesystem; the caller's WriteLock makes check + rename safe.
                if (@rename($tmp, $file)) {
                    return $v;
                }
                throw new \RuntimeException("Cannot create $file");
            }
            throw new \RuntimeException("Cannot allocate a version number in $dir");
        } finally {
            if (is_resource($h)) {
                fclose($h);
            }
            @unlink($tmp);
        }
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
