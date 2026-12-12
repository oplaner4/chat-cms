<?php

declare(strict_types=1);

namespace ChatCms\Media;

/**
 * Two stores while media.storage is set: new media goes to `$main`, removal clears both (so a purge or a sweep takes
 * every copy), and reads fall back to `$other` only when `$readOther` (driver s3: media uploaded before the switch
 * still stays on local disk). With driver local the bucket is `$other` and is asked nothing but removals.
 */
final class BothStores implements MediaStore
{
    public function __construct(private readonly MediaStore $main, private readonly MediaStore $other, private readonly bool $readOther)
    {
    }

    public function put(string $id, MediaTier $tier, string $stagingDir, ?\Closure $onProgress = null): void
    {
        $this->main->put($id, $tier, $stagingDir, $onProgress);
    }

    public function exists(string $id): bool
    {
        return $this->main->exists($id) || ($this->readOther && $this->other->exists($id));
    }

    public function tierOf(string $id): ?MediaTier
    {
        return $this->main->tierOf($id) ?? ($this->readOther ? $this->other->tierOf($id) : null);
    }

    /** Both stores are tried; the first failure is passed on after the second has run. */
    public function remove(string $id): void
    {
        $failure = null;
        foreach ([$this->main, $this->other] as $store) {
            try {
                $store->remove($id);
            } catch (\Throwable $e) {
                $failure ??= $e;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** Removes the id from `$main` only: the store that took the put, when a fresh upload is undone. */
    public function removeMain(string $id): void
    {
        $this->main->remove($id);
    }

    /**
     * Whether either store holds the id, whatever `$readOther` says: a purge must see a copy left in the other store
     * (by a removal that failed there) to finish the job on a retry.
     */
    public function heldAnywhere(string $id): bool
    {
        return $this->main->tierOf($id) !== null || $this->other->tierOf($id) !== null;
    }

    public function stored(): array
    {
        return $this->main->stored();
    }

    public function sweepEvery(): int
    {
        return $this->main->sweepEvery();
    }
}
