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
    private const array OOXML = [
        'word/document.xml' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xl/workbook.xml' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'ppt/presentation.xml' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    ];

    /** The catalogue type of the content, or null when it is none of them (or a ZIP that cannot be read). */
    public static function detect(string $bytes, ?string $fileName): ?string
    {
        $mime = self::finfo($bytes);
        if (self::looksLikeZip($mime)) {
            return self::zipType($bytes);
        }
        if ($mime === 'text/plain' || $mime === 'text/csv') {
            return preg_match('/\.csv$/iD', (string) $fileName) === 1 ? 'text/csv' : 'text/plain';
        }
        return $mime !== null && MediaTypes::extensionOf($mime) !== null ? $mime : null;
    }

    /** finfo's own answer: application/zip, or one of the Office types it does recognise. */
    public static function looksLikeZip(?string $mime): bool
    {
        return $mime === 'application/zip' || in_array($mime, self::OOXML, true);
    }

    public static function finfo(string $bytes): ?string
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        return is_string($mime) ? $mime : null;
    }

    private static function zipType(string $bytes): ?string
    {
        $names = ZipEntries::names($bytes);
        if ($names === null) {
            return null;
        }
        if (in_array('[Content_Types].xml', $names, true)) {
            foreach (self::OOXML as $part => $type) {
                if (in_array($part, $names, true)) {
                    return $type;
                }
            }
        }
        return 'application/zip';
    }
}
