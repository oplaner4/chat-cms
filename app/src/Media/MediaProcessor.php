<?php

declare(strict_types=1);

namespace ChatCms\Media;

use ChatCms\Error\MediaRejected;
use Intervention\Gif\Decoder as GifDecoder;
use Intervention\Gif\Exceptions\GifException;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\Exceptions\ImageException;
use Intervention\Image\ImageManager;

/**
 * Turns untrusted uploaded bytes into safe files: the type is decided by content only, images are re-encoded with GD
 * (except animated GIFs), PDFs are stored as-is. A file whose name ends in a listed download extension is the
 * exception: it is stored unchanged without any content check. check() decides everything that can refuse without
 * the whole file; finish() writes the files through a MediaSink.
 */
final class MediaProcessor
{
    /** WebP cannot encode (or describe) an image larger than this in either dimension. */
    private const int WEBP_MAX_SIDE = 16383;

    private const int QUALITY_ORIGINAL = 88;
    private const int QUALITY_VARIANT = 82;

    public function __construct(private readonly MediaLimits $limits)
    {
    }

    /**
     * Consumes the received file and writes the original and the variants into $stagingDir (must exist): an image as
     * original.<ext>, an attachment under FileNames::slug($in->name) with its type's extension. The name never decides
     * whether the file is accepted. The incoming file is renamed into its place or deleted, also when processing fails.
     * Only an image is read into memory, and only after the image memory rule passes.
     *
     * @throws MediaRejected
     */
    public function process(IncomingFile $in, string $stagingDir): ProcessedMedia
    {
        $sink = new StagingSink($stagingDir, $in->path);
        try {
            return $this->finish($this->check($in), $sink);
        } catch (\Throwable $e) {
            $sink->discard();
            throw $e;
        } finally {
            if (is_file($in->path)) {
                @unlink($in->path);
            }
        }
    }

    /**
     * Everything that can refuse the upload without reading it whole: its size, a listed download by name, the type
     * from its content and, for an image, the image memory rule (byte cap, pixel size from the header, memory).
     *
     * @throws MediaRejected
     */
    public function check(Upload $in): CheckedUpload
    {
        $size = $in->size();
        if ($size === 0) {
            throw new MediaRejected('empty', 'The file is empty.');
        }
        $max = $this->limits->maxBytes();
        if ($size > $max) {
            throw new MediaRejected('too_large', self::tooLargeMessage($size, $max));
        }
        $listed = $this->limits->downloads()->listedExtensionOf($in->name());
        if ($listed !== null) {
            return new CheckedUpload($in, 'application/octet-stream', $listed, true, false, null, null);
        }

        $mime = $this->detect($in);
        $ext = (string) MediaTypes::extensionOf($mime);
        if (MediaTypes::kindOf($mime) === MediaKind::Attachment) {
            return new CheckedUpload($in, $mime, $ext, false, false, null, null);
        }
        [$w, $h] = $this->checkImage($in, $mime);
        return new CheckedUpload($in, $mime, $ext, false, true, $w, $h);
    }

    /**
     * Writes the checked upload through $out: a listed download, an attachment and an animated GIF are kept as they
     * came; any other image is read once, decoded and written as original.<ext> and its variants.
     *
     * @throws MediaRejected
     */
    public function finish(CheckedUpload $c, MediaSink $out): ProcessedMedia
    {
        $in = $c->in;
        if (!$c->image) {
            $file = FileNames::slug($in->name()) . ".$c->ext";
            $out->keep($file);
            return new ProcessedMedia($c->mime, $c->ext, $file, null, null, $in->sha256(), $in->md5(), $in->size(), [], [], $c->private);
        }
        return $this->finishImage($c, $out);
    }

    public static function tooLargeMessage(int $size, int $max): string
    {
        return sprintf('This file is %s; the limit is %s. Please upload a smaller file.', self::humanBytes($size), self::humanBytes($max));
    }

    /**
     * The image memory rule, from the size and the header only.
     * @return array{int,int} width and height
     * @throws MediaRejected
     */
    private function checkImage(Upload $in, string $mime): array
    {
        $size = $in->size();
        $cap = $this->limits->imageByteCap();
        if ($size > $cap) {
            throw new MediaRejected('too_large', sprintf('This image file is %s; images can be at most %s.', self::humanBytes($size), self::humanBytes($cap)));
        }
        [$w, $h] = $this->readHeader($in, $mime);
        $this->checkPixels($w, $h);
        if ($mime === 'image/webp' && max($w, $h) > self::WEBP_MAX_SIDE) {
            // the original is re-encoded as WebP, which GD cannot do at this size
            throw new MediaRejected('too_many_pixels', sprintf('This image is %d × %d pixels; WebP images can be at most %d pixels on a side. Please upload a smaller image.', $w, $h, self::WEBP_MAX_SIDE));
        }
        if (!$this->limits->imageFits($size, $w * $h)) {
            throw new MediaRejected('too_large', sprintf('This image needs more memory than the server allows; the largest image file that fits is about %s.', self::humanBytes($this->limits->largestImageFile($w * $h))));
        }
        return [$w, $h];
    }

    /** @throws MediaRejected */
    private function finishImage(CheckedUpload $c, MediaSink $out): ProcessedMedia
    {
        $in = $c->in;
        $bytes = $in->bytes();
        if (strlen($bytes) !== $in->size()) {
            throw new \RuntimeException('Could not read the received file');
        }
        if ($c->mime === 'image/webp' && self::webpHasChunk($bytes, 'ANIM')) {
            throw new MediaRejected('unsupported_type', 'Animated WebP is not supported; upload a GIF or a still image.');
        }
        if ($c->mime === 'image/gif' && $this->isAnimatedGif($bytes)) {
            // stored as-is (re-encoding animations with GD is lossy and slow); the first frame must decode
            $first = @imagecreatefromstring($bytes);
            if ($first === false) {
                throw self::corrupt();
            }
            unset($first, $bytes);
            $out->keep('original.gif');
            return new ProcessedMedia($c->mime, $c->ext, 'original.gif', $c->width, $c->height, $in->sha256(), $in->md5(), $in->size(), [], []);
        }

        // Warn when an orientation tag may exist that was not applied: WebP carrying EXIF (only
        // JPEG orientation is read, and the GD re-encode drops the tag).
        $warnings = $c->mime === 'image/webp' && self::webpHasChunk($bytes, 'EXIF') ? ['orientation_not_checked'] : [];
        $orientation = $c->mime === 'image/jpeg' ? JpegOrientation::read($bytes) : 1;
        // not held here: reencode() frees the full-size bitmap once the largest variant exists
        return $this->reencode($this->decode($bytes, $orientation), $c, $warnings, $out);
    }

    /**
     * Width and height from the file's header.
     * @return array{int,int}
     * @throws MediaRejected
     */
    private function readHeader(Upload $in, string $mime): array
    {
        $info = $in->imageInfo();
        if ($info === false || ($info[0] ?? 0) < 1 || ($info[1] ?? 0) < 1) {
            throw self::corrupt();
        }
        if (($info['mime'] ?? '') !== $mime) {
            throw new MediaRejected('type_mismatch', 'The contents of this file do not match its image type, so it was not accepted.');
        }
        return [(int) $info[0], (int) $info[1]];
    }

    /** The size limit for any one file. */
    public function maxBytes(): int
    {
        return $this->limits->maxBytes();
    }

    /** Whether the name ends in an extension the site lists in media.download_extensions (no name: never). */
    public function isListedDownload(?string $fileName): bool
    {
        return $this->limits->downloads()->listedExtensionOf($fileName) !== null;
    }

    /**
     * The file's type when this site accepts it.
     * @throws MediaRejected
     */
    private function detect(Upload $in): string
    {
        $fileName = $in->name();
        $source = $in->source();
        try {
            $mime = TypeSniffer::detect($source, $fileName);
            if ($mime === null && TypeSniffer::zipBased(TypeSniffer::finfo($source)) && !ZipEntries::readable($source)) {
                // A ZIP whose directory cannot be read: damaged or cut short, not a type we refuse.
                throw new MediaRejected('corrupt', 'The file could not be read; it may be damaged or incomplete.');
            }
        } catch (ZipDirectoryTooLarge) {
            throw new MediaRejected('too_many_entries', 'This archive lists too many files to check (its directory is over 32 MB).');
        }
        $types = $this->limits->types();
        if ($mime === null || !$types->accepts($mime)) {
            $message = 'This type of file is not accepted. Please upload ' . $types->describe() . '.';
            $listed = array_map(static fn (string $e): string => ".$e", $this->limits->downloads()->list());
            if ($fileName === null && $listed !== []) {
                $message .= ' If it is a ' . MediaTypes::orList($listed) . " file, send the file's name with it.";
            }
            throw new MediaRejected('unsupported_type', $message);
        }
        return $mime;
    }

    /**
     * Decoding is done by Intervention; everything after works on the one GD image directly
     * (Intervention's encoders and modifiers would each clone the full image), so at most two
     * full-size bitmaps exist at once: while GD decodes a PNG or WebP, or while a quarter-turn
     * orientation is applied. See MediaLimits::BYTES_PER_PIXEL.
     * @param list<string> $warnings
     */
    private function reencode(\GdImage $gd, CheckedUpload $c, array $warnings, MediaSink $out): ProcessedMedia
    {
        [$mime, $ext] = [$c->mime, $c->ext];
        [$w, $h] = [imagesx($gd), imagesy($gd)];

        // Original format when WebP is unavailable or a variant is too big for it. WebP input is rejected above
        // 16 383 px and variants are never larger than the original, so only JPEG, PNG and GIF reach the fallback.
        $fallbackMime = $mime === 'image/jpeg' ? 'image/jpeg' : 'image/png';
        $variantMime = $this->limits->webp() ? 'image/webp' : ($mime === 'image/webp' ? $mime : $fallbackMime);
        $widths = array_reverse(array_values(array_filter($this->limits->variantWidths(), static fn (int $vw): bool => $vw < $w)));

        $bytes = $this->encode($out, "original.$ext", $gd, $mime, self::QUALITY_ORIGINAL);
        $variants = [];
        // largest variant first, each next one from the previous: the full-size bitmap is freed
        // as soon as the largest variant exists
        foreach ($widths as $vw) {
            $vh = max(1, (int) round($vw / ($w / $h)));
            $gd = self::scaled($gd, $vw, $vh);
            $outMime = $variantMime === 'image/webp' && max($vw, $vh) > self::WEBP_MAX_SIDE ? $fallbackMime : $variantMime;
            $name = "w$vw." . MediaTypes::extensionOf($outMime);
            $this->encode($out, $name, $gd, $outMime, self::QUALITY_VARIANT);
            $variants[$vw] = $name;
        }
        unset($gd);
        ksort($variants);

        return new ProcessedMedia($mime, $ext, "original.$ext", $w, $h, $c->in->sha256(), $c->in->md5(), $bytes, $variants, $warnings);
    }

    /**
     * Truecolor GD image with alpha kept and this EXIF orientation (1–8) applied. Empties $bytes once decoded: the
     * uploaded bytes leave the memory budget before the first encoded file takes their place.
     */
    private function decode(string &$bytes, int $orientation): \GdImage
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

    private static function scaled(\GdImage $src, int $w, int $h): \GdImage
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
    private function encode(MediaSink $out, string $name, \GdImage $gd, string $mime, int $quality): int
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

    /** Walks the top-level RIFF chunks of a WebP file looking for a chunk with this FourCC. */
    private static function webpHasChunk(string $bytes, string $fourcc): bool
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

    public static function humanBytes(int $n): string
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
