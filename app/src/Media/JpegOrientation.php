<?php

declare(strict_types=1);

namespace ChatCms\Media;

/**
 * The camera orientation of a JPEG (EXIF tag 0x0112 in IFD0), read from the file's own APP1 segment, so the
 * exif extension is not needed. Anything missing, damaged or out of range is orientation 1 (as stored).
 */
final class JpegOrientation
{
    private const int TAG = 0x0112;
    private const int TYPE_SHORT = 3;

    public static function read(string $bytes): int
    {
        $len = strlen($bytes);
        if (!str_starts_with($bytes, "\xFF\xD8")) {
            return 1;
        }
        $pos = 2;
        while ($pos + 4 <= $len) {
            if ($bytes[$pos] !== "\xFF") {
                return 1;
            }
            $marker = ord($bytes[$pos + 1]);
            if ($marker === 0xFF) {   // fill byte
                $pos++;
                continue;
            }
            if ($marker === 0xDA || $marker === 0xD9) {   // image data or end: no metadata after this
                return 1;
            }
            if ($marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD8)) {   // markers without a length
                $pos += 2;
                continue;
            }
            $size = (int) unpack('n', $bytes, $pos + 2)[1];
            if ($size < 2 || $pos + 2 + $size > $len) {
                return 1;
            }
            if ($marker === 0xE1 && substr($bytes, $pos + 4, 6) === "Exif\x00\x00") {
                $found = self::fromTiff(substr($bytes, $pos + 10, $size - 8));
                if ($found !== null) {
                    return $found;
                }
            }
            $pos += 2 + $size;
        }
        return 1;
    }

    /** The orientation in IFD0 of this TIFF block; null when the block has none. */
    private static function fromTiff(string $tiff): ?int
    {
        $len = strlen($tiff);
        [$short, $long] = match (substr($tiff, 0, 2)) {
            'II' => ['v', 'V'],
            'MM' => ['n', 'N'],
            default => [null, null],
        };
        if ($short === null || $long === null || $len < 8 || unpack($short, $tiff, 2)[1] !== 42) {
            return null;
        }
        $ifd = (int) unpack($long, $tiff, 4)[1];
        if ($ifd < 8 || $ifd + 2 > $len) {
            return null;
        }
        $count = (int) unpack($short, $tiff, $ifd)[1];
        for ($i = 0, $at = $ifd + 2; $i < $count && $at + 12 <= $len; $i++, $at += 12) {
            if (unpack($short, $tiff, $at)[1] !== self::TAG) {
                continue;
            }
            $type = unpack($short, $tiff, $at + 2)[1];
            $value = (int) unpack($short, $tiff, $at + 8)[1];
            return $type === self::TYPE_SHORT && $value >= 1 && $value <= 8 ? $value : 1;
        }
        return null;
    }
}
