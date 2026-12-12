<?php

declare(strict_types=1);

namespace ChatCms\Auth;

use ChatCms\Clock;
use ChatCms\Paths;
use ChatCms\Store\JsonFile;
use ChatCms\Store\LockFile;

/**
 * File-backed records with a TTL: {data}/auth/{kind}/{sha256(key)}.json holding
 * {"expires_at": unix, "data": {...}}. Keys never appear in file names.
 */
final class AuthStore
{
    private const int TMP_MAX_AGE = 60;

    public function __construct(private Paths $p, private Clock $clock)
    {
    }

    /** @param array<mixed> $data */
    public function put(string $kind, string $key, array $data, int $ttlSeconds): void
    {
        $dir = $this->dir($kind);
        $this->ensureDir($dir);
        $file = $this->file($kind, $key);
        $this->write($file, $data, $ttlSeconds);
    }

    /**
     * Read-modify-write under the kind's exclusive lock.
     *
     * @param callable(?array<mixed>): array<mixed> $fn receives the unexpired record data or null
     * @return array<mixed> the data written
     */
    public function update(string $kind, string $key, callable $fn, int $ttlSeconds): array
    {
        $file = $this->file($kind, $key);
        $this->ensureDir($this->dir($kind));
        return $this->locked($kind, function () use ($file, $fn, $ttlSeconds): array {
            $new = $fn($this->load($file));
            $this->write($file, $new, $ttlSeconds);
            return $new;
        });
    }

    /**
     * Like update(), but only for a record that exists and has not expired: a missing one is left
     * missing (never re-created) and null is returned. The lifetime may depend on what is written: pass a closure
     * that gets the new data and answers the seconds.
     *
     * @param callable(array<mixed>): array<mixed> $fn
     * @param int|\Closure(array<mixed>): int $ttlSeconds
     * @return array<mixed>|null the data written
     */
    public function updateExisting(string $kind, string $key, callable $fn, int|\Closure $ttlSeconds): ?array
    {
        $file = $this->file($kind, $key);
        $this->ensureDir($this->dir($kind));
        return $this->locked($kind, function () use ($file, $fn, $ttlSeconds): ?array {
            $old = $this->load($file);
            if ($old === null) {
                return null;
            }
            $new = $fn($old);
            $this->write($file, $new, is_int($ttlSeconds) ? $ttlSeconds : $ttlSeconds($new));
            return $new;
        });
    }

    /** @param array<mixed> $data */
    private function write(string $file, array $data, int $ttlSeconds): void
    {
        $old = umask(0117);
        try {
            JsonFile::writeAtomic($file, ['expires_at' => $this->now() + $ttlSeconds, 'data' => $data]);
        } finally {
            umask($old);
        }
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function locked(string $kind, callable $fn): mixed
    {
        $this->ensureDir($this->p->locks(), 0775);
        $h = LockFile::open($this->p->locks() . "/auth-$kind.lock");
        try {
            if (!flock($h, LOCK_EX)) {
                throw new \RuntimeException('Cannot lock auth store');
            }
            try {
                return $fn();
            } finally {
                flock($h, LOCK_UN);
            }
        } finally {
            fclose($h);
        }
    }

    /** @return array<mixed>|null */
    public function get(string $kind, string $key): ?array
    {
        return $this->load($this->file($kind, $key));
    }

    /** @return array<mixed>|null */
    public function take(string $kind, string $key): ?array
    {
        $file = $this->file($kind, $key);
        return $this->locked($kind, function () use ($file): ?array {
            $data = $this->load($file);
            @unlink($file);
            return $data;
        });
    }

    public function delete(string $kind, string $key): void
    {
        @unlink($this->file($kind, $key));
    }

    /**
     * Deletes the records of a kind for which $match(record) is true, under the kind's lock.
     *
     * @param callable(array<mixed>): bool $match
     * @return int how many were deleted
     */
    public function deleteWhere(string $kind, callable $match): int
    {
        $dir = $this->dir($kind);
        return $this->locked($kind, function () use ($dir, $match): int {
            $n = 0;
            foreach (glob($dir . '/*.json') ?: [] as $file) {
                $data = $this->load($file);
                if ($data !== null && $match($data) && @unlink($file)) {
                    $n++;
                }
            }
            return $n;
        });
    }

    public function count(string $kind): int
    {
        $n = 0;
        foreach ($this->all($kind) as $_) {
            $n++;
        }
        return $n;
    }

    /** @return iterable<array<mixed>> */
    public function all(string $kind): iterable
    {
        foreach (glob($this->dir($kind) . '/*.json') ?: [] as $file) {
            $data = $this->load($file);
            if ($data !== null) {
                yield $data;
            }
        }
    }

    /**
     * Removes expired records and stray temp files of interrupted writes (older than a minute), one kind at a
     * time under that kind's lock, so it is serialised with update() and take(). put() takes no lock; that is
     * why a young temp file is left alone.
     */
    public function purgeExpired(): int
    {
        $n = 0;
        $now = $this->now();
        foreach (glob($this->p->data . '/auth/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $kind = basename($dir);
            if (preg_match('/^[a-z_]{1,32}$/D', $kind) !== 1) {
                continue; // e.g. keys/
            }
            $n += $this->locked($kind, function () use ($dir, $now): int {
                $removed = 0;
                foreach (glob($dir . '/*.json') ?: [] as $file) {
                    if ($this->expiresAt($file) <= $now && @unlink($file)) {
                        $removed++;
                    }
                }
                foreach (glob($dir . '/*.tmp.*') ?: [] as $tmp) {
                    if ((int) @filemtime($tmp) < time() - self::TMP_MAX_AGE) {
                        @unlink($tmp);
                    }
                }
                return $removed;
            });
        }
        return $n;
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }

    private function dir(string $kind): string
    {
        if (preg_match('/^[a-z_]{1,32}$/D', $kind) !== 1) {
            throw new \InvalidArgumentException('Invalid auth store kind');
        }
        return $this->p->data . '/auth/' . $kind;
    }

    private function file(string $kind, string $key): string
    {
        return $this->dir($kind) . '/' . hash('sha256', $key) . '.json';
    }

    private function ensureDir(string $dir, int $mode = 0770): void
    {
        if (is_dir($dir)) {
            return;
        }
        $old = umask(0);
        try {
            if (!@mkdir($dir, $mode, true) && !is_dir($dir)) {
                throw new \RuntimeException("Cannot create directory $dir");
            }
        } finally {
            umask($old);
        }
    }

    private function expiresAt(string $file): int
    {
        try {
            $rec = JsonFile::read($file);
        } catch (\RuntimeException) {
            return 0; // corrupt: treat as expired
        }
        return is_int($rec['expires_at'] ?? null) ? $rec['expires_at'] : 0;
    }

    /** @return array<mixed>|null */
    private function load(string $file): ?array
    {
        try {
            $rec = JsonFile::read($file);
        } catch (\RuntimeException) {
            return null;
        }
        if ($rec === null || !is_int($rec['expires_at'] ?? null) || !is_array($rec['data'] ?? null)) {
            return null;
        }
        return $rec['expires_at'] > $this->now() ? $rec['data'] : null;
    }
}
