<?php

declare(strict_types=1);

namespace ChatCms\Tests\Support;

use ChatCms\Media\ByteSource;

/**
 * The contract every ByteSource keeps, as cases a test runs against its own sources. `$make` turns bytes into a
 * fresh source over them.
 */
trait ByteSourceCases
{
    /** @param \Closure(string): ByteSource $make */
    private function assertReadsLikeAFile(\Closure $make): void
    {
        $this->caseSize($make);
        $this->caseReadsARange($make);
        $this->caseShortReadAtTheEnd($make);
        $this->caseNegativeIsRefused($make);
    }

    /** @param \Closure(string): ByteSource $make */
    private function caseSize(\Closure $make): void
    {
        self::assertSame(6, $make('abcdef')->size());
        self::assertSame(0, $make('')->size());
    }

    /** @param \Closure(string): ByteSource $make */
    private function caseReadsARange(\Closure $make): void
    {
        self::assertSame('cde', $make('abcdef')->read(2, 3));
    }

    /** @param \Closure(string): ByteSource $make */
    private function caseShortReadAtTheEnd(\Closure $make): void
    {
        $source = $make('abcdef');
        self::assertSame('ef', $source->read(4, 10));
        self::assertSame('', $source->read(6, 1));
        self::assertSame('', $source->read(100, 1));
    }

    /** @param \Closure(string): ByteSource $make */
    private function caseNegativeIsRefused(\Closure $make): void
    {
        $source = $make('abcdef');
        $refused = 0;
        foreach ([[-1, 1], [0, -1]] as [$offset, $length]) {
            try {
                $source->read($offset, $length);
            } catch (\InvalidArgumentException) {
                $refused++;
            }
        }
        self::assertSame(2, $refused, 'a negative offset and a negative length are refused');
    }
}
