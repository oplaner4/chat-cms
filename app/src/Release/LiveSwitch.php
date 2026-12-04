<?php

declare(strict_types=1);

namespace ChatCms\Release;

use ChatCms\Error\Busy;
use ChatCms\Error\NotFound;
use ChatCms\Ids;
use ChatCms\Paths;
use ChatCms\Store\ManifestStore;
use ChatCms\Store\PublishLock;

final class LiveSwitch
{
    private const string RULE = '/^RewriteRule \^current\/\(\.\*\)\$ (r_\d{4,})\/\$1 \[L\]\s*$/m';

    /** @var \Closure(string, string): bool */
    private \Closure $symlink;

    /** @param ?\Closure(string, string): bool $symlink */
    public function __construct(private Paths $p, private ManifestStore $m, ?\Closure $symlink = null)
    {
        $this->symlink = $symlink ?? static fn (string $target, string $link): bool => \symlink($target, $link);
    }

    public function point(string $releaseId): void
    {
        Ids::releaseNumber($releaseId);
        $this->requireFolder($releaseId);
        $this->m->setCurrentId($releaseId);
        $this->switchPointer($releaseId);
    }

    public function mode(): string
    {
        $raw = @file_get_contents($this->p->data . '/live-mode');
        return $raw !== false && trim($raw) === 'htaccess' ? 'htaccess' : 'symlink';
    }

    public function liveId(): ?string
    {
        if ($this->mode() === 'htaccess') {
            $raw = @file_get_contents($this->releasesDir() . '/.htaccess');
            return $raw !== false && preg_match(self::RULE, $raw, $mm) === 1 ? $mm[1] : null;
        }
        $link = $this->releasesDir() . '/current';
        if (!is_link($link)) {
            return null;
        }
        $target = readlink($link);
        if ($target === false) {
            return null;
        }
        $id = basename($target);
        return preg_match('/^r_\d{4,}$/D', $id) === 1 && basename($target) === $target ? $id : null;
    }

    public function repair(): bool
    {
        $id = $this->m->currentId();
        if ($id === null) {
            return false;
        }
        $this->requireFolder($id);
        if ($this->liveId() === $id) {
            $this->ensureMarker();
            $this->refreshPointerFile();
            return false;
        }
        $this->switchPointer($id);
        return true;
    }

    /**
     * Writes releases/.live when a release is live and the marker is missing (a site installed before the marker
     * existed). Only the marker: safe without the publish lock.
     */
    public function ensureMarker(): void
    {
        if (!is_file($this->marker()) && $this->m->currentId() !== null && $this->liveId() !== null) {
            $this->writeAtomic($this->marker(), "1\n");
        }
    }

    /**
     * The front controller's after-response upgrade of a site set up by an older version: the marker, and in
     * htaccess mode a pointer file with today's rules (same live release, never a switch). The pointer file is only
     * rewritten under the publish lock and skipped while a publish holds it; the next request tries again.
     */
    public function upgrade(): void
    {
        $this->ensureMarker();
        if (!$this->pointerFileOutdated()) {
            return;
        }
        try {
            (new PublishLock($this->p))->run(fn (): bool => $this->refreshPointerFile());
        } catch (Busy) {
            // a publish is running and writes a current pointer file itself
        }
    }

    /** In htaccess mode, the live release's pointer file differs from what point() writes today. */
    public function pointerFileOutdated(): bool
    {
        if ($this->mode() !== 'htaccess') {
            return false;
        }
        $id = $this->liveId();
        return $id !== null && $id === $this->m->currentId()
            && @file_get_contents($this->releasesDir() . '/.htaccess') !== self::pointerFile($id);
    }

    /** Caller holds the publish lock. Rewrites an outdated pointer file for the same release; true when it did. */
    private function refreshPointerFile(): bool
    {
        if (!$this->pointerFileOutdated()) {
            return false;
        }
        $this->writeHtaccess((string) $this->liveId());
        return true;
    }

    /** releases/.live: while it is missing, .htaccess sends every request to index.php (a fresh upload shows "not installed"). */
    private function marker(): string
    {
        return $this->releasesDir() . '/.live';
    }

    private function releasesDir(): string
    {
        return $this->p->public . '/releases';
    }

    private function requireFolder(string $id): void
    {
        $dir = $this->p->rendered($id);
        if (is_link($dir) || !is_dir($dir)) {
            throw new NotFound("rendered release $id");
        }
    }

    private function switchPointer(string $id): void
    {
        if ($this->mode() === 'symlink' && !$this->trySymlink($id)) {
            $this->writeMode();
        }
        if ($this->mode() === 'htaccess') {
            $this->writeHtaccess($id);
            $current = $this->releasesDir() . '/current';
            if (is_link($current)) {
                @unlink($current);
            }
        }
        if (!is_file($this->marker())) {
            $this->writeAtomic($this->marker(), "1\n");
        }
    }

    private function trySymlink(string $id): bool
    {
        $dir = $this->releasesDir();
        $tmp = $dir . '/.current.tmp.' . bin2hex(random_bytes(6));
        try {
            $made = ($this->symlink)($id, $tmp) && is_link($tmp);
        } catch (\Throwable) {
            $made = false;
        }
        if (!$made) {
            if (is_link($tmp)) {
                @unlink($tmp);
            }
            return false;
        }
        if (!@rename($tmp, $dir . '/current')) {
            @unlink($tmp);
            throw new \RuntimeException('Cannot switch ' . $dir . '/current');
        }
        return true;
    }

    private function writeMode(): void
    {
        $this->writeAtomic($this->p->data . '/live-mode', "htaccess\n");
    }

    private function writeHtaccess(string $id): void
    {
        $this->writeAtomic($this->releasesDir() . '/.htaccess', self::pointerFile($id));
    }

    /**
     * The pointer as a rewrite line. A RewriteEngine of its own replaces the root .htaccess rules below releases/,
     * so the root's rules for releases/ are repeated: a request from the client itself (no REDIRECT_STATUS yet, it
     * was not rewritten here by the root .htaccess) is 404, and so are dotfiles, as with the symlink. The request
     * line condition keeps that 404 to requests that could address releases/ where REDIRECT_STATUS is never set.
     */
    private static function pointerFile(string $id): string
    {
        return "RewriteEngine On\n"
            . "RewriteCond %{ENV:REDIRECT_STATUS} ^\$\n"
            . "RewriteCond %{THE_REQUEST} ^\\S+\\s[^?\\s]*(releases|%|/\\.) [NC]\n"
            . "RewriteRule ^ - [R=404,L]\n"
            . "RewriteRule (^|/)\\. - [R=404,L]\n"
            . "RewriteRule ^current/(.*)\$ $id/\$1 [L]\n";
    }

    private function writeAtomic(string $path, string $content): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create directory $dir");
        }
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(6));
        if (file_put_contents($tmp, $content) !== strlen($content) || !rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException("Cannot write $path");
        }
    }
}
