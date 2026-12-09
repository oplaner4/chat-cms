<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Media;

use ChatCms\Media\MediaTypes;
use PHPUnit\Framework\TestCase;

final class MediaTypesTest extends TestCase
{
    public function test_the_accepted_types_and_their_stored_extensions(): void
    {
        self::assertSame(['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'application/pdf'], MediaTypes::mimes());
        self::assertSame('jpg', MediaTypes::extension('image/jpeg'));
        self::assertSame('pdf', MediaTypes::extension('application/pdf'));
        self::assertNull(MediaTypes::extension('image/svg+xml'));
        self::assertNull(MediaTypes::extension('text/html'));
    }

    public function test_file_name_extensions_include_the_aliases(): void
    {
        self::assertSame(
            ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'pdf' => 'application/pdf'],
            MediaTypes::fileExtensions(),
        );
    }

    public function test_descriptions_for_people(): void
    {
        self::assertSame('JPEG, PNG, WebP or GIF images, or a PDF', MediaTypes::describe(plural: true));
        self::assertSame('a JPEG, PNG, WebP or GIF image, or a PDF', MediaTypes::describe());
    }
}
