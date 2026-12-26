<?php

declare(strict_types=1);

namespace ChatCms\Render;

use ChatCms\Error\ContentInvalid;
use ChatCms\Error\InvalidId;
use ChatCms\Error\UnknownType;
use ChatCms\Ids;
use ChatCms\Media\MediaUrl;
use ChatCms\Schema\ContentValidator;
use ChatCms\Schema\FieldError;
use ChatCms\Schema\Kind;
use ChatCms\Schema\SchemaRegistry;
use ChatCms\Schema\TypeDef;
use ChatCms\Store\EntryStore;
use ChatCms\Store\Manifest;

/** Everything a release points to, loaded and validated once. */
final class ContentSnapshot
{
    private const string MEDIA_FILE = '#^[A-Za-z0-9_.-]+(/[A-Za-z0-9_.-]+)*$#D';

    /**
     * @param list<array{type:string,id:string,data:array}> $pages sorted by slug
     * @param array<string, array> $singletons type => data
     * @param array<string, array> $media id => data
     * @param array<string, string> $redirects
     * @param array<string, string> $templates page type => template
     * @param array<string, string> $slugs slug => entry key
     * @param array<string, TypeDef> $types the page and collection types
     * @param array<string, array<array-key, array>> $entries page or collection type => id => data, sorted by id
     */
    private function __construct(
        public readonly string $releaseId,
        private array $pages,
        private array $singletons,
        private array $media,
        private array $redirects,
        private array $templates,
        private array $slugs,
        private array $types,
        private array $entries,
        public readonly MediaUrl $urls,
    ) {
    }

    /** @throws ContentInvalid listing every invalid entry */
    public static function load(Manifest $m, EntryStore $e, SchemaRegistry $s, ContentValidator $v, MediaUrl $urls): self
    {
        $mediaExists = static fn (string $id): bool => isset($m->entries["media/$id"]);
        $entryExists = static fn (string $type, string $id): bool => isset($m->entries["$type/$id"]);
        $invalid = [];
        $pages = [];
        $singletons = [];
        $media = [];
        $templates = [];
        $slugs = [];
        $entries = [];
        foreach ($m->entries as $key => $version) {
            $key = (string) $key;
            $parts = explode('/', $key, 2);
            if (count($parts) !== 2) {
                $invalid[$key] = [new FieldError('', 'is not a valid entry key')];
                continue;
            }
            [$type, $id] = $parts;
            try {
                $def = $s->type($type);
            } catch (UnknownType) {
                $invalid[$key] = [new FieldError('', "type '$type' is not in the schema")];
                continue;
            }
            try {
                $entry = $e->get($type, $id, (int) $version);
            } catch (InvalidId) {
                $invalid[$key] = [new FieldError('', 'has an invalid id')];
                continue;
            }
            if ($entry === null) {
                $invalid[$key] = [new FieldError('', "version $version is missing")];
                continue;
            }
            $errors = $v->validate($type, $entry->data, $mediaExists, $entryExists);
            if ($errors !== []) {
                $invalid[$key] = $errors;
                continue;
            }
            switch ($def->kind) {
                case Kind::Page:
                    $slug = (string) $entry->data['slug'];
                    if (!self::isSlug($slug)) {
                        $invalid[$key] = [new FieldError('/slug', 'is not a valid slug')];
                        continue 2;
                    }
                    if (isset($slugs[$slug])) {
                        $invalid[$key] = [new FieldError('/slug', "is also used by {$slugs[$slug]}")];
                        continue 2;
                    }
                    $slugs[$slug] = $key;
                    $pages[] = ['type' => $type, 'id' => $id, 'data' => $entry->data];
                    $templates[$type] = (string) $def->template;
                    $entries[$type][$id] = $entry->data;
                    break;
                case Kind::Collection:
                    $entries[$type][$id] = $entry->data;
                    break;
                case Kind::Singleton:
                    $singletons[$type] = $entry->data;
                    break;
                case Kind::Media:
                    $fileErrors = self::mediaFileErrors($entry->data);
                    if ($fileErrors !== []) {
                        $invalid[$key] = $fileErrors;
                        continue 2;
                    }
                    $media[$id] = $entry->data;
                    break;
            }
        }

        $redirects = self::liveRedirects($m->redirects, $slugs, $invalid);

        if ($invalid !== []) {
            ksort($invalid, SORT_STRING);
            throw new ContentInvalid($invalid);
        }
        usort($pages, static fn (array $a, array $b): int => strcmp((string) $a['data']['slug'], (string) $b['data']['slug']));
        foreach ($entries as &$ofType) {
            ksort($ofType, SORT_STRING);
        }
        unset($ofType);
        return new self($m->id, $pages, $singletons, $media, $redirects, $templates, $slugs, self::listedTypes($s), $entries, $urls);
    }

    /** @return array<string, TypeDef> the types that entries() reads */
    private static function listedTypes(SchemaRegistry $s): array
    {
        $out = [];
        foreach ($s->types() as $def) {
            if ($def->kind === Kind::Page || $def->kind === Kind::Collection) {
                $out[$def->name] = $def;
            }
        }
        return $out;
    }

    /**
     * The valid redirects whose path is not a live page; each invalid one is added to $invalid['redirects'].
     *
     * @param array<array-key, mixed> $raw old path => new path
     * @param array<string, string> $slugs slug => entry key of the live pages
     * @param array<string, list<FieldError>> $invalid
     * @return array<string, string>
     */
    private static function liveRedirects(array $raw, array $slugs, array &$invalid): array
    {
        $redirects = [];
        foreach ($raw as $old => $new) {
            $old = (string) $old;
            $new = (string) $new;
            if ($old === '' || !self::isSlug($old) || !self::isSlug($new)) {
                $invalid['redirects'][] = new FieldError("/$old", 'is not a valid redirect');
                continue;
            }
            if (!isset($slugs[$old])) {   // a live page wins over a redirect from its path
                $redirects[$old] = $new;
            }
        }
        return $redirects;
    }

    private static function isSlug(string $slug): bool
    {
        try {
            Ids::slug($slug);
            return true;
        } catch (InvalidId) {
            return false;
        }
    }

    /** @return list<FieldError> */
    private static function mediaFileErrors(array $data): array
    {
        $errors = [];
        if (!self::isMediaFile($data['file'])) {
            $errors[] = new FieldError('/file', 'must be a relative file path');
        }
        foreach ((array) ($data['variants'] ?? []) as $w => $file) {
            if (!is_int($w) || !self::isMediaFile($file)) {
                $errors[] = new FieldError("/variants/$w", 'must map a width to a relative file path');
            }
        }
        return $errors;
    }

    private static function isMediaFile(mixed $file): bool
    {
        return is_string($file) && preg_match(self::MEDIA_FILE, $file) === 1 && !in_array('..', explode('/', $file), true);
    }

    /** @return list<array{type:string,id:string,data:array}> sorted by slug */
    public function pages(): array
    {
        return $this->pages;
    }

    public function template(string $pageType): string
    {
        return $this->templates[$pageType] ?? throw new \LogicException("No page of type '$pageType' in the snapshot");
    }

    /** A page or collection type; null for any other name. */
    public function type(string $name): ?TypeDef
    {
        return $this->types[$name] ?? null;
    }

    /** @return list<array{id: string, data: array}> the entries of a page or collection type, sorted by id */
    public function entries(string $type): array
    {
        $out = [];
        foreach ($this->entries[$type] ?? [] as $id => $data) {
            $out[] = ['id' => (string) $id, 'data' => $data];   // PHP makes ids of digits int keys
        }
        return $out;
    }

    /** The data of an entry of a page or collection type. */
    public function entry(string $type, string $id): ?array
    {
        return $this->entries[$type][$id] ?? null;
    }

    public function singleton(string $type): ?array
    {
        return $this->singletons[$type] ?? null;
    }

    /** @return array{url:string,alt:string,width:?int,height:?int,mime:string,bytes:int,variants:array<int|string,string>}|null */
    public function media(string $id): ?array
    {
        $d = $this->media[$id] ?? null;
        if ($d === null) {
            return null;
        }
        $variants = [];
        foreach ((array) ($d['variants'] ?? []) as $w => $file) {
            $variants[$w] = $this->urls->variant((string) $file);
        }
        return [
            'url' => $this->urls->of($d),
            'alt' => (string) $d['alt'],
            'width' => isset($d['width']) ? (int) $d['width'] : null,
            'height' => isset($d['height']) ? (int) $d['height'] : null,
            'mime' => (string) ($d['mime'] ?? ''),
            'bytes' => (int) ($d['bytes'] ?? 0),
            'variants' => $variants,
        ];
    }

    /** @return array<string, true> every URL of a media entry or variant, as media() gives it */
    public function mediaUrls(): array
    {
        $out = [];
        foreach (array_keys($this->media) as $id) {
            $m = $this->media((string) $id);
            $out[$m['url']] = true;
            foreach ($m['variants'] as $u) {
                $out[$u] = true;
            }
        }
        return $out;
    }

    /** @return array<string, string> old slug => new slug ('' = home); numeric slugs come back as int keys, so cast with (string) */
    public function redirects(): array
    {
        return $this->redirects;
    }

    public function hasPath(string $slug): bool
    {
        return isset($this->slugs[$slug]);
    }
}
