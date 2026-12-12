<?php

declare(strict_types=1);

namespace ChatCms\Media;

/**
 * The file types the media library can accept (the catalogue, SVG never), and the ones this site accepts
 * (media.types in config.php). Each type needs its own content check in MediaProcessor, so the catalogue is code;
 * the site only picks from it. Everything that names the types for people, browsers or agents (the upload page and
 * its script, rejection messages, the agent's reasons, describe_site) takes them from here.
 */
final class MediaTypes
{
    /** config name => [type, kind, stored extension, other file name extensions, name for people with its article] */
    private const array CATALOGUE = [
        'jpeg' => ['image/jpeg', MediaKind::Inline, 'jpg', ['jpeg'], 'a JPEG'],
        'png' => ['image/png', MediaKind::Inline, 'png', [], 'a PNG'],
        'webp' => ['image/webp', MediaKind::Inline, 'webp', [], 'a WebP'],
        'gif' => ['image/gif', MediaKind::Inline, 'gif', [], 'a GIF'],
        'pdf' => ['application/pdf', MediaKind::Attachment, 'pdf', [], 'a PDF'],
        'zip' => ['application/zip', MediaKind::Attachment, 'zip', [], 'a ZIP archive'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', MediaKind::Attachment, 'docx', [], 'a Word document (DOCX)'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', MediaKind::Attachment, 'xlsx', [], 'an Excel workbook (XLSX)'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', MediaKind::Attachment, 'pptx', [], 'a PowerPoint presentation (PPTX)'],
        'odt' => ['application/vnd.oasis.opendocument.text', MediaKind::Attachment, 'odt', [], 'an OpenDocument text (ODT)'],
        'ods' => ['application/vnd.oasis.opendocument.spreadsheet', MediaKind::Attachment, 'ods', [], 'an OpenDocument spreadsheet (ODS)'],
        'csv' => ['text/csv', MediaKind::Attachment, 'csv', [], 'a CSV file'],
        'txt' => ['text/plain', MediaKind::Attachment, 'txt', [], 'a text file'],
        'mp4' => ['video/mp4', MediaKind::Attachment, 'mp4', ['m4v'], 'an MP4 video'],
    ];

    /** @var array<string, array{string, MediaKind, string, list<string>, string}> the accepted part of the catalogue */
    private readonly array $types;

    /**
     * @param list<string> $names catalogue names, already checked by Config
     * @param list<string> $downloads media.download_extensions: unchecked files, offered by file name only
     */
    public function __construct(array $names, private readonly array $downloads = [])
    {
        $this->types = array_intersect_key(self::CATALOGUE, array_flip($names));
    }

    /** @return list<string> */
    public static function catalogueNames(): array
    {
        return array_keys(self::CATALOGUE);
    }

    /** @return list<string> */
    public static function catalogueExtensions(): array
    {
        static $extensions = null;
        return $extensions ??= array_map('strval', array_keys((new self(self::catalogueNames()))->fileExtensions()));
    }

    /** The extension a file of this type is stored with, for any type in the catalogue; null for any other type. */
    public static function extensionOf(string $mime): ?string
    {
        return self::row($mime)[2] ?? null;
    }

    public static function kindOf(string $mime): ?MediaKind
    {
        return self::row($mime)[1] ?? null;
    }

    /**
     * The Content-Type a stored file is served with, by its file name extension, as public_html/media/.htaccess
     * serves it: text types in UTF-8, anything outside the catalogue as application/octet-stream.
     */
    public static function contentTypeOfFile(string $name): string
    {
        $mime = self::rowOfFile($name)[0] ?? 'application/octet-stream';
        return str_starts_with($mime, 'text/') ? "$mime; charset=utf-8" : $mime;
    }

    /** Whether a stored file is shown in pages (MediaKind::Inline) rather than downloaded. */
    public static function isInlineFile(string $name): bool
    {
        return (self::rowOfFile($name)[1] ?? null) === MediaKind::Inline;
    }

    /** @return list<string> the accepted types' config names, in catalogue order */
    public function names(): array
    {
        return array_keys($this->types);
    }

    /** @return list<string> */
    public function mimes(): array
    {
        return array_values(array_map(static fn (array $t): string => $t[0], $this->types));
    }

    public function accepts(string $mime): bool
    {
        return in_array($mime, $this->mimes(), true);
    }

    /**
     * Every file name extension of an accepted type, for a browser that cannot tell a file's type.
     * @return array<string, string> extension => type
     */
    public function fileExtensions(): array
    {
        $out = [];
        foreach ($this->types as [$mime, , $ext, $aliases]) {
            foreach ([$ext, ...$aliases] as $e) {
                $out[$e] = $mime;
            }
        }
        foreach ($this->downloads as $e) {
            $out[$e] = 'application/octet-stream';
        }
        return $out;
    }

    /**
     * The upload input's accept attribute: inline types by type, attachments by file name extension, because
     * browsers report different types for the same CSV or ZIP (application/vnd.ms-excel, x-zip-compressed).
     */
    public function accept(): string
    {
        $out = [];
        foreach ($this->types as [$mime, $kind, $ext, $aliases]) {
            array_push($out, ...($kind === MediaKind::Inline ? [$mime] : array_map(static fn (string $e): string => ".$e", [$ext, ...$aliases])));
        }
        array_push($out, ...array_map(static fn (string $e): string => ".$e", $this->downloads));
        return implode(',', $out);
    }

    /** "a JPEG, PNG, WebP or GIF image, or a PDF"; plural: "JPEG, PNG, WebP or GIF images, or a PDF". */
    public function describe(bool $plural = false): string
    {
        $inline = [];
        $others = [];
        foreach ($this->types as [, $kind, , , $name]) {
            if ($kind === MediaKind::Inline) {
                $inline[] = substr($name, strpos($name, ' ') + 1);
            } else {
                $others[] = $name;
            }
        }
        $parts = [];
        if ($inline !== []) {
            $parts[] = ($plural ? '' : 'a ') . self::orList($inline) . ($plural ? ' images' : ' image');
        }
        array_push($parts, ...$others);
        if ($this->downloads !== []) {
            $parts[] = 'a file ending in ' . self::orList(array_map(static fn (string $e): string => ".$e", $this->downloads));
        }
        return count($parts) > 1 ? implode(', ', array_slice($parts, 0, -1)) . ', or ' . end($parts) : $parts[0];
    }

    /** @return array{string, MediaKind, string, list<string>, string}|null */
    private static function row(string $mime): ?array
    {
        foreach (self::CATALOGUE as $t) {
            if ($t[0] === $mime) {
                return $t;
            }
        }
        return null;
    }

    /** @return array{string, MediaKind, string, list<string>, string}|null the catalogue row of the name's extension */
    private static function rowOfFile(string $name): ?array
    {
        $dot = strrpos($name, '.');
        $ext = $dot === false ? '' : strtolower(substr($name, $dot + 1));
        foreach (self::CATALOGUE as $t) {
            if ($ext === $t[2] || in_array($ext, $t[3], true)) {
                return $t;
            }
        }
        return null;
    }

    /** @param non-empty-list<string> $names "A, B or C" */
    public static function orList(array $names): string
    {
        $last = array_pop($names);
        return $names === [] ? $last : implode(', ', $names) . ' or ' . $last;
    }
}
