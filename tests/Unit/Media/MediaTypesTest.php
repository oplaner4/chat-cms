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
        self::assertSame(['jpeg', 'png', 'webp', 'gif', 'pdf'], MediaTypes::catalogueNames());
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
        $all = new MediaTypes(MediaTypes::catalogueNames());
        self::assertSame(
            ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'pdf' => 'application/pdf'],
            $all->fileExtensions(),
        );
        self::assertSame(['png' => 'image/png', 'pdf' => 'application/pdf'], (new MediaTypes(['pdf', 'png']))->fileExtensions());
    }

    public function test_describe(): void
    {
        $all = new MediaTypes(MediaTypes::catalogueNames());
        self::assertSame('JPEG, PNG, WebP or GIF images, or a PDF', $all->describe(plural: true));
        self::assertSame('a JPEG, PNG, WebP or GIF image, or a PDF', $all->describe());
        self::assertSame('a PNG image', (new MediaTypes(['png']))->describe());
    }

    public function test_describe_attachments_only(): void
    {
        self::assertSame('a PDF', (new MediaTypes(['pdf']))->describe());
        self::assertSame('a PDF', (new MediaTypes(['pdf']))->describe(plural: true));
    }
}
