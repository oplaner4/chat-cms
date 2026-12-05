<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Install;

use ChatCms\Fs;
use ChatCms\Install\SeedFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SeedFileTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/chatcms-seed-' . bin2hex(random_bytes(8));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        Fs::removeTree($this->dir);
    }

    private function write(mixed $value): string
    {
        $file = $this->dir . '/seed.php';
        file_put_contents($file, '<?php return ' . var_export($value, true) . ';');
        return $file;
    }

    public function test_loads_entries_in_order(): void
    {
        $entries = [
            ['type' => 'settings', 'id' => 'settings', 'data' => ['siteName' => 'A']],
            ['type' => 'page', 'id' => 'home', 'data' => ['title' => 'Home']],
        ];
        self::assertSame($entries, SeedFile::load($this->write($entries)));
    }

    public function test_missing_file_names_it(): void
    {
        $file = $this->dir . '/nope.php';
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($file);
        SeedFile::load($file);
    }

    public function test_non_list_is_refused(): void
    {
        $file = $this->write(['a' => ['type' => 't', 'id' => 'i', 'data' => []]]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($file);
        SeedFile::load($file);
    }

    public function test_non_array_is_refused(): void
    {
        $file = $this->write('nope');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($file);
        SeedFile::load($file);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function badEntries(): iterable
    {
        yield 'no type' => [['id' => 'i', 'data' => []]];
        yield 'no id' => [['type' => 't', 'data' => []]];
        yield 'no data' => [['type' => 't', 'id' => 'i']];
        yield 'data a string' => [['type' => 't', 'id' => 'i', 'data' => 'x']];
        yield 'type not a string' => [['type' => 1, 'id' => 'i', 'data' => []]];
    }

    /** @param array<string, mixed> $entry */
    #[DataProvider('badEntries')]
    public function test_entry_without_type_id_or_data_is_refused(array $entry): void
    {
        $file = $this->write([$entry]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($file);
        SeedFile::load($file);
    }

    public function test_php_syntax_error_names_the_file(): void
    {
        $file = $this->dir . '/seed.php';
        file_put_contents($file, '<?php return [ ;');
        try {
            SeedFile::load($file);
            self::fail('A seed with a syntax error must be refused');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString($file, $e->getMessage());
            self::assertStringContainsString('PHP error', $e->getMessage());
            self::assertInstanceOf(\ParseError::class, $e->getPrevious());
        }
    }
}
