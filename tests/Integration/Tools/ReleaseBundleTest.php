<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Tools;

use ChatCms\Fs;
use ChatCms\Tests\Support\Process;
use ChatCms\Tools\ReleaseBundle;
use PHPUnit\Framework\TestCase;

final class ReleaseBundleTest extends TestCase
{
    private string $root;
    private string $src;
    private string $out;
    private string $zip;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/chatcms-bundle-' . bin2hex(random_bytes(6));
        $this->src = "$this->root/src";
        $this->out = "$this->root/out";
        $this->zip = "$this->root/site.zip";
        mkdir($this->src, 0777, true);
        mkdir($this->out);
        // A committed tree as git archive exports it, plus composer's app/vendor.
        foreach ([
            'app/.htaccess', 'app/config.example.php', 'app/config.php', 'app/schema.php', 'app/bin/cms',
            'app/src/Thing.php', 'app/templates/layout.html.twig', 'app/styles/site.css',
            'app/vendor/autoload.php', 'app/vendor/pkg/src/A.php', 'app/vendor/pkg/.github/workflow.yml', 'app/vendor/pkg/.gitattributes',
            'public_html/index.php', 'public_html/.htaccess', 'public_html/media/.htaccess', 'public_html/media/m_1.jpg',
            'public_html/releases/r_0001/index.html', 'data/entries/page/home/v1.json', 'tests/SomeTest.php', 'docs/superpowers/plans/plan.md',
            'docs/getting-started.md', 'docs/superpowers/specs/x.md', 'CONTRIBUTING.md',
            'scripts/release', 'scripts/deploy', 'deploy.env.example', '.github/workflows/deploy.yml',
            'README.md', 'LICENSE', '.gitignore', '.agents/skills/x/SKILL.md', 'composer.json',
        ] as $rel) {
            $this->put($rel);
        }
        chmod("$this->src/app/bin/cms", 0755);
    }

    protected function tearDown(): void
    {
        Fs::removeTree($this->root);
    }

    public function test_bundle_holds_only_what_goes_onto_the_server(): void
    {
        ReleaseBundle::assemble($this->src, $this->out);
        ReleaseBundle::zip($this->out, $this->zip);

        self::assertSame([
            'LICENSE', 'README.md', 'app/', 'app/.htaccess', 'app/bin/', 'app/bin/cms', 'app/config.example.php',
            'app/schema.php', 'app/src/', 'app/src/Thing.php', 'app/styles/', 'app/styles/site.css', 'app/templates/',
            'app/templates/layout.html.twig', 'app/vendor/', 'app/vendor/autoload.php', 'app/vendor/pkg/',
            'app/vendor/pkg/src/', 'app/vendor/pkg/src/A.php', 'docs/', 'docs/getting-started.md', 'public_html/', 'public_html/.htaccess',
            'public_html/index.php', 'public_html/media/', 'public_html/media/.htaccess',
        ], array_keys($this->entries()));
    }

    public function test_bundle_ships_the_island_sources_and_built_files_but_no_node_tooling(): void
    {
        foreach (['app/islands/main.tsx', 'app/templates/islands.js', 'app/templates/islands.css', 'package.json', 'pnpm-lock.yaml', 'node_modules/react/index.js'] as $rel) {
            $this->put($rel);
        }

        ReleaseBundle::assemble($this->src, $this->out);
        ReleaseBundle::zip($this->out, $this->zip);

        $names = array_keys($this->entries());
        foreach (['app/islands/main.tsx', 'app/templates/islands.js', 'app/templates/islands.css'] as $rel) {
            self::assertContains($rel, $names);
        }
        foreach ($names as $name) {
            self::assertDoesNotMatchRegularExpression('#(^|/)(package\.json|pnpm-lock\.yaml|node_modules/)#', $name);
        }
    }

    public function test_a_source_without_docs_still_builds(): void
    {
        Fs::removeTree("$this->src/docs");

        ReleaseBundle::assemble($this->src, $this->out);
        ReleaseBundle::zip($this->out, $this->zip);

        self::assertArrayNotHasKey('docs/', $this->entries());
        self::assertArrayHasKey('README.md', $this->entries());
    }

    public function test_file_modes_keep_the_cli_executable(): void
    {
        ReleaseBundle::assemble($this->src, $this->out);
        ReleaseBundle::zip($this->out, $this->zip);

        $modes = $this->entries();
        self::assertSame(0100755, $modes['app/bin/cms']);
        self::assertSame(0100644, $modes['app/schema.php']);
        self::assertSame(040755, $modes['app/']);
        self::assertSame('x app/src/Thing.php', $this->read('app/src/Thing.php'));
    }

    public function test_a_symlink_in_the_shipped_tree_stops_the_build(): void
    {
        symlink("$this->src/data", "$this->src/app/data-link");

        try {
            ReleaseBundle::assemble($this->src, $this->out);
            self::fail('expected an exception');
        } catch (\RuntimeException $e) {
            self::assertSame('Symlink in the bundle: app/data-link', $e->getMessage());
        }
        self::assertFileDoesNotExist($this->zip);
    }

    public function test_missing_required_file_stops_the_build(): void
    {
        unlink("$this->src/public_html/.htaccess");

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Missing in the release source: public_html/.htaccess');
        ReleaseBundle::assemble($this->src, $this->out);
    }

    public function test_never_overwrites_an_existing_zip(): void
    {
        ReleaseBundle::assemble($this->src, $this->out);
        file_put_contents($this->zip, 'old');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Cannot create $this->zip");
        try {
            ReleaseBundle::zip($this->out, $this->zip);
        } finally {
            self::assertSame('old', file_get_contents($this->zip));
        }
    }

    public function test_cli_without_a_zip_file_fills_only_the_folder(): void
    {
        [$code, , $err] = $this->cli($this->src, $this->out);

        self::assertSame(0, $code, $err);
        self::assertFileDoesNotExist($this->zip);
        self::assertSame(0755, fileperms("$this->out/app/bin/cms") & 0777);
        self::assertFileExists("$this->out/public_html/media/.htaccess");
        self::assertFileDoesNotExist("$this->out/app/config.php");
        self::assertDirectoryDoesNotExist("$this->out/data");
    }

    public function test_cli_with_a_zip_file_writes_the_zip(): void
    {
        [$code, , $err] = $this->cli($this->src, $this->out, $this->zip);

        self::assertSame(0, $code, $err);
        self::assertArrayHasKey('app/bin/cms', $this->entries());
    }

    public function test_cli_refuses_wrong_arguments(): void
    {
        [$code, , $err] = $this->cli($this->src);

        self::assertSame(2, $code);
        self::assertStringContainsString('usage:', $err);
    }

    /** @return array{int, string, string} */
    private function cli(string ...$args): array
    {
        return Process::run([PHP_BINARY, __DIR__ . '/../../../tools/release-bundle.php', ...$args], $this->root, []);
    }

    private function put(string $rel): void
    {
        $path = "$this->src/$rel";
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, "x $rel");
        chmod($path, 0644);
    }

    /** @return array<string, int> entry name => Unix mode, in zip order */
    private function entries(): array
    {
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($this->zip));
        $out = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $zip->getExternalAttributesIndex($i, $os, $attr);
            $out[(string) $zip->getNameIndex($i)] = $attr >> 16;
        }
        $zip->close();
        return $out;
    }

    private function read(string $name): string
    {
        $zip = new \ZipArchive();
        $zip->open($this->zip);
        $content = (string) $zip->getFromName($name);
        $zip->close();
        return $content;
    }
}
