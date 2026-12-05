<?php

declare(strict_types=1);

namespace ChatCms\Tests\Support;

use ChatCms\Fs;
use ChatCms\Paths;
use PHPUnit\Framework\TestCase;

/**
 * A temporary repo root with app/templates/ for the fingerprint tests, which compare the PHP fingerprint with the
 * one the scripts/css and scripts/js shell scripts print.
 */
abstract class FingerprintTestCase extends TestCase
{
    protected string $root;
    protected Paths $paths;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/chatcms-fingerprint-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/app/templates', 0777, true);
        $this->paths = new Paths($this->root . '/app', $this->root . '/data', $this->root . '/public_html');
    }

    protected function tearDown(): void
    {
        Fs::removeTree($this->root);
    }

    /** Writes $content to $rel (relative to the repo root), creating its folders. */
    protected function put(string $rel, string $content): void
    {
        $file = $this->root . '/' . $rel;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0777, true);
        }
        file_put_contents($file, $content);
    }

    /** @return iterable<string, array{string, string}> a folder name both fingerprints refuse, and what it holds */
    public static function refusedFolderNames(): iterable
    {
        yield 'backslash' => ['a\\b', 'backslashes'];
        yield 'newline' => ["a\nb", 'newlines'];
    }

    /** Like put(), but skips the test when the file system refuses the name ($holds says what it refuses). */
    protected function putOrSkip(string $rel, string $content, string $holds): void
    {
        $file = $this->root . '/' . $rel;
        if ((!is_dir(dirname($file)) && !@mkdir(dirname($file), 0777, true)) || @file_put_contents($file, $content) === false) {
            self::markTestSkipped("This file system refuses $holds in names.");
        }
    }

    /**
     * Runs `scripts/<script> --fingerprint <dir>`.
     *
     * @return array{0: int, 1: string} the exit code and the trimmed output (stdout and stderr)
     */
    protected function shellFingerprint(string $script, string $dir): array
    {
        $out = [];
        $code = 0;
        exec('sh ' . escapeshellarg(dirname(__DIR__, 2) . '/scripts/' . $script) . ' --fingerprint ' . escapeshellarg($dir) . ' 2>&1', $out, $code);
        return [$code, trim(implode("\n", $out))];
    }
}
