<?php

declare(strict_types=1);

namespace ChatCms\Media;

use ChatCms\Error\MediaRejected;
use Intervention\Gif\Decoder as GifDecoder;
use Intervention\Gif\Exceptions\GifException;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\Exceptions\ImageException;
use Intervention\Image\Format;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageInterface;

/**
 * Turns untrusted uploaded bytes into safe files in a staging folder: the type is decided by
 * content only, images are re-encoded with GD (except animated GIFs), PDFs are stored as-is.
 */
final class MediaProcessor
{
    /** finfo type => extension; nothing else is accepted (SVG never). */
    private const TYPES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        'application/pdf' => 'pdf',
    ];

    private const QUALITY_ORIGINAL = 88;
    private const QUALITY_VARIANT = 82;

    public function __construct(private readonly MediaLimits $limits)
    {
    }

    /**
     * Writes original.<ext> and the variants into $stagingDir (must exist, empty).
     *
     * @throws MediaRejected
     */
    public function process(string $bytes, string $stagingDir): ProcessedMedia
    {
        $size = strlen($bytes);
        if ($size === 0) {
            throw new MediaRejected('empty', 'The file is empty.');
        }
        $max = $this->limits->maxBytes();
        if ($size > $max) {
            throw new MediaRejected('too_large', sprintf('This file is %s; the limit is %s. Please upload a smaller file.', self::humanBytes($size), self::humanBytes($max)));
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (!is_string($mime) || !isset(self::TYPES[$mime])) {
            throw new MediaRejected('unsupported_type', 'This type of file is not accepted. Please upload a JPEG, PNG, WebP or GIF image, or a PDF.');
        }
        $ext = self::TYPES[$mime];
        $sha256 = hash('sha256', $bytes);

        if ($mime === 'application/pdf') {
            $this->write("$stagingDir/original.pdf", $bytes);
            return new ProcessedMedia($mime, $ext, null, null, $sha256, $size, [], []);
        }

        $info = @getimagesizefromstring($bytes);
        if ($info === false || ($info[0] ?? 0) < 1 || ($info[1] ?? 0) < 1) {
            throw self::corrupt();
        }
        if (($info['mime'] ?? '') !== $mime) {
            throw new MediaRejected('type_mismatch', 'The contents of this file do not match its image type, so it was not accepted.');
        }
        [$w, $h] = [(int) $info[0], (int) $info[1]];
        $this->checkPixels($w, $h);

        if ($mime === 'image/gif' && $this->isAnimatedGif($bytes)) {
            // stored as-is (re-encoding animations with GD is lossy and slow); the first frame must decode
            $first = @imagecreatefromstring($bytes);
            if ($first === false) {
                throw self::corrupt();
            }
            unset($first);
            $this->write("$stagingDir/original.gif", $bytes);
            return new ProcessedMedia($mime, $ext, $w, $h, $sha256, $size, [], []);
        }

        return $this->reencode($bytes, $mime, $ext, $sha256, $stagingDir);
    }

    private function reencode(string $bytes, string $mime, string $ext, string $sha256, string $stagingDir): ProcessedMedia
    {
        $exif = $this->limits->exif();
        $manager = new ImageManager(new Driver(), autoOrientation: $exif, decodeAnimation: false, strip: true);
        try {
            $image = $manager->decodeBinary($bytes);
        } catch (ImageException) {
            throw self::corrupt();
        }

        $written = [];
        try {
            $original = $this->encode($image, $mime, self::QUALITY_ORIGINAL);
            $written[] = $file = "$stagingDir/original.$ext";
            $this->write($file, $original);

            $variantMime = $this->limits->webp() ? 'image/webp' : ($mime === 'image/gif' ? 'image/png' : $mime);
            $variantExt = self::TYPES[$variantMime];
            $variants = [];
            foreach ($this->limits->variantWidths() as $vw) {
                if ($vw >= $image->width()) {
                    continue;
                }
                $name = "w$vw.$variantExt";
                $written[] = "$stagingDir/$name";
                $this->write("$stagingDir/$name", $this->encode((clone $image)->scaleDown(width: $vw), $variantMime, self::QUALITY_VARIANT));
                $variants[$vw] = $name;
            }
        } catch (\Throwable $e) {
            foreach ($written as $f) {
                @unlink($f);
            }
            throw $e;
        }

        // Warn when an orientation tag may exist that was not applied: JPEG without the exif
        // extension, and WebP carrying EXIF (Intervention reads orientation only for JPEG/TIFF,
        // and the GD re-encode drops the tag).
        $unchecked = ($mime === 'image/jpeg' && !$exif) || ($mime === 'image/webp' && self::webpHasExif($bytes));
        $warnings = $unchecked ? ['orientation_not_checked'] : [];

        return new ProcessedMedia($mime, $ext, $image->width(), $image->height(), $sha256, strlen($original), $variants, $warnings);
    }

    private function encode(ImageInterface $image, string $mime, int $quality): string
    {
        $encoded = match ($mime) {
            'image/jpeg' => $image->encodeUsingFormat(Format::JPEG, quality: $quality, strip: true),
            'image/webp' => $image->encodeUsingFormat(Format::WEBP, quality: $quality, strip: true),
            'image/png' => $image->encodeUsingFormat(Format::PNG, strip: true),
            'image/gif' => $image->encodeUsingFormat(Format::GIF),
        };
        return $encoded->toString();
    }

    private function checkPixels(int $w, int $h): void
    {
        $max = $this->limits->maxPixels();
        if ($max === 0) {
            throw new MediaRejected('too_many_pixels', 'The server does not have enough memory to process images. Please ask the site administrator to raise the PHP memory_limit.');
        }
        if ($w * $h > $max) {
            throw new MediaRejected('too_many_pixels', sprintf(
                'This image is %d × %d pixels; the limit is %s megapixels. Please upload a smaller image.',
                $w,
                $h,
                self::megapixels($max),
            ));
        }
    }

    /** More than one image descriptor; a GIF whose structure cannot be parsed is rejected. */
    private function isAnimatedGif(string $bytes): bool
    {
        try {
            return GifDecoder::decode($bytes)->isAnimated();
        } catch (GifException) {
            throw self::corrupt();
        }
    }

    private function write(string $file, string $data): void
    {
        if (file_put_contents($file, $data) !== strlen($data)) {
            throw new \RuntimeException('Could not write a staged media file');
        }
    }

    private static function corrupt(): MediaRejected
    {
        return new MediaRejected('corrupt', 'The image could not be read; it may be damaged or incomplete.');
    }

    /** Rounded down to one decimal, so the stated limit is never above the real one. */
    private static function megapixels(int $pixels): string
    {
        $tenths = intdiv($pixels, 100_000);
        return $tenths % 10 === 0 ? (string) intdiv($tenths, 10) : intdiv($tenths, 10) . '.' . ($tenths % 10);
    }

    /** Walks the RIFF chunks of a WebP file looking for an EXIF chunk. */
    private static function webpHasExif(string $bytes): bool
    {
        $len = strlen($bytes);
        for ($pos = 12; $pos + 8 <= $len;) {
            if (substr($bytes, $pos, 4) === 'EXIF') {
                return true;
            }
            $size = unpack('V', substr($bytes, $pos + 4, 4))[1];
            $pos += 8 + $size + ($size % 2);
        }
        return false;
    }

    private static function humanBytes(int $n): string
    {
        if ($n >= 1_000_000) {
            return rtrim(rtrim(number_format($n / 1_000_000, 1, '.', ''), '0'), '.') . ' MB';
        }
        if ($n >= 10_000) {
            return rtrim(rtrim(number_format($n / 1_000, 1, '.', ''), '0'), '.') . ' kB';
        }
        return "$n bytes";
    }
}
