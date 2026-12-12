<?php

declare(strict_types=1);

namespace ChatCms\Media;

/** Where the finished media folders live. Staging is always local and stays with MediaLibrary. */
interface MediaStore
{
    /**
     * Moves the staged folder into place as the folder of $id.
     * @throws \RuntimeException when it cannot; the staging folder is left intact for the caller to remove
     */
    public function put(string $id, MediaTier $tier, string $stagingDir): void;

    /** Whether anything at all is stored under the id, in either tier (so a purged id is never reused). */
    public function exists(string $id): bool;

    /** The tier holding the id's folder, null when there is none. */
    public function tierOf(string $id): ?MediaTier;

    /**
     * Removes the id's folder from both tiers; nothing stored is a no-op.
     * @throws \RuntimeException when anything remains
     */
    public function remove(string $id): void;

    /** @return array<string,int> every stored media id => unix time of its folder */
    public function stored(): array;
}
