<?php

declare(strict_types=1);

namespace ChatCms\Media;

use ChatCms\Error\MediaRejected;
use Intervention\Gif\Decoder as GifDecoder;
use Intervention\Gif\Exceptions\GifException;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\Exceptions\ImageException;
use Intervention\Image\ImageManager;

/** Decodes, turns, scales and encodes images with GD for MediaProcessor, which decides what may be decoded at all. */
final class ImageCodec
{
    /**
     * Truecolor GD image with alpha kept and this EXIF orientation (1–8) applied. Empties $bytes once decoded: the
     * uploaded bytes leave the memory budget before the first encoded file takes their place.
     */
    public static function decode(string &$bytes, int $orientation): \GdImage
    {
        $manager = new ImageManager(new Driver(), autoOrientation: false, decodeAnimation: false, strip: true);
        try {
            $image = $manager->decodeBinary($bytes);
        } catch (ImageException) {
            throw self::corrupt();
        }
        $bytes = '';
        $gd = $image->core()->native();
        unset($image);
        if (!$gd instanceof \GdImage) {
            throw self::corrupt();
        }
        imagealphablending($gd, false);
        imagesavealpha($gd, true);
        imageinterlace($gd, false);
        return self::orient($gd, $orientation);
    }

    /**
     * EXIF orientation 2–8. imagerotate() turns counter-clockwise; exact multiples of 90° take
     * GD's lossless path. Flips are done in place.
     */
    private static function orient(\GdImage $gd, int $orientation): \GdImage
    {
        if (in_array($orientation, [2, 5, 7], true)) {
            imageflip($gd, IMG_FLIP_HORIZONTAL);
        }
        if ($orientation === 4) {
            imageflip($gd, IMG_FLIP_VERTICAL);
        }
        $angle = match ($orientation) {
            3 => 180,
            5, 8 => 90,
            6, 7 => 270,
            default => 0,
        };
        if ($angle === 0) {
            return $gd;
        }
        $rotated = imagerotate($gd, $angle, 0);
        unset($gd);
        if ($rotated === false) {
            throw self::corrupt();
        }
        imagealphablending($rotated, false);
        imagesavealpha($rotated, true);
        return $rotated;
    }

    public static function scaled(\GdImage $src, int $w, int $h): \GdImage
    {
        $out = imagecreatetruecolor($w, $h);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
        imagecopyresampled($out, $src, 0, 0, 0, 0, $w, $h, imagesx($src), imagesy($src));
        return $out;
    }

    /**
     * The encoder writes straight to where the sink points it (a file, or the output buffer); no further copy is held.
     * Returns the written file's size.
     */
    public static function encode(MediaSink $out, string $name, \GdImage $gd, string $mime, int $quality): int
    {
        $size = $out->encode($name, static fn (?string $file): bool => match ($mime) {
            'image/jpeg' => imagejpeg($gd, $file, $quality),
            'image/webp' => imagewebp($gd, $file, $quality),
            'image/png' => imagepng($gd, $file),
            'image/gif' => imagegif($gd, $file),
        });
        if ($size === 0) {
            throw new \RuntimeException('Could not write a staged media file');
        }
        return $size;
    }

    /** More than one image descriptor; a GIF whose structure cannot be parsed is rejected. */
    public static function isAnimatedGif(string $bytes): bool
    {
        try {
            return GifDecoder::decode($bytes)->isAnimated();
        } catch (GifException) {
            throw self::corrupt();
        }
    }

    /** Walks the top-level RIFF chunks of a WebP file looking for a chunk with this FourCC. */
    public static function webpHasChunk(string $bytes, string $fourcc): bool
    {
        $len = strlen($bytes);
        for ($pos = 12; $pos + 8 <= $len;) {
            if (substr($bytes, $pos, 4) === $fourcc) {
                return true;
            }
            $size = unpack('V', substr($bytes, $pos + 4, 4))[1];
            $pos += 8 + $size + ($size % 2);
        }
        return false;
    }

    public static function corrupt(): MediaRejected
    {
        return new MediaRejected('corrupt', 'The image could not be read; it may be damaged or incomplete.');
    }
}
