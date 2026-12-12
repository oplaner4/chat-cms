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

    /**
     * The head of a file finfo looks at. libmagic itself reads no more than its bytes_max (1 MiB in older
     * releases, 7 MiB in newer ones), so a head of 7 MiB gives the same answer as the whole file on every PHP
     * version, without reading the whole file.
     */
    public const int FINFO_BYTES = 7 * 1_048_576;

    /** Bytes read to tell CSV from text. */
    private const int CSV_SAMPLE_BYTES = 1_048_576;

    /** Lines read to tell CSV from text. */
    private const int CSV_SAMPLE_LINES = 50;

    /** Apple's M4V brand is an MP4 container. */
    private const array SAME_AS = ['video/x-m4v' => 'video/mp4'];

    /** The catalogue type of the content, or null when it is none of them (or a ZIP that cannot be read). */
    public static function detect(ByteSource $s, ?string $fileName): ?string
    {
        $mime = self::finfo($s);
        $mime = self::SAME_AS[$mime] ?? $mime;
        if (self::looksLikeZip($mime) || ($mime === 'application/octet-stream' && $s->read(0, 4) === "PK\x03\x04")) {
            return self::zipType($s);
        }
        if (in_array($mime, self::ODF, true)) {
            return ZipEntries::readable($s) ? $mime : null;
        }
        if ($mime === 'text/plain' || $mime === 'text/csv') {
            return self::textType($s, $fileName);
        }
        return $mime !== null && MediaTypes::extensionOf($mime) !== null ? $mime : null;
    }

    /**
     * CSV and plain text look the same inside, so a name ending in .csv makes it CSV and a name with any other
     * extension makes it text. Without a name (or one without an extension) the content decides: CSV when its lines
     * have the same number of commas, semicolons or tabs outside quotes.
     */
    private static function textType(ByteSource $s, ?string $fileName): string
    {
        $base = (string) preg_replace('#^.*[/\\\\]#s', '', (string) $fileName);
        if (preg_match('/\.csv$/iD', $base) === 1) {
            return 'text/csv';
        }
        return !str_contains($base, '.') && self::looksLikeCsv(self::csvSample($s)) ? 'text/csv' : 'text/plain';
    }

    /** The first CSV_SAMPLE_BYTES of the file, without a trailing line cut by that limit. */
    private static function csvSample(ByteSource $s): string
    {
        $sample = $s->read(0, self::CSV_SAMPLE_BYTES);
        if (strlen($sample) === self::CSV_SAMPLE_BYTES && $s->size() > self::CSV_SAMPLE_BYTES) {
            $cut = strrpos($sample, "\n");
            $cut = $cut === false ? strrpos($sample, "\r") : $cut;
            $sample = $cut === false ? '' : substr($sample, 0, $cut + 1);
        }
        return $sample;
    }

    /**
     * At least two lines, all with the same number (one or more) of one delimiter outside quotes. One delimiter a
     * line is enough only from three lines on, so that two lines of prose with a comma each stay text.
     */
    private static function looksLikeCsv(string $bytes): bool
    {
        $lines = array_slice(preg_split('/\r\n|\n|\r/', rtrim($bytes, "\r\n")) ?: [], 0, self::CSV_SAMPLE_LINES);
        $lines = array_map(static fn (string $l): string => (string) preg_replace('/"(?:[^"]|"")*"/', '', $l), $lines);
        if (count($lines) < 2) {
            return false;
        }
        foreach ([',', ';', "\t"] as $d) {
            $counts = array_unique(array_map(static fn (string $l): int => substr_count($l, $d), $lines));
            $n = count($counts) === 1 ? (int) reset($counts) : 0;
            if ($n >= 2 || ($n === 1 && count($lines) >= 3)) {
                return true;
            }
        }
        return false;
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

    public static function finfo(ByteSource $s): ?string
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($s->read(0, self::FINFO_BYTES));
        return is_string($mime) ? $mime : null;
    }

    /**
     * An Office package is DOCX, XLSX or PPTX only when its [Content_Types].xml gives the main part exactly that
     * type: macro-enabled files (.xlsm) and templates (.dotx) have the same parts under other types, and Office
     * refuses to open them under the plain extension, so they are none of ours (null). Any other ZIP is a ZIP.
     */
    private static function zipType(ByteSource $s): ?string
    {
        $has = ZipEntries::contains($s, '[Content_Types].xml');
        if ($has !== true) {
            return $has === null ? null : 'application/zip';
        }
        $types = ZipEntries::read($s, '[Content_Types].xml', self::MAX_CONTENT_TYPES);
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
