<?php

declare(strict_types=1);

namespace ChatCms\Draft;

use ChatCms\Actor;
use ChatCms\Clock;
use ChatCms\Error\Conflict;
use ChatCms\Error\EntryInUse;
use ChatCms\Error\Forbidden;
use ChatCms\Error\InvalidId;
use ChatCms\Error\NotAllowed;
use ChatCms\Error\NotFound;
use ChatCms\Error\SlugTaken;
use ChatCms\Error\UnknownType;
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
    private const string MEDIA_NOT_ALLOWED = 'media is changed through uploads, not entry tools';
    public const int MAX_ALT = 500;
    public const int MAX_CAPTION = 1000;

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
            if ($def->kind === Kind::Singleton) {
                throw new NotAllowed('singletons cannot be deleted');
            }
            Ids::entryId($id);
            $draft = $this->manifests->draft();
            $key = Manifest::key($type, $id);
            $current = $draft->version($type, $id) ?? throw new NotFound($key);
            if ($current !== $baseVersion) {
                throw $this->conflict($type, $id, $current);
            }
            $usedBy = $this->referringTo($draft, $type, $id);
            if ($usedBy !== []) {
                throw new EntryInUse($key, $usedBy);
            }
            unset($draft->entries[$key]);
            if ($def->kind === Kind::Page) {
                $draft->redirects = Redirects::afterDelete($draft->redirects, $this->draftSlugs($draft));
            }
            $this->recordChange($draft, $key, $a, 'entry.delete', ['key' => $key, 'version' => $current]);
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
            $out[] = new EntrySummary($key, $t, $id, $v, $live === null || ($live->entries[$key] ?? null) !== $v, $e?->meta->byName ?? '', $slug, $e->data ?? []);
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

    /**
     * The only way to write the built-in media type. Validates against the media schema and the alt/caption
     * rules, appends a version, puts it in the draft, bumps revision/changedAt and audits $action.
     * Takes the write lock unless $locked (the caller holds it).
     * @param array<mixed> $data @param array<string,mixed> $details extra audit details
     * @return int version
     */
    public function putMedia(?Actor $a, string $id, array $data, ?int $baseVersion, string $action, bool $locked = false, array $details = []): int
    {
        $fn = function () use ($a, $id, $data, $baseVersion, $action, $details): int {
            Ids::mediaId($id);
            $def = $this->schema->type('media');
            if ($a !== null) {
                $this->requireRole($a, $def);
            }
            $draft = $this->manifests->draft();
            $key = Manifest::key('media', $id);
            $this->checkBase($draft, 'media', $id, $baseVersion, ' (not in the draft)');
            $errors = [
                ...$this->validator->validate('media', $data, $this->mediaExists(...)),
                ...self::mediaTextErrors((string) ($data['mime'] ?? ''), $data['alt'] ?? '', $data['caption'] ?? null),
            ];
            if ($errors !== []) {
                $unique = [];
                foreach ($errors as $e) {
                    $unique["$e->path\0$e->message"] = $e;
                }
                throw new ValidationFailed(array_values($unique));
            }
            $meta = $a === null ? VersionMeta::system($this->clock) : VersionMeta::from($a, $this->clock);
            $version = $this->entries->append('media', $id, $data, $meta);
            $draft->entries[$key] = $version;
            $this->recordChange($draft, $key, $a, $action, ['key' => $key, 'version' => $version] + $details);
            return $version;
        };
        return $locked ? $fn() : $this->lock->run($fn);
    }

    /** Removes media/<id> from the draft (revision/changedAt/audit); its versions and files stay. No-op if absent. */
    public function removeMedia(?Actor $a, string $id, string $action, bool $locked = false): void
    {
        $fn = function () use ($a, $id, $action): void {
            Ids::mediaId($id);
            if ($a !== null) {
                $this->requireRole($a, $this->schema->type('media'));
            }
            $draft = $this->manifests->draft();
            $key = Manifest::key('media', $id);
            $current = $draft->version('media', $id);
            if ($current === null) {
                return;
            }
            unset($draft->entries[$key]);
            $this->recordChange($draft, $key, $a, $action, ['key' => $key, 'version' => $current]);
        };
        $locked ? $fn() : $this->lock->run($fn);
    }

    /**
     * Alt text is required for images (1–500 characters after trimming) and optional for PDFs (≤ 500);
     * a caption has at most 1000 characters. Values are checked as given: trim before calling.
     * @return list<FieldError>
     */
    public static function mediaTextErrors(string $mime, mixed $alt, mixed $caption): array
    {
        $errors = [];
        if (!is_string($alt)) {
            $errors[] = new FieldError('/alt', 'must be a string');
        } elseif (str_starts_with($mime, 'image/') && trim($alt) === '') {
            $errors[] = new FieldError('/alt', 'is required for images: describe what the image shows');
        } elseif (mb_strlen($alt, 'UTF-8') > self::MAX_ALT) {
            $errors[] = new FieldError('/alt', 'must be at most ' . self::MAX_ALT . ' characters');
        }
        if ($caption !== null && !is_string($caption)) {
            $errors[] = new FieldError('/caption', 'must be a string');
        } elseif (is_string($caption) && mb_strlen($caption, 'UTF-8') > self::MAX_CAPTION) {
            $errors[] = new FieldError('/caption', 'must be at most ' . self::MAX_CAPTION . ' characters');
        }
        return $errors;
    }

    /**
     * Caller holds the write lock. Checks run in this order: role, kind and id, base version, schema, slug.
     *
     * @param array<mixed> $data
     */
    private function write(Actor $a, string $type, string $id, array $data, ?int $baseVersion, ?string $note, string $action, ?int $from, array $extra = []): int
    {
        $def = $this->writableType($a, $type, $id);
        $draft = $this->manifests->draft();
        $key = Manifest::key($type, $id);
        $current = $this->checkBase($draft, $type, $id, $baseVersion, ' (not in the draft; create it without base_version)');

        // an entry may refer to itself, also before its first save
        $entryExists = static fn (string $t, string $i): bool => ($t === $type && $i === $id) || $draft->version($t, $i) !== null;
        $errors = $this->validator->validate($type, $data, $this->mediaExists(...), $entryExists);
        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }
        [$slug, $oldSlug] = $def->kind === Kind::Page ? $this->pageSlugs($draft, $type, $id, $data, $current) : [null, null];

        $version = $this->entries->append($type, $id, $data, VersionMeta::from($a, $this->clock, $note));
        $draft->entries[$key] = $version;
        if ($slug !== null) {
            $draft->redirects = $oldSlug !== null && $oldSlug !== $slug
                ? Redirects::afterSlugChange($draft->redirects, $oldSlug, $slug, $this->draftSlugs($draft))
                : Redirects::pruneLive($draft->redirects, $this->draftSlugs($draft));
        }
        $details = ['key' => $key, 'version' => $version];
        if ($from !== null) {
            $details['from'] = $from;
        }
        $this->recordChange($draft, $key, $a, $action, $details + $extra);
        return $version;
    }

    /**
     * Marks $key as changed in the draft (bumps revision and changedAt), saves the draft and audits $action.
     * @param array<string,mixed> $details
     */
    private function recordChange(Manifest $draft, string $key, ?Actor $a, string $action, array $details): void
    {
        $draft->revision++;
        $draft->changedAt[$key] = $draft->revision;
        $this->manifests->saveDraft($draft);
        $this->audit->append($a, $action, $details);
    }

    /** @return list<string> sorted keys of the other draft entries that refer to $type/$id */
    private function referringTo(Manifest $draft, string $type, string $id): array
    {
        $out = [];
        foreach ($draft->entries as $key => $v) {
            $key = (string) $key;
            [$t, $i] = explode('/', $key, 2);
            if ($key === Manifest::key($type, $id) || !$this->isKnownType($t)) {
                continue;
            }
            foreach ($this->validator->references($t, $this->entries->get($t, $i, $v)->data ?? []) as $ref) {
                if ($ref['type'] === $type && $ref['id'] === $id) {
                    $out[] = $key;
                    break;
                }
            }
        }
        sort($out, SORT_STRING);
        return $out;
    }

    private function isKnownType(string $type): bool
    {
        try {
            $this->schema->type($type);
            return true;
        } catch (UnknownType) {
            return false;
        }
    }

    /** The type, when $a may write it and $id is a valid id for it. */
    private function writableType(Actor $a, string $type, string $id): TypeDef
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
        return $def;
    }

    /**
     * The entry's draft version, when $baseVersion matches it (null: the entry is new).
     * $missingHint follows the key in the NotFound for a base version given for an entry the draft lacks.
     */
    private function checkBase(Manifest $draft, string $type, string $id, ?int $baseVersion, string $missingHint): ?int
    {
        $current = $draft->version($type, $id);
        if ($current !== null && $baseVersion !== $current) {
            throw $this->conflict($type, $id, $current);
        }
        if ($current === null && $baseVersion !== null) {
            throw new NotFound(Manifest::key($type, $id) . $missingHint);
        }
        return $current;
    }

    /**
     * The page's new slug, checked to be valid and free, and its slug before this write (null: new page).
     *
     * @param array<mixed> $data
     * @return array{0: string, 1: ?string}
     */
    private function pageSlugs(Manifest $draft, string $type, string $id, array $data, ?int $current): array
    {
        $slug = self::validSlug((string) ($data['slug'] ?? ''));
        $this->requireFreeSlug($draft, Manifest::key($type, $id), $slug);
        $oldSlug = null;
        if ($current !== null) {
            $oldSlug = (string) ($this->entries->get($type, $id, $current)?->data['slug'] ?? '');
        }
        return [$slug, $oldSlug];
    }

    /** Refuses a slug another page of the draft already has. */
    private function requireFreeSlug(Manifest $draft, string $key, string $slug): void
    {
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
        } catch (UnknownType) {
            return false;
        }
    }

    /** @return list<string> slugs of all page entries in the draft */
    private function draftSlugs(Manifest $draft): array
    {
        $out = [];
        foreach ($draft->entries as $key => $v) {
            [$t, $id] = explode('/', (string) $key, 2);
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
