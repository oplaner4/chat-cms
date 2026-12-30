<?php

declare(strict_types=1);

namespace ChatCms\Release;

use ChatCms\Actor;
use ChatCms\Clock;
use ChatCms\Draft\Change;
use ChatCms\Draft\DraftService;
use ChatCms\Error\DomainError;
use ChatCms\Error\DraftHasChanges;
use ChatCms\Error\Forbidden;
use ChatCms\Error\NotFound;
use ChatCms\Error\NotRollbackable;
use ChatCms\Error\StaleDraft;
use ChatCms\Error\ValidationFailed;
use ChatCms\Fs;
use ChatCms\Paths;
use ChatCms\Render\CodeHash;
use ChatCms\Render\Renderer;
use ChatCms\Render\RenderMode;
use ChatCms\Role;
use ChatCms\Schema\FieldError;
use ChatCms\Store\AuditLog;
use ChatCms\Store\Manifest;
use ChatCms\Store\ManifestStore;
use ChatCms\Store\PublishLock;
use ChatCms\Store\VersionMeta;
use ChatCms\Store\WriteLock;

/**
 * Publish, rollback and rerender. The previous release stays live on any failure; only a fully
 * rendered release is ever switched to.
 */
final class ReleaseService
{
    private const int STALE_AFTER_SECONDS = 600;
    private const string RERENDER_NOTE = 'Re-render after code change';
    private const string DAILY_NOTE = 'Daily re-render';

    public function __construct(
        private Paths $p,
        private ManifestStore $m,
        private DraftService $d,
        private Renderer $r,
        private LiveSwitch $sw,
        private Retention $ret,
        private WriteLock $wl,
        private PublishLock $pl,
        private AuditLog $audit,
        private Clock $clock,
        private int $retention,
        /** Config::mediaBase(): recorded in each new release; a rollback re-renders a release made with another one */
        private string $mediaBase = '',
    ) {
    }

    public function publish(Actor $a, string $note, int $draftRevision): Manifest
    {
        $this->requirePublisher($a);
        $note = trim($note);
        if ($note === '') {
            throw new ValidationFailed([new FieldError('/note', 'is required')]);
        }
        return $this->pl->run(function () use ($a, $note, $draftRevision): Manifest {
            $this->repairPointer($a);
            $this->sweepStale();
            $release = $this->wl->run(function () use ($a, $note, $draftRevision): Manifest {
                $draft = $this->m->draft();
                if ($draft->revision !== $draftRevision) {
                    throw new StaleDraft($draft->revision, $this->d->changes($draftRevision)->changes);
                }
                return $this->createRelease($a, $note, $draft);
            });
            $this->renderAndSwitch($a, $release, 'release.publish', ['release' => $release->id, 'note' => $note, 'revision' => $release->revision]);
            return $release;
        });
    }

    /**
     * Discarding a non-empty draft needs $draftRevision: the revision the user confirmed (from DraftHasChanges),
     * which must still be the current one so edits saved after the confirmation are never discarded.
     */
    public function rollback(Actor $a, string $releaseId, bool $discardDraft = false, ?int $draftRevision = null): Manifest
    {
        $this->requirePublisher($a);
        return $this->pl->run(function () use ($a, $releaseId, $discardDraft, $draftRevision): Manifest {
            $this->repairPointer($a);
            $target = $this->m->release($releaseId) ?? throw new NotFound("release $releaseId");
            if ($target->status !== 'ready') {
                throw new NotRollbackable($releaseId, (string) $target->status);
            }
            // Fail fast before any rendering; checked again under the write lock below.
            $this->refuseUnpublished($discardDraft, $draftRevision);

            $this->prepareFolder($target);

            $discarded = $this->wl->run(function () use ($target, $discardDraft, $draftRevision): bool {
                $changes = $this->refuseUnpublished($discardDraft, $draftRevision);
                $this->sw->point($target->id);
                $draft = $this->m->draft();
                $draft->entries = $target->entries;
                $draft->redirects = self::stringMap($target->redirects);
                $draft->changedAt = [];
                $draft->revision++;
                $this->m->saveDraft($draft);
                return $changes !== [];
            });
            $this->audit->append($a, 'release.rollback', ['release' => $target->id, 'discardedDraft' => $discarded]);
            return $target;
        });
    }

    public function rerender(Actor $a): Manifest
    {
        $this->requirePublisher($a);
        return $this->pl->run(function () use ($a): Manifest {
            $this->repairPointer($a);
            $this->sweepStale();
            [$from, $release] = $this->wl->run(function () use ($a): array {
                $liveId = $this->m->currentId() ?? throw new NotFound('live release');
                $live = $this->m->release($liveId) ?? throw new NotFound("release $liveId");
                return [$liveId, $this->createRelease($a, self::RERENDER_NOTE, $live)];
            });
            $this->renderAndSwitch($a, $release, 'release.rerender', ['release' => $release->id, 'from' => $from]);
            return $release;
        });
    }

    /**
     * Renders the live content again and makes the result an automatic release only when a file came out different.
     * The draft is never read, and on any failure the live release stays as it is. No role check: the site itself is
     * the caller (Ops\DailyRerender).
     *
     * @param \DateTimeImmutable $startedAt becomes the release's time, so a run that crosses midnight counts for the day before
     * @param \Closure(): bool $due asked again under the publish lock
     * @throws \ChatCms\Error\Busy while another publish runs
     */
    public function rerenderIfChanged(Actor $a, \DateTimeImmutable $startedAt, \Closure $due): RerenderOutcome
    {
        return $this->pl->run(function () use ($a, $startedAt, $due): RerenderOutcome {
            $this->repairPointer($a);
            $this->sweepStale();
            if (!$due()) {
                return RerenderOutcome::NotDue;
            }
            if ($this->codeChanged()) {
                return RerenderOutcome::CodeChanged;
            }
            $liveId = $this->m->currentId() ?? throw new NotFound('live release');
            $live = $this->m->release($liveId) ?? throw new NotFound("release $liveId");
            // Not saved before its pages are known to differ; the publish lock keeps the number free.
            $release = $this->newRelease($a, self::DAILY_NOTE, $live, $startedAt);
            $release->automatic = true;
            $tmp = $this->tempFolder($release->id);
            try {
                $this->r->render($release, $tmp, RenderMode::Live);
                if ($this->codeChanged()) {
                    return RerenderOutcome::CodeChanged;   // uploaded while the pages rendered
                }
                if (Fs::sameTree($tmp, $this->p->rendered($liveId))) {
                    return RerenderOutcome::Unchanged;
                }
                $this->goLive($release, $tmp);
            } finally {
                self::quietly(static fn () => Fs::removeTree($tmp));
            }
            $this->audit->append($a, 'release.daily', ['release' => $release->id, 'from' => $liveId]);
            self::quietly(fn () => $this->wl->run(fn (): array => $this->ret->dropAutomatic()));
            self::quietly(fn () => $this->ret->prune($this->retention));
            return RerenderOutcome::Released;
        });
    }

    /** @return list<Manifest> newest first */
    public function list(): array
    {
        return array_reverse($this->m->releases());
    }

    /** Entry changes going from one release to another; redirects are not compared. @return list<Change> */
    public function diff(string $fromId, string $toId): array
    {
        $from = $this->m->release($fromId) ?? throw new NotFound("release $fromId");
        $to = $this->m->release($toId) ?? throw new NotFound("release $toId");
        $out = [];
        foreach ($to->entries as $key => $v) {
            $key = (string) $key;
            $old = $from->entries[$key] ?? null;
            if ($old === $v) {
                continue;
            }
            [$t, $id] = explode('/', $key, 2);
            $meta = $this->entryMeta($t, $id, $v);
            $out[$key] = new Change($key, $old === null ? 'added' : 'modified', $meta?->byName, $meta?->at);
        }
        foreach ($from->entries as $key => $_) {
            $key = (string) $key;
            if (!array_key_exists($key, $to->entries)) {
                $out[$key] = new Change($key, 'removed', null, null);
            }
        }
        ksort($out, SORT_STRING);
        return array_values($out);
    }

    public function codeChanged(): bool
    {
        $id = $this->m->currentId();
        $live = $id === null ? null : $this->m->release($id);
        return $live !== null && $live->codeHash !== CodeHash::current($this->p);
    }

    /** Marks releases stuck in 'rendering' for more than 10 minutes as failed and removes their folders. */
    public function sweepStale(): int
    {
        return $this->wl->run(function (): int {
            $now = $this->clock->now()->getTimestamp();
            $count = 0;
            foreach ($this->m->releases() as $release) {
                if ($release->status !== 'rendering') {
                    continue;
                }
                $at = $release->at === null ? false : strtotime($release->at);
                if ($at !== false && $now - $at <= self::STALE_AFTER_SECONDS) {
                    continue;
                }
                $release->status = 'failed';
                $this->m->saveRelease($release);
                Fs::removeTree($this->p->rendered($release->id));
                $this->audit->append(null, 'release.failed', ['release' => $release->id, 'error' => 'Rendering did not finish within 10 minutes']);
                $count++;
            }
            return $count;
        });
    }

    private function requirePublisher(Actor $a): void
    {
        if (!$a->role->allows(Role::Publisher)) {
            throw new Forbidden(Role::Publisher);
        }
    }

    /** Caller holds the write lock and the publish lock. Saves the new release with status 'rendering'. */
    private function createRelease(Actor $a, string $note, Manifest $source): Manifest
    {
        $release = $this->newRelease($a, $note, $source, $this->clock->now());
        $release->status = 'rendering';
        $this->m->saveRelease($release);
        return $release;
    }

    /** The next release with the content of $source, not saved yet. Caller holds the publish lock. */
    private function newRelease(Actor $a, string $note, Manifest $source, \DateTimeImmutable $at): Manifest
    {
        $release = new Manifest();
        $release->id = $this->m->nextReleaseId();
        $release->revision = $source->revision;
        $release->entries = $source->entries;
        $release->redirects = self::stringMap($source->redirects);
        $release->note = $note;
        $release->by = $a->id;
        $release->byName = $a->name;
        $release->at = $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        $release->codeHash = CodeHash::current($this->p);
        $release->mediaBase = $this->mediaBase;
        return $release;
    }

    /**
     * Moves the rendered folder $tmp into place, saves the release as ready and makes it live. When that fails
     * before current.json names the release, nothing of it is left; after that it stays, for repairPointer().
     */
    private function goLive(Manifest $release, string $tmp): void
    {
        $dir = $this->p->rendered($release->id);
        Fs::removeTree($dir);   // left over from a crash: no release has this number yet
        try {
            if (!@rename($tmp, $dir)) {
                throw new \RuntimeException('Cannot move the rendered release into ' . basename($dir));
            }
            $release->status = 'ready';
            $this->m->saveRelease($release);
            $this->sw->point($release->id);
        } catch (\Throwable $e) {
            self::quietly(function () use ($release, $dir): void {
                if ($this->m->currentId() !== $release->id) {
                    Fs::removeTree($dir);
                    $this->m->deleteRelease($release->id);
                }
            });
            throw $e;
        }
    }

    /**
     * A new name next to the release folders to render $id into; it is not created. Removes the temp folders a
     * crash left over. Caller holds the publish lock.
     */
    private function tempFolder(string $id): string
    {
        $parent = dirname($this->p->rendered($id));
        foreach (glob($parent . '/.r_*.tmp.*', GLOB_NOSORT) ?: [] as $stale) {
            Fs::removeTree($stale);
        }
        return "$parent/.$id.tmp." . bin2hex(random_bytes(6));
    }

    /** Caller holds the publish lock. current.json is the truth; a pointer left behind by a failed switch is re-pointed. */
    private function repairPointer(Actor $a): void
    {
        try {
            if ($this->sw->repair()) {
                $this->audit->append($a, 'release.repair', ['release' => $this->m->currentId()]);
            }
        } catch (NotFound $e) {
            // The live release's folder is gone: publish/rerender render a new one, rollback re-renders or uses its target.
            $this->audit->append($a, 'release.repair_failed', ['release' => $this->m->currentId(), 'error' => $e->getMessage()]);
        }
    }

    /**
     * Renders a 'rendering' release, then marks it ready, makes it live and records $action; on failure marks it
     * failed and rethrows the original error. Pruning afterwards is best-effort: the release is already live.
     * @param array<string, mixed> $details
     */
    private function renderAndSwitch(Actor $a, Manifest $release, string $action, array $details): void
    {
        $dir = $this->p->rendered($release->id);
        try {
            $this->r->render($release, $dir, RenderMode::Live);
        } catch (\Throwable $e) {
            self::quietly(static fn () => Fs::removeTree($dir));
            self::quietly(function () use ($release): void {
                $release->status = 'failed';
                $this->m->saveRelease($release);
            });
            self::quietly(fn () => $this->audit->append($a, 'release.failed', ['release' => $release->id, 'error' => self::shortMessage($e)]));
            throw $e;
        }
        $release->status = 'ready';
        $this->m->saveRelease($release);
        $this->sw->point($release->id);
        $this->audit->append($a, $action, $details);
        try {
            $this->ret->prune($this->retention);
        } catch (\Throwable $e) {
            self::quietly(fn () => $this->audit->append($a, 'release.prune_failed', ['release' => $release->id, 'error' => self::shortMessage($e)]));
        }
    }

    /**
     * Before a rollback: renders the target again when its folder is gone (pruned) or it was rendered with another
     * media base, whose links the site no longer uses. Only after that render succeeded does its manifest record
     * the current base. The live release's folder is never swapped in place: rerender brings it onto a new base.
     * Caller holds the publish lock.
     */
    private function prepareFolder(Manifest $target): void
    {
        $dir = $this->p->rendered($target->id);
        $rebase = $target->mediaBase !== $this->mediaBase && $target->id !== $this->m->currentId();
        if (!$rebase && !is_link($dir) && is_dir($dir)) {
            return;
        }
        $this->renderAgain($target, $dir);
        if ($rebase) {
            $target->mediaBase = $this->mediaBase;
            $this->wl->run(fn () => $this->m->saveRelease($target));
        }
    }

    /**
     * Re-renders a release into a dot-prefixed temp sibling and renames it into place, so a crash never leaves a
     * half-written r_NNNN folder that a later rollback would trust. A folder already there is moved aside (also to
     * a dot-prefixed sibling) only once the new one is rendered, moved back if the new one cannot take its place,
     * and removed once it has. Caller holds the publish lock, so any temp folder already there is left over from a
     * crash and is removed.
     */
    private function renderAgain(Manifest $target, string $dir): void
    {
        $tmp = $this->tempFolder($target->id);
        $aside = dirname($dir) . '/.' . $target->id . '.old.tmp.' . bin2hex(random_bytes(6));
        try {
            $this->r->render($target, $tmp, RenderMode::Live);
            self::moveAside($dir, $aside);
            if (!@rename($tmp, $dir)) {
                $kept = is_dir($aside) && !@rename($aside, $dir) ? '; its old folder was kept aside as ' . basename($aside) : '';
                throw new \RuntimeException('Cannot move the rendered release into ' . basename($dir) . $kept);
            }
        } catch (\Throwable $e) {
            self::quietly(static fn () => Fs::removeTree($tmp));
            throw $e;
        }
        self::quietly(static fn () => Fs::removeTree($aside));
    }

    /** Clears the way for a re-rendered folder: a symlink is removed, a real folder renamed to $aside. */
    private static function moveAside(string $dir, string $aside): void
    {
        if (is_link($dir)) {
            @unlink($dir);
        } elseif (is_dir($dir) && !@rename($dir, $aside)) {
            throw new \RuntimeException("Cannot move the old release folder $dir aside");
        }
    }

    /**
     * @return list<Change> the draft's unpublished changes, which are allowed only when discarding at the
     *     confirmed draft revision
     */
    private function refuseUnpublished(bool $discardDraft, ?int $draftRevision): array
    {
        $draft = $this->d->changes();
        if ($draft->changes === []) {
            return [];
        }
        if (!$discardDraft) {
            throw new DraftHasChanges($draft->changes, $draft->revision);
        }
        if ($draftRevision === null) {
            throw new ValidationFailed([new FieldError('/draft_revision', 'is required when discarding changes')]);
        }
        if ($draftRevision !== $draft->revision) {
            throw new StaleDraft($draft->revision, $this->d->changes($draftRevision)->changes);
        }
        return $draft->changes;
    }

    /** Runs a cleanup step whose own failure must not replace the error being handled. */
    private static function quietly(callable $step): void
    {
        try {
            $step();
        } catch (\Throwable) {
        }
    }

    private function entryMeta(string $type, string $id, int $version): ?VersionMeta
    {
        try {
            return $this->d->get($type, $id, $version)->meta;
        } catch (DomainError) {
            return null;   // unknown type or missing version: the change is still listed, without author
        }
    }

    /** @param array<array-key, mixed> $map @return array<string, string> */
    private static function stringMap(array $map): array
    {
        $out = [];
        foreach ($map as $k => $v) {
            $out[(string) $k] = (string) $v;
        }
        return $out;
    }

    private static function shortMessage(\Throwable $e): string
    {
        $msg = $e->getMessage();
        return mb_strlen($msg) > 300 ? mb_substr($msg, 0, 299) . '…' : $msg;
    }
}
