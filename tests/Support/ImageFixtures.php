<?php

declare(strict_types=1);

namespace ChatCms\Tests\Support;

use Intervention\Gif\Builder as GifBuilder;

/** Test images built with GD at test time; no binary fixtures in git. Left half red, right half blue. */
final class ImageFixtures
{
    public static function jpeg(int $w, int $h): string
    {
        return self::capture(static fn ($s) => imagejpeg(self::canvas($w, $h), $s, 90));
    }

    public static function png(int $w, int $h, bool $alpha = false): string
    {
        $im = self::canvas($w, $h);
        if ($alpha) {
            imagealphablending($im, false);
            imagesavealpha($im, true);
            imagefilledrectangle($im, 0, 0, $w - 1, intdiv($h, 2) - 1, imagecolorallocatealpha($im, 0, 0, 0, 127));
        }
        return self::capture(static fn ($s) => imagepng($im, $s));
    }

    public static function webp(int $w, int $h): string
    {
        return self::capture(static fn ($s) => imagewebp(self::canvas($w, $h), $s, 90));
    }

    /** Extended (VP8X) WebP: GD's simple WebP wrapped with an EXIF chunk carrying Orientation. */
    public static function webpWithExif(int $w, int $h, int $orientation = 6): string
    {
        $simple = self::webp($w, $h);
        $image = substr($simple, 12);                                // the VP8 chunk, as GD wrote it
        $tiff = self::tiffOrientation($orientation);
        $exif = 'EXIF' . pack('V', strlen($tiff)) . $tiff . (strlen($tiff) % 2 ? "\x00" : '');
        $vp8x = 'VP8X' . pack('V', 10) . "\x08\x00\x00\x00"            // flags: EXIF present
            . substr(pack('V', $w - 1), 0, 3) . substr(pack('V', $h - 1), 0, 3);
        $body = 'WEBP' . $vp8x . $image . $exif;
        return 'RIFF' . pack('V', strlen($body)) . $body;
    }

    /** Animated (VP8X + ANIM + ANMF) WebP whose frames are GD's simple WebP image data. */
    public static function animatedWebp(int $w, int $h, int $frames = 2): string
    {
        $frame = substr(self::webp($w, $h), 12);                     // the VP8 chunk, as GD wrote it
        $u24 = static fn (int $n): string => substr(pack('V', $n), 0, 3);
        $chunks = 'VP8X' . pack('V', 10) . "\x02\x00\x00\x00" . $u24($w - 1) . $u24($h - 1)  // flags: animation
            . 'ANIM' . pack('V', 6) . "\x00\x00\x00\x00" . pack('v', 0);                  // background, loop forever
        for ($i = 0; $i < $frames; $i++) {
            $anmf = $u24(0) . $u24(0) . $u24($w - 1) . $u24($h - 1) . $u24(100) . "\x00" . $frame;
            $chunks .= 'ANMF' . pack('V', strlen($anmf)) . $anmf . (strlen($anmf) % 2 ? "\x00" : '');
        }
        $body = 'WEBP' . $chunks;
        return 'RIFF' . pack('V', strlen($body)) . $body;
    }

    public static function gif(int $w, int $h): string
    {
        return self::capture(static fn ($s) => imagegif(self::canvas($w, $h), $s));
    }

    public static function animatedGif(int $w, int $h, int $frames = 2): string
    {
        $b = GifBuilder::canvas($w, $h);
        for ($i = 0; $i < $frames; $i++) {
            $im = imagecreatetruecolor($w, $h);
            imagefill($im, 0, 0, imagecolorallocate($im, ($i * 80) % 256, 128, 255 - ($i * 80) % 256));
            $b->addFrame(self::capture(static fn ($s) => imagegif($im, $s)), 0.1);
        }
        return $b->setLoops(0)->encode();
    }

    /** JPEG with an APP1 Exif segment (big-endian TIFF, one IFD0 entry 0x0112 SHORT) right after SOI. */
    public static function jpegWithOrientation(int $w, int $h, int $orientation): string
    {
        $payload = "Exif\x00\x00" . self::tiffOrientation($orientation);
        $app1 = "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload;
        $jpeg = self::jpeg($w, $h);
        return substr($jpeg, 0, 2) . $app1 . substr($jpeg, 2);
    }

    /** Valid PNG signature and IHDR with these dimensions, truncated right after it. */
    public static function pngHeaderClaiming(int $w, int $h): string
    {
        $ihdr = 'IHDR' . pack('NN', $w, $h) . "\x08\x06\x00\x00\x00";
        return "\x89PNG\r\n\x1a\n" . pack('N', 13) . $ihdr . pack('N', crc32($ihdr));
    }

    public static function pdf(): string
    {
        return "%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n"
            . "2 0 obj\n<< /Type /Pages /Kids [] /Count 0 >>\nendobj\n"
            . "trailer\n<< /Root 1 0 R >>\n%%EOF\n";
    }

    /** Big-endian TIFF with one IFD0 entry: 0x0112 Orientation, SHORT. */
    private static function tiffOrientation(int $orientation): string
    {
        return "MM\x00\x2A" . pack('N', 8)                            // header, IFD0 at offset 8
            . pack('n', 1)                                              // one entry
            . pack('nnN', 0x0112, 3, 1) . pack('n', $orientation) . "\x00\x00"
            . pack('N', 0);                                             // no next IFD
    }

    private static function canvas(int $w, int $h): \GdImage
    {
        $im = imagecreatetruecolor($w, $h);
        imagefilledrectangle($im, 0, 0, max(0, intdiv($w, 2) - 1), $h - 1, imagecolorallocate($im, 255, 0, 0));
        imagefilledrectangle($im, intdiv($w, 2), 0, $w - 1, $h - 1, imagecolorallocate($im, 0, 0, 255));
        return $im;
    }

    /** @param \Closure(resource): bool $write */
    private static function capture(\Closure $write): string
    {
        $s = fopen('php://memory', 'w+b');
        $write($s);
        rewind($s);
        $out = (string) stream_get_contents($s);
        fclose($s);
        return $out;
    }
}
