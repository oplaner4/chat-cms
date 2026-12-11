<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Media;

use ChatCms\Media\TypeSniffer;
use ChatCms\Tests\Support\FileFixtures;
use ChatCms\Tests\Support\ImageFixtures;
use PHPUnit\Framework\TestCase;

final class TypeSnifferTest extends TestCase
{
    public function test_office_files_are_told_apart_from_a_zip(): void
    {
        self::assertSame('application/vnd.openxmlformats-officedocument.wordprocessingml.document', TypeSniffer::detect(FileFixtures::docx(), null));
        self::assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', TypeSniffer::detect(FileFixtures::xlsx(), null));
        self::assertSame('application/vnd.openxmlformats-officedocument.presentationml.presentation', TypeSniffer::detect(FileFixtures::pptx(), null));
        self::assertSame('application/zip', TypeSniffer::detect(FileFixtures::zip(), null));
        self::assertSame('application/zip', TypeSniffer::detect(FileFixtures::zip(), 'x.docx'), 'the name never upgrades a type');
        self::assertSame('application/zip', TypeSniffer::detect(FileFixtures::zipOf(['word/document.xml' => '<x/>']), null), 'no [Content_Types].xml');
        self::assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', TypeSniffer::detect(FileFixtures::xlsxDocPropsFirst(), null), 'finfo says octet-stream');
        self::assertSame('application/vnd.oasis.opendocument.text', TypeSniffer::detect(FileFixtures::odt(), null));
        self::assertSame('application/vnd.oasis.opendocument.spreadsheet', TypeSniffer::detect(FileFixtures::ods(), null));
    }

    public function test_macro_and_template_office_files_are_not_documents(): void
    {
        self::assertNull(TypeSniffer::detect(FileFixtures::xlsm(), 'Pricing.xlsm'));
        self::assertNull(TypeSniffer::detect(FileFixtures::dotx(), 'Letter.dotx'));
    }

    public function test_unreadable_zip_gives_null(): void
    {
        self::assertNull(TypeSniffer::detect(substr(FileFixtures::docx(), 0, -10), null));
        self::assertNull(TypeSniffer::detect(substr(FileFixtures::odt(), 0, -10), null), 'finfo reads only the mimetype entry');
        self::assertNull(TypeSniffer::detect(substr(FileFixtures::ods(), 0, -30), null));
    }

    public function test_text_is_csv_by_its_name(): void
    {
        self::assertSame('text/csv', TypeSniffer::detect(FileFixtures::csv(), 'Prices.CSV'));
        self::assertSame('text/plain', TypeSniffer::detect(FileFixtures::csv(), 'prices.txt'));
        self::assertSame('text/plain', TypeSniffer::detect(FileFixtures::csv(), 'C:\\data.csv\\prices.txt'));
        self::assertNull(TypeSniffer::detect('<html><body>x</body></html>', 'x.txt'));
        self::assertNull(TypeSniffer::detect('<?xml version="1.0"?><a/>', 'x.csv'));
        self::assertNull(TypeSniffer::detect('<svg xmlns="http://www.w3.org/2000/svg"/>', 'x.txt'));
    }

    public function test_text_without_a_name_is_csv_by_its_content(): void
    {
        self::assertSame('text/csv', TypeSniffer::detect(FileFixtures::csv(), null));
        self::assertSame('text/csv', TypeSniffer::detect(FileFixtures::csv(), 'export'), 'a name without an extension');
        self::assertSame('text/csv', TypeSniffer::detect("name;price;stock\r\nWidget;10;3\r\n", null), 'semicolons, two lines');
        self::assertSame('text/csv', TypeSniffer::detect("name\tprice\nWidget\t10\nGadget\t12\n", null), 'tabs');
        self::assertSame('text/csv', TypeSniffer::detect("name,note\nWidget,\"small, red\"\nGadget,big\n", null), 'a quoted comma');
        self::assertSame('text/plain', TypeSniffer::detect("Hello, world.\nSee you, then.\n", null), 'two lines of prose');
        self::assertSame('text/plain', TypeSniffer::detect("Dear all,\nthe price list is attached.\nThanks, Jan\n", null), 'uneven commas');
        self::assertSame('text/plain', TypeSniffer::detect("a,b,c\n", null), 'one line');
        self::assertSame('text/plain', TypeSniffer::detect(FileFixtures::txt(), null));
    }

    public function test_video_and_images(): void
    {
        self::assertSame('video/mp4', TypeSniffer::detect(FileFixtures::mp4(), null));
        self::assertSame('video/mp4', TypeSniffer::detect(FileFixtures::m4v(), null), 'Apple M4V is MP4');
        self::assertNull(TypeSniffer::detect(FileFixtures::quicktime(), 'x.mp4'));
        self::assertSame('image/png', TypeSniffer::detect(ImageFixtures::png(4, 4), null));
        self::assertSame('application/pdf', TypeSniffer::detect(ImageFixtures::pdf(), null));
        self::assertNull(TypeSniffer::detect("\x00\x01binary junk", 'x.zip'));
    }
}
