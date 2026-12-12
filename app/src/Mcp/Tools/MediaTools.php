<?php

declare(strict_types=1);

namespace ChatCms\Mcp\Tools;

use ChatCms\Actor;
use ChatCms\Config;
use ChatCms\Error\MediaRejected;
use ChatCms\Error\NotFound;
use ChatCms\Error\ValidationFailed;
use ChatCms\Mcp\ToolArgs;
use ChatCms\Mcp\ToolDefinition;
use ChatCms\Media\MediaImporter;
use ChatCms\Media\MediaLibrary;
use ChatCms\Media\MediaLimits;
use ChatCms\Media\S3\StorageError;
use ChatCms\Media\UploadTickets;
use ChatCms\Role;
use ChatCms\Schema\FieldError;
use ChatCms\Store\ManifestStore;

/** Tools for images and files: upload links, import from a URL, and the media library. URLs are absolute. */
final class MediaTools
{
    private const int MAX_ALT = 500;
    private const int MAX_PURPOSE = 200;
    private const int MAX_LIMIT = 200;

    /** What an agent can tell the user about a refused upload, by reason. */
    private const array REASONS = [
        'too_large' => 'the file is larger than the size limit',
        'empty' => 'no file arrived, or it arrived incomplete',
        'type_mismatch' => 'the file content does not match its image type',
        'too_many_pixels' => 'the image has too many pixels',
        'not_allowed' => 'the user is no longer allowed to upload to this site',
        'too_many_entries' => 'the archive lists too many files to check',
        'corrupt' => 'the file could not be read',
        'invalid_alt' => 'the alt text given with the link does not fit',
        'server_error' => 'the server failed while storing it',
        'storage_error' => 'the media storage refused the file',
    ];

    public function __construct(
        private readonly MediaLibrary $media,
        private readonly MediaImporter $importer,
        private readonly ManifestStore $manifests,
        private readonly Config $config,
        private readonly UploadTickets $tickets,
        private readonly MediaLimits $limits,
    ) {
    }

    /** @return list<ToolDefinition> */
    public function definitions(): array
    {
        $mediaId = ['type' => 'string', 'description' => 'A media id like m_0123456789ab'];
        $schema = static fn (array $props, array $required): array => ['type' => 'object', 'properties' => $props, 'required' => $required, 'additionalProperties' => false];
        $def = static fn (string $name, string $title, string $description, array $schema, array $annotations, \Closure $h, Role $role = Role::Editor): ToolDefinition
            => new ToolDefinition($name, $title, $description, $schema, $annotations, $role, $h);

        return [
            $def('request_upload', 'Request an upload link',
                'Get a one-time link for one image or file. If you can read the file yourself (for example with a shell), send it yourself: follow upload_hint in the answer, which says how this site takes files; otherwise the user opens the link on their device. Pass alt (a description of the image, 1-500 characters) and purpose (what it is for, shown on the upload page). Give the user the url; it works for 15 minutes and 3 attempts. Then call check_upload with upload_id. Uploaded files are reachable by their direct link immediately, before publish. An identical file already in the library keeps its existing alt text; use update_media to change it.',
                $schema(['alt' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_ALT], 'purpose' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_PURPOSE]], ['alt', 'purpose']),
                [], fn (ToolArgs $a, Actor $u): array => $this->requestUpload($a, $u)),
            $def('check_upload', 'Check an upload',
                'Check whether the user has uploaded the file for an upload link. status is waiting, processing (the file has arrived and is being checked: call again shortly), done (with media_id and media), rejected (with reason; when can_retry is true the user can try again with the same link) or expired (request a new link).',
                $schema(['upload_id' => ['type' => 'string']], ['upload_id']),
                ['read_only' => true], fn (ToolArgs $a, Actor $u): array => $this->checkUpload($a)),
            $def('import_media_from_url', 'Import a file from a URL',
                'Download an image or file from a public http(s) URL into the media library. Pass alt (required for images) and optionally caption. Identical files are stored once (deduplicated: true). An identical file already in the library keeps its existing alt text; use update_media to change it.',
                $schema(['url' => ['type' => 'string'], 'alt' => ['type' => 'string', 'maxLength' => self::MAX_ALT], 'caption' => ['type' => 'string', 'maxLength' => 1000]], ['url', 'alt']),
                [], fn (ToolArgs $a, Actor $u): array => $this->import($a, $u)),
            $def('list_media', 'List media',
                'List the images and files in the draft, most recently changed first, with their URL, size, alt text and version.',
                $schema(['limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIMIT], 'offset' => ['type' => 'integer', 'minimum' => 0]], []),
                ['read_only' => true], fn (ToolArgs $a, Actor $u): array => $this->list($a)),
            $def('get_media', 'Read a media item',
                'Read one image or file: URLs of the original and its resized variants, alt text, caption, version (the base_version for update_media) and which entries use it in the draft and live.',
                $schema(['media_id' => $mediaId], ['media_id']),
                ['read_only' => true], fn (ToolArgs $a, Actor $u): array => $this->get($a->string('media_id'))),
            $def('update_media', 'Change alt text or caption',
                'Change the alt text and/or caption of an image or file. Pass base_version from get_media; an empty caption removes it.',
                $schema(['media_id' => $mediaId, 'base_version' => ['type' => 'integer', 'minimum' => 1], 'alt' => ['type' => 'string', 'maxLength' => self::MAX_ALT], 'caption' => ['type' => 'string', 'maxLength' => 1000]], ['media_id', 'base_version']),
                ['idempotent' => true], fn (ToolArgs $a, Actor $u): array => $this->update($a, $u)),
            $def('delete_media', 'Remove a media item',
                'Remove an image or file from the media library of the draft; ask the user first. Refused while a draft entry uses it. The file stays reachable until purge_media.',
                $schema(['media_id' => $mediaId], ['media_id']),
                ['destructive' => true], fn (ToolArgs $a, Actor $u): array => $this->delete($a, $u)),
            $def('purge_media', 'Delete a file for good',
                'Delete the file itself, for takedowns; publishers only; ask the user first. Without confirm it only reports the impact: live_affected, the releases and entry versions that use it, and used_in_draft (draft entries using it; confirm is refused until they no longer do). With confirm: true it deletes the file.',
                $schema(['media_id' => $mediaId, 'confirm' => ['type' => 'boolean']], ['media_id']),
                ['destructive' => true], fn (ToolArgs $a, Actor $u): array => $this->purge($a, $u),
                Role::Publisher),
        ];
    }

    /** @return array<string,mixed> */
    private function requestUpload(ToolArgs $a, Actor $u): array
    {
        $alt = trim($a->string('alt'));
        $purpose = trim($a->string('purpose'));
        $errors = [];
        $altLength = mb_strlen($alt, 'UTF-8');
        if ($altLength < 1 || $altLength > self::MAX_ALT) {
            $errors[] = new FieldError('/alt', 'must be 1 to ' . self::MAX_ALT . ' characters: describe what the image shows');
        }
        $purposeLength = mb_strlen($purpose, 'UTF-8');
        if ($purposeLength < 1 || $purposeLength > self::MAX_PURPOSE) {
            $errors[] = new FieldError('/purpose', 'must be 1 to ' . self::MAX_PURPOSE . ' characters');
        }
        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }
        $t = $this->tickets->issue($a->claims(), $alt, $purpose);
        $url = $this->config->baseUrl . '/upload?t=' . $t['url_token'];
        $downloads = $this->limits->downloads()->list();
        $hint = $this->uploadHint($url, $t['url_token']);
        if ($downloads !== []) {
            $hint .= ' Always send X-File-Name: files ending in .' . implode(' or .', $downloads) . ' are accepted by their name only.';
        }
        return [
            'upload_id' => $t['upload_id'],
            'url' => $url,
            'upload_hint' => $hint,
            'expires_at' => $t['expires_at'],
            'max_bytes' => $this->limits->maxBytes(),
            'types' => $this->limits->types()->names(),
            'download_extensions' => $downloads,
        ];
    }

    /** How an agent that can read the file sends it itself: one POST, or in `direct` mode three steps. */
    private function uploadHint(string $url, string $ticket): string
    {
        if ($this->config->storage?->isDirect() !== true) {
            return sprintf('If you can read the file yourself: curl -T <file> -X POST -H "Content-Type: application/octet-stream" -H "X-File-Name: <the file\'s name, percent-encoded>" "%s". The answer is JSON; if the connection drops, call check_upload. Otherwise give the user the url.', $url);
        }
        $base = $this->config->baseUrl;
        return 'If you can read the file yourself, three steps: '
            . sprintf('1) curl -X POST -H "X-File-Size: <bytes>" -H "X-File-Name: <the file\'s name, percent-encoded>" "%s/upload/direct?t=%s" answers JSON with put_url; ', $base, $ticket)
            . '2) curl -T <file> -H "Content-Type: application/octet-stream" "<put_url>"; '
            . sprintf('3) curl -X POST "%s/upload/complete?t=%s" answers JSON with the media id or a reason. ', $base, $ticket)
            . "If step 3's connection drops, call check_upload. Otherwise give the user the url.";
    }

    /** @return array<string,mixed> */
    private function checkUpload(ToolArgs $a): array
    {
        $id = $a->string('upload_id');
        if (preg_match('/^[0-9a-f]{32}$/D', $id) !== 1) {
            throw new ValidationFailed([new FieldError('/upload_id', 'must be the upload_id from request_upload')]);
        }
        $s = $this->tickets->status($id);
        return match ($s['status']) {
            'done' => $this->uploadDone($s),
            'waiting' => $s + ['can_retry' => false, 'message' => 'The user has not uploaded a file yet.'],
            'rejected' => $this->uploadRejected($s),
            'processing' => $s + ['can_retry' => false, 'message' => 'The file has arrived and is being checked. Call check_upload again shortly.'],
            default => $s + ['can_retry' => false, 'message' => 'The upload link has expired. Call request_upload for a new link.'],
        };
    }

    /**
     * @param array<string,mixed> $s
     * @return array<string,mixed>
     */
    private function uploadDone(array $s): array
    {
        try {
            $s['media'] = $this->get($s['media_id'] ?? '');
        } catch (NotFound) {
            $s['media'] = null;   // removed from the draft since
        }
        return $s + ['can_retry' => false];
    }

    /**
     * @param array<string,mixed> $s
     * @return array<string,mixed>
     */
    private function uploadRejected(array $s): array
    {
        $reason = $s['reason'] ?? null;
        $left = $s['attempts_left'] ?? 0;
        $why = $reason === 'unsupported_type' ? 'the file is not ' . $this->limits->types()->describe() : (self::REASONS[$reason] ?? 'it was refused');
        if ($left > 0 && $reason !== 'invalid_alt') {
            return $s + ['can_retry' => true, 'message' => "The file was not accepted: $why. The user can try again with the same link ($left attempts left)."];
        }
        return $s + ['can_retry' => false, 'message' => "The file was not accepted: $why. Call request_upload for a new link."];
    }

    /** @return array<string,mixed> */
    private function import(ToolArgs $a, Actor $u): array
    {
        try {
            $r = $this->importer->import($u, $a->string('url'), $a->string('alt'), $a->optionalString('caption'));
        } catch (StorageError $e) {
            throw new MediaRejected('storage_error', $e->forPeople());
        }
        return ['media_id' => $r->id, 'deduplicated' => $r->deduplicated, 'warnings' => $r->warnings, 'media' => $this->get($r->id)];
    }

    /**
     * A bucket failure is told as it is for uploads: its S3 code and the advice, nothing more.
     * @return array<string,mixed>
     */
    private function purge(ToolArgs $a, Actor $u): array
    {
        try {
            return $this->media->purge($u, $a->string('media_id'), $a->bool('confirm', false));
        } catch (StorageError $e) {
            throw new MediaRejected('storage_error', $e->forPeople());
        }
    }

    /** @return array<string,mixed> */
    private function list(ToolArgs $a): array
    {
        $limit = $a->optionalInt('limit') ?? 100;
        $offset = $a->optionalInt('offset') ?? 0;
        $errors = [];
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            $errors[] = new FieldError('/limit', 'must be between 1 and ' . self::MAX_LIMIT);
        }
        if ($offset < 0) {
            $errors[] = new FieldError('/offset', 'must not be negative');
        }
        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }
        $total = 0;
        foreach (array_keys($this->manifests->draft()->entries) as $key) {
            if (preg_match('#^media/m_[0-9a-f]{12}$#D', (string) $key) === 1) {
                $total++;
            }
        }
        $items = [];
        foreach ($this->media->list($limit, $offset) as $m) {
            $m['url'] = $this->absolute($m['url']);
            $items[] = $m;
        }
        return ['media' => $items, 'total' => $total];
    }

    /** @return array<string,mixed> */
    private function get(string $id): array
    {
        $m = $this->media->get($id);
        $m['url'] = $this->absolute($m['url']);
        $variants = [];
        foreach ($m['variants'] as $w => $path) {
            $variants[(string) $w] = $this->absolute($path);
        }
        $m['variants'] = $variants === [] ? new \stdClass() : $variants;   // {} on the wire, not []
        return $m;
    }

    /** @return array<string,mixed> */
    private function update(ToolArgs $a, Actor $u): array
    {
        $id = $a->string('media_id');
        $base = $a->int('base_version');
        $alt = $a->optionalString('alt');
        $caption = $a->optionalString('caption');
        if ($alt === null && $caption === null) {
            throw new ValidationFailed([new FieldError('/alt', 'pass alt, caption or both')]);
        }
        return ['media_id' => $id, 'version' => $this->media->update($u, $id, $base, $alt, $caption)];
    }

    /** @return array<string,mixed> */
    private function delete(ToolArgs $a, Actor $u): array
    {
        $id = $a->string('media_id');
        $this->media->delete($u, $id);
        return ['media_id' => $id, 'deleted' => true];
    }

    /** A site path made absolute; a URL that already is (media behind the media base) is kept. */
    private function absolute(string $sitePath): string
    {
        if (preg_match('#^https?://#i', $sitePath) === 1) {
            return $sitePath;
        }
        return $this->config->baseUrl . $sitePath;
    }
}
