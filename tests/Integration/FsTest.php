<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration;

use ChatCms\Fs;
use PHPUnit\Framework\TestCase;

final class FsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/chatcms-fs-' . bin2hex(random_bytes(6));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        Fs::removeTree($this->root);
    }

    public function test_removes_a_nested_tree_with_dotfiles(): void
    {
        mkdir("$this->root/t/a/b", 0777, true);
        file_put_contents("$this->root/t/a/b/x.txt", 'x');
        file_put_contents("$this->root/t/.hidden", 'h');

        Fs::removeTree("$this->root/t");

        self::assertFileDoesNotExist("$this->root/t");
    }

    public function test_unlinks_symlinks_without_following_them(): void
    {
        mkdir("$this->root/outside");
        file_put_contents("$this->root/outside/keep.txt", 'keep');
        mkdir("$this->root/t");
        symlink("$this->root/outside", "$this->root/t/dir-link");
        symlink("$this->root/outside/keep.txt", "$this->root/t/file-link");

        Fs::removeTree("$this->root/t");

        self::assertFileDoesNotExist("$this->root/t");
        self::assertSame('keep', file_get_contents("$this->root/outside/keep.txt"));
    }

    public function test_a_symlink_given_directly_is_only_unlinked(): void
    {
        mkdir("$this->root/outside");
        file_put_contents("$this->root/outside/keep.txt", 'keep');
        symlink("$this->root/outside", "$this->root/link");

        Fs::removeTree("$this->root/link");

        self::assertFalse(is_link("$this->root/link"));
        self::assertFileExists("$this->root/outside/keep.txt");
    }

    public function test_removes_a_single_file_and_ignores_a_missing_path(): void
    {
        file_put_contents("$this->root/f.txt", 'f');

        Fs::removeTree("$this->root/f.txt");
        Fs::removeTree("$this->root/missing");

        self::assertFileDoesNotExist("$this->root/f.txt");
    }

    public function test_same_tree(): void
    {
        $make = function (string $name): string {
            $dir = "$this->root/$name";
            mkdir("$dir/about", 0777, true);
            file_put_contents("$dir/index.html", 'home');
            file_put_contents("$dir/about/index.html", 'about');
            file_put_contents("$dir/.htaccess", 'rules');
            return $dir;
        };
        $a = $make('a');
        self::assertTrue(Fs::sameTree($a, $make('same')));

        $changes = [
            'changed byte' => static fn (string $d) => file_put_contents("$d/about/index.html", 'abouT'),
            'extra file' => static fn (string $d) => file_put_contents("$d/more.html", ''),
            'missing file' => static fn (string $d) => unlink("$d/about/index.html"),
            'other dotfile' => static fn (string $d) => file_put_contents("$d/.htaccess", 'other'),
            'link' => static fn (string $d) => unlink("$d/index.html") && symlink("$a/index.html", "$d/index.html"),
        ];
        foreach ($changes as $what => $change) {
            $b = $make(str_replace(' ', '-', $what));
            $change($b);
            self::assertFalse(Fs::sameTree($a, $b), $what);
            self::assertFalse(Fs::sameTree($b, $a), "$what, the other way round");
        }
        self::assertFalse(Fs::sameTree($a, "$this->root/nothing"));
        symlink($a, "$this->root/linked");
        self::assertFalse(Fs::sameTree($a, "$this->root/linked"));
    }
}
