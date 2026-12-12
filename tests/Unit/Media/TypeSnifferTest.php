<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Media;

use ChatCms\Media\FileSource;
use ChatCms\Media\StringSource;
use ChatCms\Media\TypeSniffer;
use ChatCms\Tests\Support\FileFixtures;
use ChatCms\Tests\Support\ImageFixtures;
use PHPUnit\Framework\TestCase;

final class TypeSnifferTest extends TestCase
{
    /** @var list<string> */
    private array $tmp = [];

    protected function tearDown(): void
    {
        foreach ($this->tmp as $f) {
            @unlink($f);
        }
    }

    private function tmpFile(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'sniff');
        self::assertIsString($path);
        $this->tmp[] = $path;
        file_put_contents($path, $bytes);
        return $path;
    }

    /** Detects through a string source and a file source, which must agree. */
    private function detect(string $bytes, ?string $name): ?string
    {
        $fromString = TypeSniffer::detect(new StringSource($bytes), $name);
        self::assertSame($fromString, TypeSniffer::detect(new FileSource($this->tmpFile($bytes)), $name), 'a file reads as its string does');
        return $fromString;
    }

    public function test_file_and_string_agree(): void
    {
        $all = [FileFixtures::docx(), FileFixtures::xlsx(), FileFixtures::pptx(), FileFixtures::zip(), FileFixtures::xlsm(),
            FileFixtures::dotx(), FileFixtures::xlsxDocPropsFirst(), FileFixtures::odt(), FileFixtures::ods(), FileFixtures::csv(),
            FileFixtures::txt(), FileFixtures::mp4(), FileFixtures::m4v(), FileFixtures::quicktime(), ImageFixtures::jpeg(10, 10)];
        foreach ($all as $i => $bytes) {
            foreach ([null, 'a.csv', 'a.txt'] as $name) {
                self::assertSame(
                    TypeSniffer::detect(new StringSource($bytes), $name),
                    TypeSniffer::detect(new FileSource($this->tmpFile($bytes)), $name),
                    "fixture $i, name " . var_export($name, true),
                );
            }
        }
    }

    public function test_csv_with_long_rows_is_still_csv(): void
    {
        $field = str_repeat('x', 33_000);
        $bytes = str_repeat("$field,$field,$field\n", 15);
        self::assertGreaterThan(1_048_576, strlen($bytes));
        self::assertSame('text/csv', $this->detect($bytes, null), 'the row cut at the sample is not counted');
    }

    public function test_same_as_finfo_on_the_whole_file(): void
    {
        foreach ([2 * 1_048_576, 7_864_320] as $nulAt) {
            $bytes = str_repeat("hello world\n", intdiv(8 * 1_048_576, 12) + 1);
            $bytes = substr($bytes, 0, 8 * 1_048_576);
            $bytes[$nulAt] = "\0";
            $whole = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
            $head = TypeSniffer::finfo(new FileSource($this->tmpFile($bytes)));
            self::assertSame($whole, $head, "NUL at $nulAt: whole file '$whole', head '$head'");
        }
    }

    public function test_office_files_are_told_apart_from_a_zip(): void
    {
        self::assertSame('application/vnd.openxmlformats-officedocument.wordprocessingml.document', self::detect(FileFixtures::docx(), null));
        self::assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', self::detect(FileFixtures::xlsx(), null));
        self::assertSame('application/vnd.openxmlformats-officedocument.presentationml.presentation', self::detect(FileFixtures::pptx(), null));
        self::assertSame('application/zip', self::detect(FileFixtures::zip(), null));
        self::assertSame('application/zip', self::detect(FileFixtures::zip(), 'x.docx'), 'the name never upgrades a type');
        self::assertSame('application/zip', self::detect(FileFixtures::zipOf(['word/document.xml' => '<x/>']), null), 'no [Content_Types].xml');
        self::assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', self::detect(FileFixtures::xlsxDocPropsFirst(), null), 'finfo says octet-stream');
        self::assertSame('application/vnd.oasis.opendocument.text', self::detect(FileFixtures::odt(), null));
        self::assertSame('application/vnd.oasis.opendocument.spreadsheet', self::detect(FileFixtures::ods(), null));
    }

    public function test_macro_and_template_office_files_are_not_documents(): void
    {
        self::assertNull(self::detect(FileFixtures::xlsm(), 'Pricing.xlsm'));
        self::assertNull(self::detect(FileFixtures::dotx(), 'Letter.dotx'));
    }

    public function test_unreadable_zip_gives_null(): void
    {
        self::assertNull(self::detect(substr(FileFixtures::docx(), 0, -10), null));
        self::assertNull(self::detect(substr(FileFixtures::odt(), 0, -10), null), 'finfo reads only the mimetype entry');
        self::assertNull(self::detect(substr(FileFixtures::ods(), 0, -30), null));
    }

    public function test_text_is_csv_by_its_name(): void
    {
        self::assertSame('text/csv', self::detect(FileFixtures::csv(), 'Prices.CSV'));
        self::assertSame('text/plain', self::detect(FileFixtures::csv(), 'prices.txt'));
        self::assertSame('text/plain', self::detect(FileFixtures::csv(), 'C:\\data.csv\\prices.txt'));
        self::assertNull(self::detect('<html><body>x</body></html>', 'x.txt'));
        self::assertNull(self::detect('<?xml version="1.0"?><a/>', 'x.csv'));
        self::assertNull(self::detect('<svg xmlns="http://www.w3.org/2000/svg"/>', 'x.txt'));
    }

    public function test_text_without_a_name_is_csv_by_its_content(): void
    {
        self::assertSame('text/csv', self::detect(FileFixtures::csv(), null));
        self::assertSame('text/csv', self::detect(FileFixtures::csv(), 'export'), 'a name without an extension');
        self::assertSame('text/csv', self::detect("name;price;stock\r\nWidget;10;3\r\n", null), 'semicolons, two lines');
        self::assertSame('text/csv', self::detect("name\tprice\nWidget\t10\nGadget\t12\n", null), 'tabs');
        self::assertSame('text/csv', self::detect("name,note\nWidget,\"small, red\"\nGadget,big\n", null), 'a quoted comma');
        self::assertSame('text/plain', self::detect("Hello, world.\nSee you, then.\n", null), 'two lines of prose');
        self::assertSame('text/plain', self::detect("Dear all,\nthe price list is attached.\nThanks, Jan\n", null), 'uneven commas');
        self::assertSame('text/plain', self::detect("a,b,c\n", null), 'one line');
        self::assertSame('text/plain', self::detect(FileFixtures::txt(), null));
    }

    public function test_video_and_images(): void
    {
        self::assertSame('video/mp4', self::detect(FileFixtures::mp4(), null));
        self::assertSame('video/mp4', self::detect(FileFixtures::m4v(), null), 'Apple M4V is MP4');
        self::assertNull(self::detect(FileFixtures::quicktime(), 'x.mp4'));
        self::assertSame('image/png', self::detect(ImageFixtures::png(4, 4), null));
        self::assertSame('application/pdf', self::detect(ImageFixtures::pdf(), null));
        self::assertNull(self::detect("\x00\x01binary junk", 'x.zip'));
    }
}
