<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Media;

use ChatCms\Config;
use ChatCms\Error\MediaRejected;
use ChatCms\Media\ByteSource;
use ChatCms\Media\IncomingFile;
use ChatCms\Media\JpegOrientation;
use ChatCms\Media\MediaLimits;
use ChatCms\Media\MediaProcessor;
use ChatCms\Tests\Support\FileFixtures;
use ChatCms\Media\MediaTypes;
use ChatCms\Media\Upload;
use ChatCms\Tests\Support\MemorySink;
use ChatCms\Tests\Support\ImageFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MediaProcessorTest extends TestCase
{
    private string $dir;
    private string $in;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/chatcms-media-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        $this->in = sys_get_temp_dir() . '/chatcms-incoming-' . bin2hex(random_bytes(6));
        mkdir($this->in);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            unlink($f);
        }
        rmdir($this->dir);
        foreach (glob($this->in . '/*') ?: [] as $f) {
            unlink($f);
        }
        rmdir($this->in);
    }

    /** The bytes as a received file outside the staging folder, as MediaProcessor gets it. */
    private function incoming(string $bytes, ?string $name = null): IncomingFile
    {
        $path = $this->in . '/' . bin2hex(random_bytes(6));
        file_put_contents($path, $bytes);
        return new IncomingFile($path, $name, strlen($bytes), hash('sha256', $bytes), hash('md5', $bytes));
    }

    /** A received file of this size on disk, starting with $head, without holding it in memory. */
    private function bigIncoming(string $head, int $size, ?string $name = null): IncomingFile
    {
        $path = $this->in . '/' . bin2hex(random_bytes(6));
        file_put_contents($path, $head);
        $h = fopen($path, 'ab');
        ftruncate($h, $size);
        fclose($h);
        return new IncomingFile($path, $name, $size, 'x', 'y');
    }

    /** A valid PNG with an ancillary chunk of $pad zero bytes after the header. */
    private function paddedPng(int $w, int $h, int $pad): IncomingFile
    {
        $png = ImageFixtures::png($w, $h);
        $at = 8 + 8 + 13 + 4; // signature, IHDR chunk
        $path = $this->in . '/' . bin2hex(random_bytes(6));
        $out = fopen($path, 'wb');
        fwrite($out, substr($png, 0, $at) . pack('N', $pad) . 'teXt');
        ftruncate($out, $at + 8 + $pad);
        fseek($out, 0, SEEK_END);
        fwrite($out, pack('N', 0) . substr($png, $at));
        fclose($out);
        clearstatcache();
        return new IncomingFile($path, null, (int) filesize($path), 'x', 'y');
    }

    /** @param array<string,string> $ini */
    private function proc(array $media = [], array $ini = [], bool $webp = true): MediaProcessor
    {
        $c = new Config('https://example.com', false, 20, [], [], null, $media + Config::MEDIA_DEFAULTS);
        return new MediaProcessor(new MediaLimits(
            $c,
            static fn (string $n): string => $ini[$n] ?? '-1',
            static fn (): array => ['webp' => $webp],
        ));
    }

    private function reason(MediaProcessor $proc, string $bytes): MediaRejected
    {
        try {
            $proc->process($this->incoming($bytes), $this->dir);
        } catch (MediaRejected $e) {
            self::assertSame(['.', '..'], scandir($this->dir), 'nothing may be written for a rejected file');
            self::assertSame([], glob($this->in . '/*'), 'the incoming file is consumed');
            return $e;
        }
        self::fail('expected MediaRejected');
    }

    /** @return array{int,int,int,int} r, g, b, alpha */
    private static function rgba(\GdImage $im, int $x, int $y): array
    {
        $c = imagecolorsforindex($im, imagecolorat($im, $x, $y));
        return [$c['red'], $c['green'], $c['blue'], $c['alpha']];
    }

    /** @return array<string,array{string}> */
    public static function anyContent(): array
    {
        return [
            'plain text' => ["ISO-10303-21;\nHEADER;\nENDSEC;\n"],
            'jpeg' => [ImageFixtures::jpeg(8, 8)],
            'zip' => [FileFixtures::zip()],
            'php' => ['<?php system($_GET[1]);'],
            'pe header' => ["MZ\x90\x00" . str_repeat("\0", 200)],
        ];
    }

    #[DataProvider('anyContent')]
    public function test_listed_download_is_stored_whatever_its_content(string $bytes): void
    {
        $proc = $this->proc(['download_extensions' => ['ifc', 'svg']]);
        foreach (['model.ifc' => 'ifc', 'script.svg' => 'svg'] as $name => $ext) {
            $p = $proc->process($this->incoming($bytes, $name), $this->dir);
            self::assertTrue($p->private);
            self::assertSame('application/octet-stream', $p->mime);
            self::assertSame($name, $p->file);
            self::assertSame($ext, $p->ext);
            self::assertNull($p->width);
            self::assertNull($p->height);
            self::assertSame([], $p->variants);
            self::assertSame([], $p->warnings);
            self::assertSame($bytes, file_get_contents("$this->dir/$name"));
            unlink("$this->dir/$name");
        }
    }

    public function test_listed_name_with_dots_and_case(): void
    {
        $p = $this->proc(['download_extensions' => ['ifc']])->process($this->incoming('data', 'Model.v2.IFC'), $this->dir);
        self::assertSame('model-v2.ifc', $p->file);
        self::assertSame('ifc', $p->ext);
        self::assertFileExists("$this->dir/model-v2.ifc");
    }

    public function test_no_name_is_not_a_listed_download(): void
    {
        $proc = $this->proc(['download_extensions' => ['ifc']]);
        try {
            $proc->process($this->incoming("ISO-10303-21;\nHEADER;\n", null), $this->dir);
            self::fail('expected MediaRejected');
        } catch (MediaRejected $e) {
            self::assertSame('unsupported_type', $e->reason);
            self::assertStringContainsString("send the file's name", $e->getMessage());
        }
    }

    /** @return array<string,array{list<string>,string}> */
    public static function nameHints(): array
    {
        return [
            'one' => [['ifc'], "If it is a .ifc file, send the file's name with it."],
            'two' => [['ifc', 'dwg'], "If it is a .ifc or .dwg file, send the file's name with it."],
            'three' => [['ifc', 'dwg', 'rvt'], "If it is a .ifc, .dwg or .rvt file, send the file's name with it."],
        ];
    }

    /** @param list<string> $listed */
    #[DataProvider('nameHints')]
    public function test_no_name_hint_names_the_listed_extensions(array $listed, string $hint): void
    {
        $e = $this->reason($this->proc(['download_extensions' => $listed]), "ISO-10303-21;\nHEADER;\n");
        self::assertStringEndsWith(' ' . $hint, $e->getMessage());
    }

    public function test_unlisted_extension_falls_to_content_check(): void
    {
        $proc = $this->proc(['download_extensions' => ['ifc']]);
        $xml = '<?xml version="1.0"?><a/>';
        try {
            $proc->process($this->incoming($xml, 'content.xml'), $this->dir);
            self::fail('expected MediaRejected');
        } catch (MediaRejected $e) {
            self::assertSame('unsupported_type', $e->reason);
        }
        try {
            $proc->process($this->incoming("MZ\x90\x00" . str_repeat("\0", 200), 'document.pdf'), $this->dir);
            self::fail('expected MediaRejected');
        } catch (MediaRejected $e) {
            self::assertSame('unsupported_type', $e->reason);
        }
        $pdf = $this->proc(['download_extensions' => ['dwg']])->process($this->incoming(ImageFixtures::pdf(), 'model.ifc'), $this->dir);
        self::assertSame('application/pdf', $pdf->mime);
        self::assertFalse($pdf->private);
    }

    public function test_size_limit_applies_to_listed_downloads(): void
    {
        $proc = $this->proc(['download_extensions' => ['ifc'], 'max_bytes' => 10]);
        try {
            $proc->process($this->incoming(str_repeat('a', 11), 'a.ifc'), $this->dir);
            self::fail('expected MediaRejected');
        } catch (MediaRejected $e) {
            self::assertSame('too_large', $e->reason);
        }
    }

    public function test_jpeg_is_reencoded_with_variants(): void
    {
        $bytes = ImageFixtures::jpeg(2000, 1000);
        $p = $this->proc()->process($this->incoming($bytes), $this->dir);
        self::assertSame(['image/jpeg', 'jpg', 2000, 1000], [$p->mime, $p->ext, $p->width, $p->height]);
        self::assertSame([800 => 'w800.webp', 1600 => 'w1600.webp'], $p->variants);
        self::assertSame([800, 400, IMAGETYPE_WEBP], array_slice(getimagesize("$this->dir/w800.webp"), 0, 3));
        self::assertSame([1600, 800], array_slice(getimagesize("$this->dir/w1600.webp"), 0, 2));
        self::assertSame(hash('sha256', $bytes), $p->sha256);
        self::assertFileExists("$this->dir/original.jpg");
        self::assertSame(filesize("$this->dir/original.jpg"), $p->bytes);
        self::assertNotSame($bytes, file_get_contents("$this->dir/original.jpg"));
        self::assertSame([], $p->warnings);
    }

    public function test_no_variant_at_or_above_original_width(): void
    {
        $p = $this->proc()->process($this->incoming(ImageFixtures::jpeg(800, 600)), $this->dir);
        self::assertSame([], $p->variants);
        self::assertSame(['original.jpg'], array_values(array_diff(scandir($this->dir), ['.', '..'])));
        $this->tearDown();
        $this->setUp();
        $p = $this->proc()->process($this->incoming(ImageFixtures::png(801, 10)), $this->dir);
        self::assertSame([800 => 'w800.webp'], $p->variants);
    }

    public function test_png_alpha_survives(): void
    {
        $p = $this->proc()->process($this->incoming(ImageFixtures::png(1000, 10, true)), $this->dir);
        self::assertSame(['image/png', 'png'], [$p->mime, $p->ext]);
        self::assertSame([800 => 'w800.webp'], $p->variants);
        self::assertSame(127, self::rgba(imagecreatefrompng("$this->dir/original.png"), 100, 0)[3]);
        self::assertSame(0, self::rgba(imagecreatefrompng("$this->dir/original.png"), 100, 9)[3]);
        self::assertSame(127, self::rgba(imagecreatefromwebp("$this->dir/w800.webp"), 100, 0)[3]);
    }

    public function test_webp_is_reencoded(): void
    {
        $p = $this->proc()->process($this->incoming(ImageFixtures::webp(1000, 500)), $this->dir);
        self::assertSame(['image/webp', 'webp', 1000, 500, [800 => 'w800.webp']], [$p->mime, $p->ext, $p->width, $p->height, $p->variants]);
        self::assertFileExists("$this->dir/original.webp");
    }

    public function test_exif_orientation_is_applied_and_stripped(): void
    {
        $in = ImageFixtures::jpegWithOrientation(40, 20, 6);
        if (function_exists('exif_read_data')) {
            self::assertSame(6, @exif_read_data('data://image/jpeg;base64,' . base64_encode($in))['Orientation'] ?? null, 'fixture carries the tag');
        }
        $p = $this->proc()->process($this->incoming($in), $this->dir);
        self::assertSame([20, 40], [$p->width, $p->height]);
        self::assertSame([], $p->warnings);
        self::assertSame(1, JpegOrientation::read((string) file_get_contents("$this->dir/original.jpg")), 'the tag is dropped');
        // orientation 6 = rotate 90° clockwise: the red left half ends up on top
        $im = imagecreatefromjpeg("$this->dir/original.jpg");
        [$r, , $b] = self::rgba($im, 10, 5);
        self::assertGreaterThan($b, $r, 'top is red');
        [$r, , $b] = self::rgba($im, 10, 35);
        self::assertGreaterThan($r, $b, 'bottom is blue');
    }

    /** @return array<string, array{int, string}> orientation => where the red (left) half of the fixture ends up */
    public static function orientations(): array
    {
        return [
            'mirror horizontal' => [2, 'right'],
            'rotate 180' => [3, 'right'],
            'mirror vertical' => [4, 'left'],
            'transpose' => [5, 'top'],
            'rotate 90 cw' => [6, 'top'],
            'transverse' => [7, 'bottom'],
            'rotate 90 ccw' => [8, 'bottom'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('orientations')]
    public function test_every_exif_orientation_is_applied(int $orientation, string $red): void
    {
        $p = $this->proc()->process($this->incoming(ImageFixtures::jpegWithOrientation(40, 20, $orientation)), $this->dir);
        $quarterTurn = $orientation >= 5;
        self::assertSame($quarterTurn ? [20, 40] : [40, 20], [$p->width, $p->height]);
        $im = imagecreatefromjpeg("$this->dir/original.jpg");
        [$w, $h] = [imagesx($im), imagesy($im)];
        $at = ['left' => [5, intdiv($h, 2)], 'right' => [$w - 5, intdiv($h, 2)], 'top' => [intdiv($w, 2), 5], 'bottom' => [intdiv($w, 2), $h - 5]];
        [$r, , $b] = self::rgba($im, ...$at[$red]);
        self::assertGreaterThan($b, $r, "red is $red");
    }

    public function test_webp_with_exif_warns(): void
    {
        $p = $this->proc()->process($this->incoming(ImageFixtures::webpWithExif(1000, 500)), $this->dir);
        self::assertSame(['image/webp', 1000, 500], [$p->mime, $p->width, $p->height]);
        self::assertSame(['orientation_not_checked'], $p->warnings);
        $this->tearDown();
        $this->setUp();
        self::assertSame([], $this->proc()->process($this->incoming(ImageFixtures::webp(1000, 500)), $this->dir)->warnings);
    }

    public function test_png_and_gif_never_warn_about_orientation(): void
    {
        self::assertSame([], $this->proc()->process($this->incoming(ImageFixtures::png(20, 20)), $this->dir)->warnings);
        $this->tearDown();
        $this->setUp();
        self::assertSame([], $this->proc()->process($this->incoming(ImageFixtures::gif(20, 20)), $this->dir)->warnings);
    }

    public function test_polyglot_jpeg_loses_payload(): void
    {
        $bytes = ImageFixtures::jpeg(50, 50);
        $bytes = substr($bytes, 0, 2) . "\xFF\xFE\x00\x14<?php echo 1; ?>  " . substr($bytes, 2);
        self::assertStringContainsString('<?php', $bytes);
        $this->proc()->process($this->incoming($bytes), $this->dir);
        self::assertStringNotContainsString('<?php', (string) file_get_contents("$this->dir/original.jpg"));
    }

    public function test_rejects_svg_html_and_mismatched_type(): void
    {
        $proc = $this->proc();
        self::assertSame('unsupported_type', $this->reason($proc, '<svg xmlns="http://www.w3.org/2000/svg"/>')->reason);
        self::assertSame('unsupported_type', $this->reason($proc, '<html><body>x')->reason);
        self::assertSame('unsupported_type', $this->reason($proc, "\x00\x01binary junk")->reason);
        self::assertContains($this->reason($proc, 'GIF89a' . pack('vv', 10, 10) . str_repeat("\xAB", 64))->reason, ['corrupt', 'type_mismatch']);
        // finfo says JPEG, but the header parser sees a PNG
        $png = ImageFixtures::png(10, 10);
        self::assertContains($this->reason($proc, "\xFF\xD8\xFF\xE0" . $png)->reason, ['corrupt', 'type_mismatch']);
        // the header is fine, the pixel data is missing
        self::assertSame('corrupt', $this->reason($proc, ImageFixtures::pngHeaderClaiming(50, 50) . str_repeat("\x00", 40))->reason);
        self::assertSame('corrupt', $this->reason($proc, substr(ImageFixtures::jpeg(50, 50), 0, 200))->reason);
    }

    public function test_pixel_limit_checked_before_decoding(): void
    {
        $e = $this->reason($this->proc(), ImageFixtures::pngHeaderClaiming(20000, 20000));
        self::assertSame('too_many_pixels', $e->reason);
        self::assertSame('This image is 20000 × 20000 pixels; the limit is 25 megapixels. Please upload a smaller image.', $e->getMessage());
    }

    public function test_megapixel_limit_is_rounded_down(): void
    {
        $e = $this->reason($this->proc(['max_pixels' => 24_960_000]), ImageFixtures::pngHeaderClaiming(5000, 5000));
        self::assertSame('This image is 5000 × 5000 pixels; the limit is 24.9 megapixels. Please upload a smaller image.', $e->getMessage());
    }

    public function test_pixel_limit_zero_blames_server_memory(): void
    {
        $e = $this->reason($this->proc(ini: ['memory_limit' => '32M']), ImageFixtures::png(10, 10));
        self::assertSame('too_many_pixels', $e->reason);
        self::assertStringContainsString('does not have enough memory', $e->getMessage());
        self::assertStringNotContainsString('smaller image', $e->getMessage());
    }

    /** @return array<string, array{string}> */
    public static function nearLimitImages(): array
    {
        return ['png with alpha' => ['png_alpha'], 'exif-rotated jpeg' => ['jpeg_rotated'], 'webp' => ['webp']];
    }

    /**
     * The real memory_limit, in a child process: the largest image the pixel budget allows at
     * 256M must be processed without exhausting memory. ini_set is turned off, so MediaLimits
     * cannot raise the limit and the budget itself is what is measured.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('nearLimitImages')]
    public function test_largest_allowed_image_fits_in_memory_at_256m(string $kind): void
    {
        $proc = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=256M', '-d', 'disable_functions=ini_set', __DIR__ . '/../../Support/process_image.php', $kind, $this->dir],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        $code = proc_close($proc);
        self::assertSame(0, $code, "child failed: $out $err");
        $r = json_decode($out, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(intdiv(256 * 1048576 - 48 * 1048576, 12), $r['max_pixels']);
        self::assertSame(18_175_317, $r['max_pixels']);
        self::assertGreaterThan(0.999 * $r['max_pixels'], $r['pixels'], 'the image is at the limit');
        self::assertSame([800, 1600], array_keys($r['variants']));
        self::assertLessThan(256 * 1048576, $r['peak']);
    }

    /** At PHP's default 128M the limit is raised for the request, so the configured 25 megapixels are processed. */
    public function test_low_memory_limit_is_raised_for_a_full_size_image(): void
    {
        $proc = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=128M', __DIR__ . '/../../Support/process_image.php', 'jpeg', $this->dir],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        $code = proc_close($proc);
        self::assertSame(0, $code, "child failed: $out $err");
        $r = json_decode($out, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(25_000_000, $r['max_pixels']);
        self::assertGreaterThan(0.999 * 25_000_000, $r['pixels']);
        self::assertSame([800, 1600], array_keys($r['variants']));
    }

    public function test_byte_limit_and_empty(): void
    {
        $proc = $this->proc(['max_bytes' => 1000]);
        $e = $this->reason($proc, str_repeat('a', 1001));
        self::assertSame('too_large', $e->reason);
        self::assertStringContainsString('1000', $e->getMessage());
        self::assertSame('empty', $this->reason($proc, '')->reason);
    }

    public function test_animated_gif_kept_as_is(): void
    {
        $b = ImageFixtures::animatedGif(2000, 30);
        $p = $this->proc()->process($this->incoming($b), $this->dir);
        self::assertSame($b, file_get_contents("$this->dir/original.gif"));
        self::assertSame(['image/gif', 'gif', 2000, 30, []], [$p->mime, $p->ext, $p->width, $p->height, $p->variants]);
        self::assertSame(strlen($b), $p->bytes);
    }

    public function test_non_image_is_moved_not_read(): void
    {
        $in = $this->bigIncoming("%PDF-1.4\n", 50_000_000, 'Big.pdf');
        $proc = $this->proc(['max_bytes' => 60_000_000]);
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $p = $proc->process($in, $this->dir);
        $growth = memory_get_peak_usage() - $before;
        self::assertSame('big.pdf', $p->file);
        self::assertSame(50_000_000, filesize("$this->dir/big.pdf"));
        self::assertFileDoesNotExist($in->path);
        self::assertLessThan(16 * 1048576, $growth);
    }

    public function test_image_leaves_only_its_outputs(): void
    {
        $in = $this->incoming(ImageFixtures::jpeg(2000, 1000));
        $this->proc()->process($in, $this->dir);
        self::assertSame(['original.jpg', 'w1600.webp', 'w800.webp'], array_values(array_diff(scandir($this->dir), ['.', '..'])));
        self::assertFileDoesNotExist($in->path);
        $bad = $this->incoming(substr(ImageFixtures::jpeg(50, 50), 0, 200));
        try {
            $this->proc()->process($bad, $this->dir);
            self::fail('expected MediaRejected');
        } catch (MediaRejected) {
            self::assertFileDoesNotExist($bad->path);
        }
    }

    public function test_image_above_the_byte_cap_is_refused_before_reading(): void
    {
        $in = $this->paddedPng(10, 10, 5_000_000);
        try {
            $this->proc(['max_pixels' => 1_000_000])->process($in, $this->dir);
            self::fail('expected MediaRejected');
        } catch (MediaRejected $e) {
            self::assertSame('too_large', $e->reason);
            self::assertStringContainsString('4 MB', $e->getMessage());
            self::assertFileDoesNotExist($in->path);
        }
    }

    public function test_image_not_fitting_memory_is_refused(): void
    {
        $in = $this->paddedPng(100, 100, 60_000_000);
        $c = new Config('https://example.com', false, 20, [], [], null, ['max_bytes' => 100_000_000] + Config::MEDIA_DEFAULTS);
        $limits = new MediaLimits($c, static fn (string $n): string => $n === 'memory_limit' ? '128M' : '-1', static fn (): array => ['webp' => true], static fn (): bool => false);
        self::assertLessThan($limits->maxPixels(), 100 * 100);
        self::assertLessThan($limits->imageByteCap(), $in->size);
        try {
            (new MediaProcessor($limits))->process($in, $this->dir);
            self::fail('expected MediaRejected');
        } catch (MediaRejected $e) {
            self::assertSame('too_large', $e->reason);
            self::assertStringContainsString('the largest image file that fits is about ' . MediaProcessor::humanBytes($limits->largestImageFile(10_000)), $e->getMessage());
            self::assertFileDoesNotExist($in->path);
        }
    }

    public function test_jpeg_named_pdf_is_an_image(): void
    {
        $p = $this->proc()->process($this->incoming(ImageFixtures::jpeg(2000, 1000), 'photo.pdf'), $this->dir);
        self::assertSame(['image/jpeg', 'original.jpg'], [$p->mime, $p->file]);
        self::assertSame([800 => 'w800.webp', 1600 => 'w1600.webp'], $p->variants);
    }

    public function test_pdf_named_jpg_is_a_pdf(): void
    {
        $p = $this->proc()->process($this->incoming(ImageFixtures::pdf(), 'x.jpg'), $this->dir);
        self::assertSame(['application/pdf', 'x.pdf'], [$p->mime, $p->file]);
        self::assertFileExists("$this->dir/x.pdf");
    }

    public function test_zip_directory_too_large(): void
    {
        // a sparse file whose end record points at a 40 MB central directory
        $path = $this->in . '/zip';
        file_put_contents($path, substr(FileFixtures::zip(), 0, 30));
        $h = fopen($path, 'ab');
        ftruncate($h, 40_000_000);
        fseek($h, 40_000_000);
        fwrite($h, "PK\x05\x06" . pack('vvvvVVv', 0, 0, 1, 1, 39_000_000, 0, 0));
        fclose($h);
        clearstatcache();
        $in = new IncomingFile($path, null, (int) filesize($path), 'x', 'y');
        try {
            $this->proc(['types' => ['zip'], 'max_bytes' => 100_000_000])->process($in, $this->dir);
            self::fail('expected MediaRejected');
        } catch (MediaRejected $e) {
            self::assertSame('too_many_entries', $e->reason);
            self::assertSame('This archive lists too many files to check (its directory is over 32 MB).', $e->getMessage());
            self::assertFileDoesNotExist($path);
        }
    }

    public function test_md5_recorded(): void
    {
        $b = ImageFixtures::jpeg(50, 50);
        self::assertSame(hash('md5', $b), $this->proc()->process($this->incoming($b), $this->dir)->md5);
        $pdf = ImageFixtures::pdf();
        self::assertSame(hash('md5', $pdf), $this->proc()->process($this->incoming($pdf), $this->dir)->md5);
    }

    public function test_animated_webp_is_rejected(): void
    {
        $b = ImageFixtures::animatedWebp(40, 20);
        self::assertSame('image/webp', (new \finfo(FILEINFO_MIME_TYPE))->buffer($b), 'fixture is detected as WebP');
        $e = $this->reason($this->proc(), $b);
        self::assertSame('unsupported_type', $e->reason);
        self::assertSame('Animated WebP is not supported; upload a GIF or a still image.', $e->getMessage());
    }

    public function test_animated_gif_with_broken_first_frame_is_corrupt(): void
    {
        $b = ImageFixtures::animatedGif(30, 30, 3);
        // The block structure still parses (it is still animated), but the first frame's LZW
        // minimum code size is set to 13, above GIF's 12-bit maximum, so GD cannot decode it.
        $gce = strpos($b, "\x21\xF9");
        $desc = strpos($b, "\x2C", $gce + 8);
        $packed = ord($b[$desc + 9]);
        $lzw = $desc + 10 + (($packed & 0x80) !== 0 ? 3 * (2 << ($packed & 7)) : 0);
        $broken = $b;
        $broken[$lzw] = "\x0D";
        self::assertTrue(\Intervention\Gif\Decoder::decode($broken)->isAnimated(), 'structure parses');
        self::assertFalse(@imagecreatefromstring($broken), 'GD cannot decode the first frame');
        self::assertSame('corrupt', $this->reason($this->proc(), $broken)->reason);
    }

    public function test_unparseable_gif_structure_is_corrupt(): void
    {
        $b = ImageFixtures::animatedGif(30, 30, 3);
        self::assertSame('corrupt', $this->reason($this->proc(), substr($b, 0, 60) . str_repeat("\x00", 20))->reason);
    }

    public function test_static_gif_is_reencoded(): void
    {
        // a comment extension carrying a payload, inserted before the trailer: re-encoding drops it
        $gif = ImageFixtures::gif(1000, 20);
        $b = substr($gif, 0, -1) . "\x21\xFE\x10<?php echo 1; ?>\x00\x3B";
        $p = $this->proc()->process($this->incoming($b), $this->dir);
        $out = (string) file_get_contents("$this->dir/original.gif");
        self::assertNotSame($b, $out);
        self::assertStringNotContainsString('<?php', $out);
        self::assertSame([1000, 20, IMAGETYPE_GIF], array_slice(getimagesizefromstring($out), 0, 3));
        self::assertSame([800 => 'w800.webp'], $p->variants);
    }

    public function test_pdf_stored_as_is(): void
    {
        $b = ImageFixtures::pdf();
        $p = $this->proc()->process($this->incoming($b, 'Annual Report.pdf'), $this->dir);
        self::assertSame(['application/pdf', 'pdf', 'annual-report.pdf', null, null, []], [$p->mime, $p->ext, $p->file, $p->width, $p->height, $p->variants]);
        self::assertSame($b, file_get_contents("$this->dir/annual-report.pdf"));
        self::assertSame(['annual-report.pdf'], array_values(array_diff(scandir($this->dir), ['.', '..'])));
        self::assertSame([], $p->warnings);
    }

    /** @return array<string, array{string, string, string, string}> fixture, name it came with, type, stored name */
    public static function attachments(): array
    {
        return [
            'pdf' => ['pdf', 'Doc.pdf', 'application/pdf', 'doc.pdf'],
            'zip' => ['zip', 'Doc.zip', 'application/zip', 'doc.zip'],
            'docx' => ['docx', 'Doc.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'doc.docx'],
            'xlsx' => ['xlsx', 'Doc.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'doc.xlsx'],
            'pptx' => ['pptx', 'Doc.pptx', 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'doc.pptx'],
            'odt' => ['odt', 'Doc.odt', 'application/vnd.oasis.opendocument.text', 'doc.odt'],
            'ods' => ['ods', 'Doc.ods', 'application/vnd.oasis.opendocument.spreadsheet', 'doc.ods'],
            'csv' => ['csv', 'Doc.csv', 'text/csv', 'doc.csv'],
            'txt' => ['txt', 'Doc.txt', 'text/plain', 'doc.txt'],
            'mp4' => ['mp4', 'Doc.m4v', 'video/mp4', 'doc.mp4'],
            'wrong name' => ['xlsx', 'Doc.pdf', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'doc.xlsx'],
        ];
    }

    #[DataProvider('attachments')]
    public function test_attachment_types_are_stored_as_they_came(string $fixture, string $name, string $mime, string $file): void
    {
        $b = $fixture === 'pdf' ? ImageFixtures::pdf() : FileFixtures::{$fixture}();
        $p = $this->proc(['types' => MediaTypes::catalogueNames()])->process($this->incoming($b, $name), $this->dir);
        self::assertSame([$mime, $file, null, null, [], []], [$p->mime, $p->file, $p->width, $p->height, $p->variants, $p->warnings]);
        self::assertSame($b, file_get_contents("$this->dir/$file"));
        self::assertSame(strlen($b), $p->bytes);
    }

    public function test_type_not_accepted_is_refused(): void
    {
        $e = $this->reason($this->proc(['types' => ['zip']]), FileFixtures::docx());
        self::assertSame('unsupported_type', $e->reason);
        self::assertSame('This type of file is not accepted. Please upload a ZIP archive.', $e->getMessage());
        self::assertSame('unsupported_type', $this->reason($this->proc(), FileFixtures::csv())->reason, 'text only when configured');
    }

    public function test_macro_workbook_is_refused_not_stored_as_xlsx(): void
    {
        self::assertSame('unsupported_type', $this->reason($this->proc(['types' => ['xlsx', 'zip']]), FileFixtures::xlsm())->reason);
    }

    public function test_unreadable_zip_is_corrupt(): void
    {
        self::assertSame('corrupt', $this->reason($this->proc(['types' => ['zip', 'docx']]), substr(FileFixtures::docx(), 0, -10))->reason);
        self::assertSame('corrupt', $this->reason($this->proc(['types' => ['odt']]), substr(FileFixtures::odt(), 0, -10))->reason);
    }

    public function test_attachment_without_a_name_is_called_file(): void
    {
        $p = $this->proc()->process($this->incoming(ImageFixtures::pdf()), $this->dir);
        self::assertSame('file.pdf', $p->file);
        self::assertFileExists("$this->dir/file.pdf");
    }

    public function test_images_keep_original_whatever_their_name(): void
    {
        $p = $this->proc()->process($this->incoming(ImageFixtures::png(20, 20), 'Holiday.png'), $this->dir);
        self::assertSame('original.png', $p->file);
        self::assertFileExists("$this->dir/original.png");
    }

    public function test_falls_back_to_original_format_without_webp(): void
    {
        $p = $this->proc(webp: false)->process($this->incoming(ImageFixtures::jpeg(2000, 1000)), $this->dir);
        self::assertSame([800 => 'w800.jpg', 1600 => 'w1600.jpg'], $p->variants);
        self::assertSame(IMAGETYPE_JPEG, getimagesize("$this->dir/w800.jpg")[2]);
        $this->tearDown();
        $this->setUp();
        $p = $this->proc(webp: false)->process($this->incoming(ImageFixtures::gif(1000, 20)), $this->dir);
        self::assertSame([800 => 'w800.png'], $p->variants);
        self::assertSame(IMAGETYPE_PNG, getimagesize("$this->dir/w800.png")[2]);
    }

    /** @return array<string, array{string, string, string}> input kind, variant file, variant mime */
    public static function tallImages(): array
    {
        return [
            'png stays png' => ['png', 'w100.png', 'image/png'],
            'jpeg stays jpeg' => ['jpeg', 'w100.jpg', 'image/jpeg'],
        ];
    }

    /**
     * 200x40000 is 8 MP; the variant (100x20000) is above WebP's 16 383 px limit, so it falls back to the
     * original's format. Run in a child process with memory_limit=768M because the test PHP's own limit
     * (128M) cannot hold 8 MP and cannot be restored once raised.
     */
    #[DataProvider('tallImages')]
    public function test_tall_image_gets_a_safe_variant(string $kind, string $file, string $mime): void
    {
        $proc = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=768M', __DIR__ . '/../../Support/process_tall_image.php', $kind, $this->dir],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        self::assertSame(0, proc_close($proc), "child failed: $out $err");
        $r = json_decode($out, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([100 => ['file' => $file, 'mime' => $mime, 'size' => [100, 20000]]], array_combine(array_keys($r['variants']), array_values($r['variants'])));
        self::assertSame([], $r['warnings']);
    }

    public function test_tall_webp_original_is_rejected(): void
    {
        // WebP's VP8X header can claim up to 2^24 px; GD could not encode such an image again
        $header = 'WEBP' . 'VP8X' . pack('V', 10) . "\0\0\0\0" . substr(pack('V', 9), 0, 3) . substr(pack('V', 19999), 0, 3);
        $bytes = 'RIFF' . pack('V', strlen($header)) . $header;
        $e = $this->reason($this->proc(), $bytes);
        self::assertSame('too_many_pixels', $e->reason);
        self::assertStringContainsString('smaller image', $e->getMessage());
    }

    /**
     * An upload that counts how often its whole file is read; $noHeader: getimagesize() finds nothing.
     * @return Upload&object{reads:int}
     */
    private function counted(IncomingFile $file, bool $noHeader = false): Upload
    {
        return new class ($file, $noHeader) implements Upload {
            public int $reads = 0;

            public function __construct(private readonly IncomingFile $file, private readonly bool $noHeader)
            {
            }

            public function name(): ?string
            {
                return $this->file->name();
            }

            public function size(): int
            {
                return $this->file->size();
            }

            public function sha256(): ?string
            {
                return $this->file->sha256();
            }

            public function md5(): string
            {
                return $this->file->md5();
            }

            public function source(): ByteSource
            {
                return $this->file->source();
            }

            public function imageInfo(): array|false
            {
                return $this->noHeader ? false : $this->file->imageInfo();
            }

            public function bytes(): string
            {
                $this->reads++;
                return $this->file->bytes();
            }
        };
    }

    /** @return array<string,array{string}> */
    public static function reencodedImages(): array
    {
        return [
            'jpeg' => [ImageFixtures::jpeg(2000, 1000)],
            'png' => [ImageFixtures::png(1000, 500, true)],
            'webp' => [ImageFixtures::webp(1000, 500)],
        ];
    }

    #[DataProvider('reencodedImages')]
    public function test_a_staged_and_a_memory_sink_get_the_same_files(string $bytes): void
    {
        $proc = $this->proc();
        $staged = $proc->process($this->incoming($bytes), $this->dir);
        $sink = new MemorySink();
        $inMemory = $proc->finish($proc->check($this->incoming($bytes)), $sink);

        $names = array_values(array_diff(scandir($this->dir), ['.', '..']));
        self::assertNotSame([], $names);
        $files = [];
        foreach ($names as $n) {
            $files[$n] = file_get_contents("$this->dir/$n");
        }
        ksort($sink->files);
        self::assertSame($files, $sink->files);
        self::assertSame([], $sink->kept);
        self::assertEquals($staged, $inMemory);
    }

    public function test_check_never_reads_the_whole_file(): void
    {
        $proc = $this->proc(['download_extensions' => ['ifc']]);
        $jpeg = $this->counted($this->incoming(ImageFixtures::jpeg(400, 300)));
        $checked = $proc->check($jpeg);
        self::assertSame(0, $jpeg->reads);
        $proc->finish($checked, new MemorySink());
        self::assertSame(1, $jpeg->reads);

        $cases = [
            'report.pdf' => [ImageFixtures::pdf(), 'report.pdf', 0],
            'model.ifc' => ['ISO-10303-21;', 'model.ifc', 0],
            // An animated GIF is stored as it came, but finding out that it is animated reads it.
            'anim.gif' => [ImageFixtures::animatedGif(40, 30), 'original.gif', 1],
        ];
        foreach ($cases as $name => [$bytes, $kept, $reads]) {
            $in = $this->counted($this->incoming($bytes, $name));
            $checked = $proc->check($in);
            self::assertSame(0, $in->reads, $name);
            $sink = new MemorySink();
            $proc->finish($checked, $sink);
            self::assertSame($reads, $in->reads, $name);
            self::assertSame([$kept], $sink->kept, $name);
            self::assertSame([], $sink->files, $name);
        }
    }

    public function test_an_image_with_padding_is_refused_before_it_is_read(): void
    {
        $in = $this->counted($this->paddedPng(10, 10, 5_000_000));
        try {
            $this->proc(['max_pixels' => 1_000_000])->check($in);
            self::fail('expected MediaRejected');
        } catch (MediaRejected $e) {
            self::assertSame('too_large', $e->reason);
        }
        self::assertSame(0, $in->reads);
    }

    public function test_a_pixel_bomb_is_refused_from_the_header(): void
    {
        $in = $this->counted($this->incoming(ImageFixtures::pngHeaderClaiming(20000, 20000)));
        try {
            $this->proc()->check($in);
            self::fail('expected MediaRejected');
        } catch (MediaRejected $e) {
            self::assertSame('too_many_pixels', $e->reason);
        }
        self::assertSame(0, $in->reads);
    }

    public function test_an_image_without_a_readable_header_is_corrupt(): void
    {
        $in = $this->counted($this->incoming(ImageFixtures::jpeg(40, 30)), noHeader: true);
        try {
            $this->proc()->check($in);
            self::fail('expected MediaRejected');
        } catch (MediaRejected $e) {
            self::assertSame('corrupt', $e->reason);
        }
        self::assertSame(0, $in->reads);
    }

    public function test_an_image_named_pdf_falls_under_the_image_rule(): void
    {
        $proc = $this->proc();
        $checked = $proc->check($this->incoming(ImageFixtures::jpeg(400, 300), 'photo.pdf'));
        self::assertTrue($checked->image);
        self::assertSame(['image/jpeg', 'jpg', false, 400, 300], [$checked->mime, $checked->ext, $checked->private, $checked->width, $checked->height]);
        $sink = new MemorySink();
        $p = $proc->finish($checked, $sink);
        self::assertSame('original.jpg', $p->file);
        self::assertArrayHasKey('original.jpg', $sink->files);
    }

    public function test_a_listed_extension_is_private_whatever_the_content(): void
    {
        $proc = $this->proc(['download_extensions' => ['ifc']]);
        $checked = $proc->check($this->incoming(ImageFixtures::jpeg(400, 300), 'photo.ifc'));
        self::assertSame(['application/octet-stream', 'ifc', true, false], [$checked->mime, $checked->ext, $checked->private, $checked->image]);
        $sink = new MemorySink();
        $p = $proc->finish($checked, $sink);
        self::assertSame(['photo.ifc'], $sink->kept);
        self::assertSame([], $sink->files);
        self::assertTrue($p->private);
        self::assertSame('application/octet-stream', $p->mime);
    }
}
