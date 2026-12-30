<?php

declare(strict_types=1);

namespace ChatCms\Store;

final class Manifest
{
    public string $id = 'draft';
    public int $revision = 0;
    /** @var array<string,int> "type/id" => version */
    public array $entries = [];
    /** @var array<string,string> old path => new path */
    public array $redirects = [];
    /** @var array<string,int> draft only: "type/id" => draft revision at which it last changed (kept for deletions) */
    public array $changedAt = [];
    public ?string $note = null;
    public ?string $by = null;
    public ?string $byName = null;
    public ?string $at = null;
    public ?string $status = null;
    public ?string $codeHash = null;
    /** releases only: the media base (Config::mediaBase()) the release was rendered with, '' for site-relative media */
    public string $mediaBase = '';
    /** releases only: made by the daily re-render, not by a person; see Retention */
    public bool $automatic = false;

    /** @return array<string,mixed> empty maps are objects so they serialise as {} */
    public function toArray(): array
    {
        $out = [
            'id' => $this->id,
            'revision' => $this->revision,
            'entries' => (object) $this->entries,
            'redirects' => (object) $this->redirects,
            'note' => $this->note,
            'by' => $this->by,
            'byName' => $this->byName,
            'at' => $this->at,
            'status' => $this->status,
            'codeHash' => $this->codeHash,
        ];
        if ($this->id === 'draft') {
            $out['changedAt'] = (object) $this->changedAt;
        } else {
            $out['mediaBase'] = $this->mediaBase;
            if ($this->automatic) {
                $out['automatic'] = true;
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $a */
    public static function fromArray(array $a): self
    {
        $m = new self();
        $m->id = (string) ($a['id'] ?? 'draft');
        $m->revision = (int) ($a['revision'] ?? 0);
        $m->entries = array_map('intval', (array) ($a['entries'] ?? []));
        $m->redirects = array_map('strval', (array) ($a['redirects'] ?? []));
        $m->changedAt = array_map('intval', (array) ($a['changedAt'] ?? []));
        $m->mediaBase = (string) ($a['mediaBase'] ?? '');
        $m->automatic = ($a['automatic'] ?? false) === true;
        foreach (['note', 'by', 'byName', 'at', 'status', 'codeHash'] as $k) {
            $m->$k = isset($a[$k]) ? (string) $a[$k] : null;
        }
        return $m;
    }

    public function version(string $type, string $id): ?int
    {
        return $this->entries[self::key($type, $id)] ?? null;
    }

    public static function key(string $type, string $id): string
    {
        return "$type/$id";
    }
}
