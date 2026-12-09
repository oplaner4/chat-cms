<?php

declare(strict_types=1);

namespace ChatCms\Tests\Support;

use PHPUnit\Framework\SkippedWithMessageException;

/** Attachment files built at test time (ZIP-based ones with ZipArchive); no binary fixtures in git. */
final class FileFixtures
{
    /** [Content_Types].xml naming the main part's type, as every OOXML package does. */
    public static function contentTypes(string $part, string $type): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/' . $part . '" ContentType="' . $type . '"/></Types>';
    }

    /** @param array<string, string> $entries name => contents, in this order */
    public static function zipOf(array $entries, bool $stored = false, ?string $comment = null): string
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new SkippedWithMessageException('the zip extension is needed to build ZIP fixtures');
        }
        $path = (string) tempnam(sys_get_temp_dir(), 'zip');
        $z = new \ZipArchive();
        $z->open($path, \ZipArchive::OVERWRITE);
        foreach ($entries as $name => $contents) {
            $z->addFromString($name, $contents);
            if ($stored) {
                $z->setCompressionName($name, \ZipArchive::CM_STORE);
            }
        }
        if ($comment !== null) {
            $z->setArchiveComment($comment);
        }
        $z->close();
        $bytes = (string) file_get_contents($path);
        unlink($path);
        return $bytes;
    }

    public static function zip(): string
    {
        return self::zipOf(['readme.txt' => 'hello', 'drawings/a.dxf' => '0']);
    }

    /** [Content_Types].xml last, as some generators write it, so finfo reports application/zip. */
    public static function docx(): string
    {
        return self::zipOf(['_rels/.rels' => '<x/>', 'word/document.xml' => '<x/>', '[Content_Types].xml' => self::contentTypes('word/document.xml', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml')]);
    }

    public static function xlsx(): string
    {
        return self::zipOf(['_rels/.rels' => '<x/>', 'xl/workbook.xml' => '<x/>', '[Content_Types].xml' => self::contentTypes('xl/workbook.xml', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml')]);
    }

    public static function pptx(): string
    {
        return self::zipOf(['_rels/.rels' => '<x/>', 'ppt/presentation.xml' => '<x/>', '[Content_Types].xml' => self::contentTypes('ppt/presentation.xml', 'application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml')]);
    }

    /** An Excel workbook with macros (.xlsm): the same parts as an XLSX, but another main type and a VBA project. */
    public static function xlsm(): string
    {
        return self::zipOf(['[Content_Types].xml' => self::contentTypes('xl/workbook.xml', 'application/vnd.ms-excel.sheet.macroEnabled.main+xml'), '_rels/.rels' => '<x/>', 'xl/workbook.xml' => '<x/>', 'xl/vbaProject.bin' => 'VBA']);
    }

    /** A Word template (.dotx). */
    public static function dotx(): string
    {
        return self::zipOf(['_rels/.rels' => '<x/>', 'word/document.xml' => '<x/>', '[Content_Types].xml' => self::contentTypes('word/document.xml', 'application/vnd.openxmlformats-officedocument.wordprocessingml.template.main+xml')]);
    }

    /** [Content_Types].xml first, then parts finfo does not look for: finfo says application/octet-stream. */
    public static function xlsxDocPropsFirst(): string
    {
        return self::zipOf(['[Content_Types].xml' => self::contentTypes('xl/workbook.xml', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml'), 'docProps/core.xml' => '<x/>', '_rels/.rels' => '<x/>', 'xl/workbook.xml' => '<x/>']);
    }

    /** The mimetype entry first and stored, as OpenDocument requires. */
    public static function odt(): string
    {
        return self::zipOf(['mimetype' => 'application/vnd.oasis.opendocument.text', 'content.xml' => '<x/>'], true);
    }

    public static function ods(): string
    {
        return self::zipOf(['mimetype' => 'application/vnd.oasis.opendocument.spreadsheet', 'content.xml' => '<x/>'], true);
    }

    public static function csv(): string
    {
        return "name,price\nWidget,10\nGadget,12\n";
    }

    public static function txt(): string
    {
        return "Opening hours\nMonday to Friday, 9 to 5.\n";
    }

    public static function mp4(): string
    {
        return "\0\0\0\x18ftypmp42\0\0\0\0mp42isom" . str_repeat("\0", 64);
    }

    /** Apple's M4V brand: finfo says video/x-m4v. */
    public static function m4v(): string
    {
        return "\0\0\0\x18ftypM4V \0\0\0\0M4V mp42isom" . str_repeat("\0", 64);
    }

    public static function quicktime(): string
    {
        return "\0\0\0\x14ftypqt  \0\0\0\0qt  " . str_repeat("\0", 64);
    }

    /**
     * One stored entry, with ZIP64 end records and 0xFFFF / 0xFFFFFFFF in the classic end record, as some
     * streaming writers produce even for small archives.
     */
    public static function zip64(string $name = 'a.txt', string $data = 'hi'): string
    {
        $crc = crc32($data);
        $len = strlen($data);
        $local = "PK\x03\x04" . pack('vvvvvVVVvv', 45, 0, 0, 0, 0, $crc, $len, $len, strlen($name), 0) . $name . $data;
        $central = "PK\x01\x02" . pack('vvvvvvVVVvvvvvVV', 45, 45, 0, 0, 0, 0, $crc, $len, $len, strlen($name), 0, 0, 0, 0, 0, 0) . $name;
        $cdOffset = strlen($local);
        $cdSize = strlen($central);
        $eocd64Offset = $cdOffset + $cdSize;
        $eocd64 = "PK\x06\x06" . pack('PvvVVPPPP', 44, 45, 45, 0, 0, 1, 1, $cdSize, $cdOffset);
        $locator = "PK\x06\x07" . pack('VPV', 0, $eocd64Offset, 1);
        $eocd = "PK\x05\x06" . pack('vvvvVVv', 0xFFFF, 0xFFFF, 0xFFFF, 0xFFFF, 0xFFFFFFFF, 0xFFFFFFFF, 0);
        return $local . $central . $eocd64 . $locator . $eocd;
    }
}
