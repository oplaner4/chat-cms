<?php

declare(strict_types=1);

namespace ChatCms\Install;

use ChatCms\Actor;
use ChatCms\Clock;
use ChatCms\Draft\DraftService;
use ChatCms\Error\AlreadyInstalled;
use ChatCms\Paths;
use ChatCms\Release\ReleaseService;
use ChatCms\Role;
use ChatCms\Store\Manifest;
use ChatCms\Store\ManifestStore;

/** First-run setup: seeds the content, publishes it as the first release and marks the site installed. */
final class Installer
{
    public function __construct(
        private DraftService $draft,
        private ReleaseService $releases,
        private ManifestStore $manifests,
        private Paths $p,
        private Clock $clock,
    ) {
    }

    public static function actor(): Actor
    {
        return new Actor('system', 'Setup', Role::Publisher, 'installer');
    }

    public function isInstalled(): bool
    {
        return is_file($this->marker());
    }

    /**
     * Releases that are only 'failed' or 'rendering' (a first publish that died) do not block a retry.
     * @throws AlreadyInstalled when the marker or any ready release exists
     */
    public function install(): Manifest
    {
        if ($this->isInstalled() || $this->hasReadyRelease()) {
            throw new AlreadyInstalled();
        }
        foreach ([$this->p->data, $this->p->entries(), $this->p->releases(), $this->p->locks(), $this->p->cache(), $this->p->public . '/releases'] as $dir) {
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new \RuntimeException("Cannot create directory $dir");
            }
        }

        $system = self::actor();
        foreach (SeedContent::entries() as $e) {
            // Base on the current version so a retry after a failed first publish works.
            $base = $this->manifests->draft()->version($e['type'], $e['id']);
            $this->draft->save($system, $e['type'], $e['id'], $e['data'], $base, 'Initial content');
        }
        $release = $this->releases->publish($system, 'Initial content', $this->manifests->draft()->revision);

        $at = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        if (file_put_contents($this->marker(), $at . "\n") === false) {
            throw new \RuntimeException('Cannot write ' . $this->marker());
        }
        return $release;
    }

    private function hasReadyRelease(): bool
    {
        foreach ($this->manifests->releases() as $release) {
            if ($release->status === 'ready') {
                return true;
            }
        }
        return false;
    }

    private function marker(): string
    {
        return $this->p->data . '/installed';
    }
}
