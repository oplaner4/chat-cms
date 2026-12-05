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
    /** Valid under Apache 2.4 and 2.2 (mod_php or PHP-FPM) and LiteSpeed. */
    public const string DENY_ALL = <<<'HTACCESS'
        # chat-cms: nothing in this folder is ever served.
        <IfModule mod_authz_core.c>
            Require all denied
        </IfModule>
        <IfModule !mod_authz_core.c>
            Order allow,deny
            Deny from all
        </IfModule>

        HTACCESS;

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
        $seed = SeedFile::load($this->p->seedFile()); // a broken file must leave nothing behind
        foreach ([$this->p->data, $this->p->entries(), $this->p->releases(), $this->p->locks(), $this->p->cache(), $this->p->public . '/releases'] as $dir) {
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new \RuntimeException("Cannot create directory $dir");
            }
        }

        // data/ may sit under the web root (hosting without a folder above it): never serve it.
        $deny = $this->p->data . '/.htaccess';
        if (file_put_contents($deny, self::DENY_ALL) !== strlen(self::DENY_ALL)) {
            throw new \RuntimeException("Cannot write $deny");
        }

        $system = self::actor();
        foreach ($seed as $e) {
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

    /** A release that went live once ('failed' and 'rendering' ones do not count, see install()). */
    public function hasReadyRelease(): bool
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
