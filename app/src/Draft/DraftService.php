<?php

declare(strict_types=1);

namespace ChatCms\Draft;

use ChatCms\Actor;
use ChatCms\Clock;
use ChatCms\Error\Conflict;
use ChatCms\Error\Forbidden;
use ChatCms\Error\InvalidId;
use ChatCms\Error\NotAllowed;
use ChatCms\Error\NotFound;
use ChatCms\Error\SlugTaken;
use ChatCms\Error\ValidationFailed;
use ChatCms\Ids;
use ChatCms\Schema\ContentValidator;
use ChatCms\Schema\FieldError;
use ChatCms\Schema\Kind;
use ChatCms\Schema\SchemaRegistry;
use ChatCms\Schema\TypeDef;
use ChatCms\Store\AuditLog;
use ChatCms\Store\EntryStore;
use ChatCms\Store\EntryVersion;
use ChatCms\Store\Manifest;
use ChatCms\Store\ManifestStore;
use ChatCms\Store\VersionMeta;
use ChatCms\Store\WriteLock;

final class DraftService
{
    private const MEDIA_NOT_ALLOWED = 'media is changed through uploads, not entry tools';

    public function __construct(
        private SchemaRegistry $schema,
        private ContentValidator $validator,
        private EntryStore $entries,
        private ManifestStore $manifests,
        private WriteLock $lock,
        private AuditLog $audit,
        private Clock $clock,
    ) {
    }

    public function get(string $type, string $id, ?int $version = null): EntryVersion
    {
        $this->schema->type($type);
        $v = $version ?? $this->manifests->draft()->version($type, $id);
        $found = $v === null ? null : $this->entries->get($type, $id, $v);
        return $found ?? throw new NotFound(Manifest::key($type, $id) . ($version !== null ? " version $version" : ''));
    }

    /** @param array<mixed> $data @return int new version */
    public function save(Actor $a, string $type, string $id, array $data, ?int $baseVersion, ?string $note = null): int
    {
        return $this->lock->run(fn (): int => $this->write($a, $type, $id, $data, $baseVersion, $note, 'entry.save', null));
    }

    /**
     * Applies small edit operations to the current draft of an entry and saves the result as a new version.
     * @param array<mixed> $ops @return int new version
     */
    public function patch(Actor $a, string $type, string $id, array $ops, int $baseVersion, ?string $note = null): int
    {
        return $this->lock->run(function () use ($a, $type, $id, $ops, $baseVersion, $note): int {
            $current = $this->get($type, $id);
            if ($current->version !== $baseVersion) {
                throw $this->conflict($type, $id, $current->version);
            }
            $data = EntryPatcher::apply($current->data, $ops);
            return $this->write($a, $type, $id, $data, $baseVersion, $note, 'entry.save', null, ['patched' => true]);
        });
    }

    public function delete(Actor $a, string $type, string $id, int $baseVersion): void
    {
        $this->lock->run(function () use ($a, $type, $id, $baseVersion): void {
            $def = $this->schema->type($type);
            $this->requireRole($a, $def);
            if ($def->kind === Kind::Media) {
                throw new NotAllowed(self::MEDIA_NOT_ALLOWED);
            }
            if ($def->kind !== Kind::Page) {
                throw new NotAllowed('singletons cannot be deleted');
            }
            Ids::entryId($id);
            $draft = $this->manifests->draft();
            $key = Manifest::key($type, $id);
            $current = $draft->version($type, $id) ?? throw new NotFound($key);
            if ($current !== $baseVersion) {
                throw $this->conflict($type, $id, $current);
            }
            unset($draft->entries[$key]);
            $draft->redirects = Redirects::afterDelete($draft->redirects, $this->liveSlugs($draft));
            $draft->revision++;
            $draft->changedAt[$key] = $draft->revision;
            $this->manifests->saveDraft($draft);
            $this->audit->append($a, 'entry.delete', ['key' => $key, 'version' => $current]);
        });
    }

    public function restore(Actor $a, string $type, string $id, int $version): int
    {
        return $this->lock->run(function () use ($a, $type, $id, $version): int {
            $this->schema->type($type);
            $old = $this->entries->get($type, $id, $version)
                ?? throw new NotFound(Manifest::key($type, $id) . " version $version");
            $base = $this->manifests->draft()->version($type, $id);
            return $this->write($a, $type, $id, $old->data, $base, "Restored version $version", 'entry.restore', $version);
        });
    }

    /** @return list<EntryVersion> newest first */
    public function history(string $type, string $id): array
    {
        $this->schema->type($type);
        $out = [];
        foreach (array_reverse($this->entries->versions($type, $id)) as $v) {
            $e = $this->entries->get($type, $id, $v);
            if ($e !== null) {
                $out[] = $e;
            }
        }
        return $out;
    }

    /** @return list<EntrySummary> */
    public function list(?string $type = null): array
    {
        if ($type !== null) {
            $this->schema->type($type);
        }
        $draft = $this->manifests->draft();
        $live = $this->liveManifest();
        $keys = array_map('strval', array_keys($draft->entries));
        sort($keys, SORT_STRING);
        $out = [];
        foreach ($keys as $key) {
            [$t, $id] = explode('/', $key, 2);
            if ($type !== null && $t !== $type) {
                continue;
            }
            $v = $draft->entries[$key];
            $e = $this->entries->get($t, $id, $v);
            $slug = null;
            if ($e !== null && $this->isPage($t)) {
                $slug = (string) ($e->data['slug'] ?? '');
            }
            $out[] = new EntrySummary($key, $t, $id, $v, $live === null || ($live->entries[$key] ?? null) !== $v, $e?->meta->byName ?? '', $slug);
        }
        return $out;
    }

    public function changes(?int $sinceRevision = null): DraftChanges
    {
        $draft = $this->manifests->draft();
        $live = $this->liveManifest();
        $liveEntries = $live === null ? [] : $live->entries;
        $out = [];
        foreach ($draft->entries as $key => $v) {
            $key = (string) $key;
            if (!isset($liveEntries[$key])) {
                $kind = 'added';
            } elseif ($liveEntries[$key] !== $v) {
                $kind = 'modified';
            } else {
                continue;
            }
            if ($sinceRevision !== null && ($draft->changedAt[$key] ?? 0) <= $sinceRevision) {
                continue;
            }
            [$t, $id] = explode('/', $key, 2);
            $meta = $this->entries->get($t, $id, $v)?->meta;
            $out[$key] = new Change($key, $kind, $meta?->byName, $meta?->at);
        }
        foreach ($liveEntries as $key => $_) {
            $key = (string) $key;
            if (isset($draft->entries[$key])) {
                continue;
            }
            if ($sinceRevision !== null && ($draft->changedAt[$key] ?? 0) <= $sinceRevision) {
                continue;
            }
            $out[$key] = new Change($key, 'removed', null, null);
        }
        ksort($out, SORT_STRING);
        return new DraftChanges($draft->revision, array_values($out));
    }

    public function mediaExists(string $mediaId): bool
    {
        return $this->manifests->draft()->version('media', $mediaId) !== null;
    }

    /** Caller holds the write lock. @param array<mixed> $data */
    private function write(Actor $a, string $type, string $id, array $data, ?int $baseVersion, ?string $note, string $action, ?int $from, array $extra = []): int
    {
        $def = $this->schema->type($type);
        $this->requireRole($a, $def);
        if ($def->kind === Kind::Media) {
            throw new NotAllowed(self::MEDIA_NOT_ALLOWED);
        }
        if ($def->kind === Kind::Singleton) {
            if ($id !== $type) {
                throw new NotFound(Manifest::key($type, $id));
            }
        } else {
            Ids::entryId($id);
        }

        $draft = $this->manifests->draft();
        $key = Manifest::key($type, $id);
        $current = $draft->version($type, $id);
        if ($current !== null && $baseVersion !== $current) {
            throw $this->conflict($type, $id, $current);
        }
        if ($current === null && $baseVersion !== null) {
            throw new NotFound("{$key} (not in the draft; create it without base_version)");
        }

        $errors = $this->validator->validate($type, $data, $this->mediaExists(...));
        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        $slug = null;
        $oldSlug = null;
        if ($def->kind === Kind::Page) {
            $slug = self::validSlug((string) ($data['slug'] ?? ''));
            foreach ($draft->entries as $other => $ov) {
                $other = (string) $other;
                if ($other === $key) {
                    continue;
                }
                [$ot, $oid] = explode('/', $other, 2);
                if (!$this->isPage($ot)) {
                    continue;
                }
                $oe = $this->entries->get($ot, $oid, $ov);
                if ($oe !== null && (string) ($oe->data['slug'] ?? '') === $slug) {
                    throw new SlugTaken($slug, $other);
                }
            }
            if ($current !== null) {
                $oldSlug = (string) ($this->entries->get($type, $id, $current)?->data['slug'] ?? '');
            }
        }

        $version = $this->entries->append($type, $id, $data, VersionMeta::from($a, $this->clock, $note));
        $draft->entries[$key] = $version;
        if ($slug !== null) {
            $draft->redirects = $oldSlug !== null && $oldSlug !== $slug
                ? Redirects::afterSlugChange($draft->redirects, $oldSlug, $slug, $this->liveSlugs($draft))
                : Redirects::pruneLive($draft->redirects, $this->liveSlugs($draft));
        }
        $draft->revision++;
        $draft->changedAt[$key] = $draft->revision;
        $this->manifests->saveDraft($draft);
        $details = ['key' => $key, 'version' => $version];
        if ($from !== null) {
            $details['from'] = $from;
        }
        $this->audit->append($a, $action, $details + $extra);
        return $version;
    }

    /** Ids::slug, reported as a field error. */
    private static function validSlug(string $slug): string
    {
        try {
            return Ids::slug($slug);
        } catch (InvalidId) {
            $first = explode('/', $slug)[0];
            $msg = in_array($first, Ids::RESERVED, true)
                ? "is reserved (cannot start with $first)"
                : 'must be lowercase letters, digits and hyphens, separated by /';
            throw new ValidationFailed([new FieldError('/slug', $msg)]);
        }
    }

    private function requireRole(Actor $a, TypeDef $def): void
    {
        if (!$a->role->allows($def->writeRole)) {
            throw new Forbidden($def->writeRole);
        }
    }

    private function conflict(string $type, string $id, int $current): Conflict
    {
        $meta = $this->entries->get($type, $id, $current)?->meta;
        return new Conflict($current, $meta->byName ?? '', $meta->at ?? '');
    }

    private function isPage(string $type): bool
    {
        try {
            return $this->schema->type($type)->kind === Kind::Page;
        } catch (\ChatCms\Error\UnknownType) {
            return false;
        }
    }

    /** @return list<string> slugs of all page entries in the draft */
    private function liveSlugs(Manifest $draft): array
    {
        $out = [];
        foreach ($draft->entries as $key => $v) {
            [$t, $id] = explode((string) '/', (string) $key, 2);
            if ($this->isPage($t)) {
                $out[] = (string) ($this->entries->get($t, $id, $v)?->data['slug'] ?? '');
            }
        }
        return $out;
    }

    private function liveManifest(): ?Manifest
    {
        $id = $this->manifests->currentId();
        return $id === null ? null : $this->manifests->release($id);
    }
}
