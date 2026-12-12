<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Media;

use ChatCms\Media\MediaKind;
use ChatCms\Media\MediaTypes;
use PHPUnit\Framework\TestCase;

final class MediaTypesTest extends TestCase
{
    public function test_catalogue_and_subset(): void
    {
        self::assertSame(['jpeg', 'png', 'webp', 'gif', 'pdf', 'zip', 'docx', 'xlsx', 'pptx', 'odt', 'ods', 'csv', 'txt', 'mp4'], MediaTypes::catalogueNames());
        $t = new MediaTypes(['pdf', 'png']);
        self::assertSame(['png', 'pdf'], $t->names(), 'catalogue order, not config order');
        self::assertSame(['image/png', 'application/pdf'], $t->mimes());
        self::assertTrue($t->accepts('image/png'));
        self::assertFalse($t->accepts('image/jpeg'));
        self::assertFalse($t->accepts('image/svg+xml'));
        self::assertSame('jpg', MediaTypes::extensionOf('image/jpeg'), 'the catalogue, not the subset');
        self::assertSame('pdf', MediaTypes::extensionOf('application/pdf'));
        self::assertNull(MediaTypes::extensionOf('image/svg+xml'));
        self::assertNull(MediaTypes::extensionOf('text/html'));
        self::assertSame(MediaKind::Attachment, MediaTypes::kindOf('application/pdf'));
        self::assertSame(MediaKind::Inline, MediaTypes::kindOf('image/gif'));
        self::assertNull(MediaTypes::kindOf('text/html'));
    }

    public function test_file_name_extensions_include_the_aliases(): void
    {
        $all = new MediaTypes(['jpeg', 'png', 'webp', 'gif', 'pdf']);
        self::assertSame(
            ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'pdf' => 'application/pdf'],
            $all->fileExtensions(),
        );
        self::assertSame(['png' => 'image/png', 'pdf' => 'application/pdf'], (new MediaTypes(['pdf', 'png']))->fileExtensions());
    }

    public function test_describe(): void
    {
        $all = new MediaTypes(['jpeg', 'png', 'webp', 'gif', 'pdf']);
        self::assertSame('JPEG, PNG, WebP or GIF images, or a PDF', $all->describe(plural: true));
        self::assertSame('a JPEG, PNG, WebP or GIF image, or a PDF', $all->describe());
        self::assertSame('a PNG image', (new MediaTypes(['png']))->describe());
    }

    public function test_the_whole_catalogue(): void
    {
        $all = new MediaTypes(MediaTypes::catalogueNames());
        self::assertSame(
            'a JPEG, PNG, WebP or GIF image, a PDF, a ZIP archive, a Word document (DOCX), an Excel workbook (XLSX), a PowerPoint presentation (PPTX), an OpenDocument text (ODT), an OpenDocument spreadsheet (ODS), a CSV file, a text file, or an MP4 video',
            $all->describe(),
        );
        self::assertSame('m4v', array_search('video/mp4', array_reverse($all->fileExtensions(), true), true));
        self::assertSame('csv', MediaTypes::extensionOf('text/csv'));
        self::assertSame(MediaKind::Attachment, MediaTypes::kindOf('video/mp4'));
        foreach ($all->mimes() as $mime) {
            self::assertSame(str_starts_with($mime, 'image/') ? MediaKind::Inline : MediaKind::Attachment, MediaTypes::kindOf($mime), $mime);
        }
    }

    public function test_downloads_in_descriptions(): void
    {
        $t = new MediaTypes(['jpeg', 'pdf'], ['ifc', 'dwg']);
        self::assertSame('image/jpeg,.pdf,.ifc,.dwg', $t->accept());
        self::assertSame('application/octet-stream', $t->fileExtensions()['ifc']);
        self::assertSame('a JPEG image, a PDF, or a file ending in .ifc or .dwg', $t->describe());
    }

    public function test_accept(): void
    {
        self::assertSame('image/png,.pdf,.mp4,.m4v', (new MediaTypes(['png', 'pdf', 'mp4']))->accept());
        self::assertSame('.pdf,.csv', (new MediaTypes(['pdf', 'csv']))->accept());
    }

    public function test_describe_attachments_only(): void
    {
        self::assertSame('a PDF', (new MediaTypes(['pdf']))->describe());
        self::assertSame('a PDF', (new MediaTypes(['pdf']))->describe(plural: true));
    }

    /** The type an object is stored with, as public_html/media/.htaccess serves the file. */
    public function test_content_type_of_a_file(): void
    {
        $expected = [
            'a.jpg' => 'image/jpeg', 'a.png' => 'image/png', 'a.webp' => 'image/webp', 'a.gif' => 'image/gif',
            'a.pdf' => 'application/pdf', 'a.zip' => 'application/zip',
            'a.docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'a.xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'a.pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'a.odt' => 'application/vnd.oasis.opendocument.text', 'a.ods' => 'application/vnd.oasis.opendocument.spreadsheet',
            'a.csv' => 'text/csv; charset=utf-8', 'a.txt' => 'text/plain; charset=utf-8', 'a.mp4' => 'video/mp4',
            'x.JPG' => 'image/jpeg', 'x.jpeg' => 'image/jpeg', 'x.m4v' => 'video/mp4',
            'x.unknown' => 'application/octet-stream', 'noextension' => 'application/octet-stream',
        ];
        foreach ($expected as $name => $type) {
            self::assertSame($type, MediaTypes::contentTypeOfFile($name), $name);
        }
        self::assertSame(
            ['jpeg', 'png', 'webp', 'gif', 'pdf', 'zip', 'docx', 'xlsx', 'pptx', 'odt', 'ods', 'csv', 'txt', 'mp4'],
            MediaTypes::catalogueNames(),
            'one a.<ext> file above for every catalogue type',
        );
    }

    public function test_inline_files_are_the_four_image_types(): void
    {
        foreach (['a.jpg', 'a.jpeg', 'A.JPG', 'a.png', 'a.webp', 'a.gif', '800.webp'] as $name) {
            self::assertTrue(MediaTypes::isInlineFile($name), $name);
        }
        foreach (['a.pdf', 'a.svg', 'a.mp4', 'a.txt', 'model.ifc', 'jpg'] as $name) {
            self::assertFalse(MediaTypes::isInlineFile($name), $name);
        }
    }
}
