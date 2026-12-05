<?php

declare(strict_types=1);

namespace ChatCms\Tests\Support;

use PHPUnit\Framework\Assert;

/** Rules every site's Twig templates follow, for the demo theme and for the fork's own site. */
final class TemplateRules
{
    /**
     * Asserts that no template under $root turns autoescaping off or uses |raw except right after |markdown.
     * Returns the number of files under $root (templates or not).
     */
    public static function assertRawOnlyAfterMarkdown(string $root): int
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        $count = 0;
        foreach ($files as $f) {
            $count++;
            if (!str_ends_with((string) $f, '.twig')) {
                continue;
            }
            $src = (string) file_get_contents((string) $f);
            preg_match_all('/\{\{[^}]*\|\s*raw[^}]*\}\}/', $src, $m);
            foreach ($m[0] as $expr) {
                Assert::assertMatchesRegularExpression('/\|\s*markdown\s*\|\s*raw\s*\}\}$/', $expr, (string) $f);
            }
            Assert::assertStringNotContainsString('autoescape false', $src, (string) $f);
        }
        return $count;
    }
}
