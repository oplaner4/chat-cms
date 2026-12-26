<?php

declare(strict_types=1);

namespace ChatCms\Draft;

use ChatCms\Error\InvalidId;
use ChatCms\Error\SlugTaken;
use ChatCms\Error\UnknownType;
use ChatCms\Error\ValidationFailed;
use ChatCms\Ids;
use ChatCms\Schema\FieldError;
use ChatCms\Schema\Kind;
use ChatCms\Schema\SchemaRegistry;
use ChatCms\Store\EntryStore;
use ChatCms\Store\Manifest;

/** The slugs of the pages in the draft: each valid and used once. */
final class PageSlugs
{
    public function __construct(private SchemaRegistry $schema, private EntryStore $entries)
    {
    }

    /**
     * The page's new slug, checked to be valid and free, and its slug before this write (null: new page).
     *
     * @param array<mixed> $data
     * @return array{0: string, 1: ?string}
     */
    public function check(Manifest $draft, string $type, string $id, array $data, ?int $current): array
    {
        $slug = self::validSlug((string) ($data['slug'] ?? ''));
        $this->requireFreeSlug($draft, Manifest::key($type, $id), $slug);
        $oldSlug = null;
        if ($current !== null) {
            $oldSlug = (string) ($this->entries->get($type, $id, $current)?->data['slug'] ?? '');
        }
        return [$slug, $oldSlug];
    }

    /** @return list<string> slugs of all page entries in the draft */
    public function all(Manifest $draft): array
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

    public function isPage(string $type): bool
    {
        try {
            return $this->schema->type($type)->kind === Kind::Page;
        } catch (UnknownType) {
            return false;
        }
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
}
