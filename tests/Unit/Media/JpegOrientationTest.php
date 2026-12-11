<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Media;

use ChatCms\Media\JpegOrientation;
use ChatCms\Tests\Support\ImageFixtures;
use PHPUnit\Framework\TestCase;

final class JpegOrientationTest extends TestCase
{
    /** A JPEG with this APP1 payload right after SOI. */
    private static function withApp1(string $payload, string $before = ''): string
    {
        $jpeg = ImageFixtures::jpeg(8, 8);
        return "\xFF\xD8" . $before . "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload . substr($jpeg, 2);
    }

    /** Little-endian TIFF, IFD0 with an unrelated tag first and then Orientation. */
    private static function intelTiff(int $orientation, int $type = 3): string
    {
        return "II\x2A\x00" . pack('V', 8)
            . pack('v', 2)
            . pack('vvV', 0x010F, 2, 4) . 'Cam' . "\x00"       // Make, ASCII
            . pack('vvV', 0x0112, $type, 1) . pack('v', $orientation) . "\x00\x00"
            . pack('V', 0);
    }

    public function test_reads_big_endian_orientation(): void
    {
        foreach (range(1, 8) as $o) {
            self::assertSame($o, JpegOrientation::read(ImageFixtures::jpegWithOrientation(8, 8, $o)));
        }
    }

    public function test_reads_little_endian_orientation_after_other_segments(): void
    {
        $xmp = "\xFF\xE1" . pack('n', 2 + 29) . 'http://ns.adobe.com/xap/1.0/' . "\x00";
        $app0 = "\xFF\xE0" . pack('n', 16) . "JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00";
        self::assertSame(6, JpegOrientation::read(self::withApp1("Exif\x00\x00" . self::intelTiff(6), $app0 . $xmp)));
    }

    public function test_anything_else_is_orientation_1(): void
    {
        self::assertSame(1, JpegOrientation::read(ImageFixtures::jpeg(8, 8)), 'no EXIF');
        self::assertSame(1, JpegOrientation::read(ImageFixtures::png(8, 8)), 'not a JPEG');
        self::assertSame(1, JpegOrientation::read(''));
        self::assertSame(1, JpegOrientation::read(self::withApp1("Exif\x00\x00" . self::intelTiff(9))), 'out of range');
        self::assertSame(1, JpegOrientation::read(self::withApp1("Exif\x00\x00" . self::intelTiff(6, 4))), 'not a SHORT');
        self::assertSame(1, JpegOrientation::read(self::withApp1("Exif\x00\x00XX\x2A\x00")), 'no byte order');
        self::assertSame(1, JpegOrientation::read(self::withApp1("Exif\x00\x00II\x2A\x00" . pack('V', 4000))), 'IFD past the end');
        $cut = ImageFixtures::jpegWithOrientation(8, 8, 6);
        self::assertSame(1, JpegOrientation::read(substr($cut, 0, 20)), 'cut short');
    }
}
