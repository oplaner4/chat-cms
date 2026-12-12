<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Media\S3;

use ChatCms\Media\S3\ChunkStream;
use PHPUnit\Framework\TestCase;

final class ChunkStreamTest extends TestCase
{
    public function test_reads_across_chunks(): void
    {
        $chunks = (static function (): \Generator {
            yield 'ab';
            yield 'cde';
            yield 'f';
        })();
        $s = new ChunkStream($chunks, 6);

        self::assertSame(6, $s->getSize());
        self::assertTrue($s->isReadable());
        self::assertFalse($s->eof());
        self::assertSame('abcd', $s->read(4));
        self::assertSame(4, $s->tell());
        self::assertSame('ef', $s->read(4));
        self::assertTrue($s->eof());
        self::assertSame('', $s->read(4));
    }

    public function test_empty(): void
    {
        $s = new ChunkStream([], 0);
        self::assertTrue($s->eof());
        self::assertSame('', $s->read(8192));
        self::assertSame('', (string) new ChunkStream(['', ''], null));
        self::assertSame('xy', (new ChunkStream(['', 'x', '', 'y'], null))->getContents());
    }

    public function test_not_seekable_or_writable(): void
    {
        $s = new ChunkStream(['abc'], 3);
        self::assertFalse($s->isSeekable());
        self::assertFalse($s->isWritable());
        foreach ([static fn () => $s->seek(0), static fn () => $s->rewind(), static fn () => $s->write('x')] as $call) {
            try {
                $call();
                self::fail('expected an exception');
            } catch (\RuntimeException) {
                // expected
            }
        }
        $s->close();
        self::assertFalse($s->isReadable());
    }
}
