<?php

declare(strict_types=1);

namespace ChatCms\Release;

use ChatCms\Paths;
use ChatCms\Render\Renderer;
use ChatCms\Render\RenderMode;
use ChatCms\Store\LockFile;
use ChatCms\Store\Manifest;
use ChatCms\Store\ManifestStore;
use ChatCms\Store\WriteLock;

/**
 * Renders the current draft into the preview folder; never touches releases or the live pointer.
 * Previews are serialised by {locks}/preview.lock. Each renders into a temp sibling that is swapped into place
 * only when complete, so a failed or crashed preview leaves the previous one intact.
 */
final class PreviewService
{
    public function __construct(private Paths $p, private ManifestStore $m, private Renderer $r, private WriteLock $wl)
    {
    }

    /** @throws \ChatCms\Error\ContentInvalid @throws \ChatCms\Error\RenderFailed */
    public function render(): PreviewResult
    {
        $h = LockFile::open($this->p->locks() . '/preview.lock');
        try {
            if (!flock($h, LOCK_EX)) {
                throw new \RuntimeException('Cannot lock preview');
            }
            try {
                return $this->renderLocked();
            } finally {
                flock($h, LOCK_UN);
            }
        } finally {
            fclose($h);
        }
    }

    private function renderLocked(): PreviewResult
    {
        $data = dirname($this->p->preview());
        // We hold the preview lock, so any temp folder is left over from a crash.
        foreach (glob($data . '/preview.tmp.*', GLOB_NOSORT) ?: [] as $stale) {
            self::removeTree($stale);
        }

        /** @var Manifest $draft */
        $draft = $this->wl->run(fn (): Manifest => $this->m->draft());
        $draft->id = 'draft';
        $tmp = $data . '/preview.tmp.' . bin2hex(random_bytes(6));
        $old = null;
        try {
            $report = $this->r->render($draft, $tmp, RenderMode::Preview);
            $preview = $this->p->preview();
            if (is_link($preview) || file_exists($preview)) {
                $old = $data . '/preview.tmp.' . bin2hex(random_bytes(6));
                if (!@rename($preview, $old)) {
                    $old = null;
                    throw new \RuntimeException("Cannot move $preview aside");
                }
            }
            if (!@rename($tmp, $preview)) {
                throw new \RuntimeException("Cannot move preview into $preview");
            }
        } catch (\Throwable $e) {
            self::removeTree($tmp);
            if ($old !== null && !file_exists($this->p->preview()) && !is_link($this->p->preview())) {
                @rename($old, $this->p->preview());
            }
            throw $e;
        }
        if ($old !== null) {
            self::removeTree($old);
        }
        return new PreviewResult($draft->revision, $report->pages);
    }

    /** Removes a tree without following symlinks; a symlink itself is just unlinked. */
    private static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $f) {
            if ($f !== '.' && $f !== '..') {
                self::removeTree("$path/$f");
            }
        }
        @rmdir($path);
    }
}
