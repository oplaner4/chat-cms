<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Media;

use ChatCms\Error\MediaRejected;
use ChatCms\Media\Intake;
use Nyholm\Psr7\Stream;
use PHPUnit\Framework\TestCase;

final class IntakeTest extends TestCase
{
    private const int MIB = 1048576;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/chatcms-intake-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            unlink($f);
        }
        rmdir($this->dir);
    }

    private function rejected(callable $run): MediaRejected
    {
        try {
            $run();
        } catch (MediaRejected $e) {
            self::assertSame([], glob($this->dir . '/*'), 'nothing may be left behind');
            return $e;
        }
        self::fail('expected MediaRejected');
    }

    public function test_writes_and_hashes(): void
    {
        $bytes = random_bytes(3 * self::MIB + 17);
        $r = (new Intake())->write(Stream::create($bytes), "$this->dir/in", 10 * self::MIB);
        self::assertSame(['size' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'md5' => hash('md5', $bytes)], $r);
        self::assertSame($bytes, file_get_contents("$this->dir/in"));
    }

    public function test_body_above_the_limit(): void
    {
        $e = $this->rejected(fn () => (new Intake())->write(Stream::create(str_repeat('a', 1001)), "$this->dir/in", 1000));
        self::assertSame('too_large', $e->reason);
        self::assertStringContainsString('1000 bytes', $e->getMessage());
    }

    public function test_body_at_the_limit_is_kept(): void
    {
        $r = (new Intake())->write(Stream::create(str_repeat('a', 1000)), "$this->dir/in", 1000);
        self::assertSame(1000, $r['size']);
    }

    public function test_body_shorter_than_declared(): void
    {
        $e = $this->rejected(fn () => (new Intake())->write(Stream::create(str_repeat('a', 100)), "$this->dir/in", 1000, 200));
        self::assertSame('empty', $e->reason);
        self::assertSame('The file did not arrive completely. Please try again.', $e->getMessage());
    }

    public function test_body_longer_than_declared(): void
    {
        $e = $this->rejected(fn () => (new Intake())->write(Stream::create(str_repeat('a', 300)), "$this->dir/in", 1000, 200));
        self::assertSame('empty', $e->reason);
        self::assertSame('The file did not arrive completely. Please try again.', $e->getMessage());
    }

    public function test_empty_body(): void
    {
        $r = (new Intake())->write(Stream::create(''), "$this->dir/in", 1000);
        self::assertSame(['size' => 0, 'sha256' => hash('sha256', ''), 'md5' => hash('md5', '')], $r);
        self::assertFileExists("$this->dir/in");
    }

    public function test_unwritable_target(): void
    {
        file_put_contents("$this->dir/plain", 'x');
        try {
            (new Intake())->write(Stream::create('abc'), "$this->dir/plain/in", 1000);
            self::fail('expected RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertSame('Could not write the upload to disk', $e->getMessage());
        }
        self::assertSame(['plain'], array_map('basename', glob($this->dir . '/*') ?: []));
    }

    /** @return array<string,array{int,int}> seconds per chunk, expected calls */
    public static function paces(): array
    {
        return ['slow chunks report each time' => [31, 3], 'fast chunks never report' => [1, 0]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('paces')]
    public function test_progress_is_reported_sparingly(int $step, int $expected): void
    {
        $now = 1000;
        $intake = new Intake(static function () use (&$now, $step): int {
            return $now += $step;
        });
        $calls = 0;
        $chunks = $expected === 0 ? 10 : 3;
        $intake->write(Stream::create(str_repeat('a', $chunks * self::MIB)), "$this->dir/in", 20 * self::MIB, null, function () use (&$calls): void {
            $calls++;
        });
        self::assertSame($expected, $calls);
    }
}
