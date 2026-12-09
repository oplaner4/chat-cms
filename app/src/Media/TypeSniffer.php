<?php

declare(strict_types=1);

namespace ChatCms\Media;

/**
 * Decides a file's type from its content: finfo, refined where finfo cannot tell. Office files written by
 * programs other than Office look like any ZIP to finfo, so the ZIP's entries decide; CSV and plain text look
 * the same, so the name the file came with chooses between those two (both harmless text). The name never makes
 * a file any other type.
 */
final class TypeSniffer
{
    /** The type of the file => the type its [Content_Types].xml gives the main part. */
    private const array OOXML = [
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml',
    ];

    /** [Content_Types].xml is a few kB; more is not an Office file we read. */
    private const int MAX_CONTENT_TYPES = 1_000_000;

    /** finfo knows OpenDocument by its first entry only, so the rest of the archive is checked here. */
    private const array ODF = ['application/vnd.oasis.opendocument.text', 'application/vnd.oasis.opendocument.spreadsheet'];

    /** Apple's M4V brand is an MP4 container. */
    private const array SAME_AS = ['video/x-m4v' => 'video/mp4'];

    /** The catalogue type of the content, or null when it is none of them (or a ZIP that cannot be read). */
    public static function detect(string $bytes, ?string $fileName): ?string
    {
        $mime = self::finfo($bytes);
        $mime = self::SAME_AS[$mime] ?? $mime;
        if (self::looksLikeZip($mime) || ($mime === 'application/octet-stream' && str_starts_with($bytes, "PK\x03\x04"))) {
            return self::zipType($bytes);
        }
        if (in_array($mime, self::ODF, true)) {
            return ZipEntries::names($bytes) === null ? null : $mime;
        }
        if ($mime === 'text/plain' || $mime === 'text/csv') {
            return preg_match('/\.csv$/iD', (string) $fileName) === 1 ? 'text/csv' : 'text/plain';
        }
        return $mime !== null && MediaTypes::extensionOf($mime) !== null ? $mime : null;
    }

    /** finfo's own answer: application/zip, or one of the Office types it does recognise. */
    public static function looksLikeZip(?string $mime): bool
    {
        return $mime === 'application/zip' || isset(self::OOXML[(string) $mime]);
    }

    /** Any finfo answer for a ZIP-based type: a file that says so but whose archive cannot be read is damaged. */
    public static function zipBased(?string $mime): bool
    {
        return self::looksLikeZip($mime) || in_array($mime, self::ODF, true);
    }

    public static function finfo(string $bytes): ?string
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        return is_string($mime) ? $mime : null;
    }

    /**
     * An Office package is DOCX, XLSX or PPTX only when its [Content_Types].xml gives the main part exactly that
     * type: macro-enabled files (.xlsm) and templates (.dotx) have the same parts under other types, and Office
     * refuses to open them under the plain extension, so they are none of ours (null). Any other ZIP is a ZIP.
     */
    private static function zipType(string $bytes): ?string
    {
        $names = ZipEntries::names($bytes);
        if ($names === null || !in_array('[Content_Types].xml', $names, true)) {
            return $names === null ? null : 'application/zip';
        }
        $types = ZipEntries::read($bytes, '[Content_Types].xml', self::MAX_CONTENT_TYPES);
        if ($types === null) {
            return null;
        }
        foreach (self::OOXML as $type => $main) {
            if (str_contains($types, 'ContentType="' . $main . '"')) {
                return $type;
            }
        }
        return preg_match('/officedocument|ms-(word|excel|powerpoint)/i', $types) === 1 ? null : 'application/zip';
    }
}
