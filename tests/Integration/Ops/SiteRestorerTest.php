<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Ops;

use ChatCms\App;
use ChatCms\Auth\AuthStore;
use ChatCms\Config;
use ChatCms\Ops\Export\SiteExporter;
use ChatCms\Ops\Export\SiteRestorer;
use ChatCms\Tests\Support\Actors;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\McpHarness;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class SiteRestorerTest extends TestCase
{
    /** @var list<TempSite|McpHarness> */
    private array $cleanup = [];
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/chatcms-zips-' . bin2hex(random_bytes(6));
        mkdir($this->tmp);
    }

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $c) {
            $c->destroy();
        }
        foreach (glob($this->tmp . '/*') ?: [] as $f) {
            unlink($f);
        }
        rmdir($this->tmp);
    }

    /** @param array<string, string|array{string, int}> $entries name => content, or [content, unix mode] for a Unix mode */
    private function zip(array $entries, bool $manifest = true): string
    {
        $file = $this->tmp . '/' . bin2hex(random_bytes(4)) . '.zip';
        $z = new \ZipArchive();
        self::assertTrue($z->open($file, \ZipArchive::CREATE));
        if ($manifest) {
            $z->addFromString('manifest.json', '{"created_at":"2026-12-03T10:00:00Z","release":"r_0001","media_included":false}');
        }
        foreach ($entries as $name => $content) {
            [$data, $mode] = is_array($content) ? $content : [$content, null];
            self::assertTrue($z->addFromString($name, $data));
            if ($mode !== null) {
                self::assertTrue($z->setExternalAttributesName($name, \ZipArchive::OPSYS_UNIX, $mode << 16));
            }
        }
        self::assertTrue($z->close());
        return $file;
    }

    /** @return list<string> every path under $root, recursively */
    private static function listing(string $root): array
    {
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $f) {
            $out[] = substr((string) $f, strlen($root));
        }
        sort($out);
        return $out;
    }

    public function test_restore_rejects_crafted_zip(): void   // Review Focus 4
    {
        $site = TempSite::createFromShipped();
        $this->cleanup[] = $site;
        $before = self::listing($site->root());
        $restorer = new SiteRestorer($site->paths);
        $valid = ['data/installed' => "x\n", 'data/entries/page/home/v1.json' => '{}'];
        // label => [entries, the reason the error names]
        $crafted = [
            'parent' => [['../x' => 'x'], 'unsafe name'],
            'absolute' => [['/etc/x' => 'x'], 'unsafe name'],
            'dotdot inside' => [['data/../../x' => 'x'], 'unsafe name'],
            'dot segment' => [['data/./x' => 'x'], 'unsafe name'],
            'other prefix' => [['other/x' => 'x'], 'outside data/ and media/'],
            'backslash' => [['data\\..\\..\\x' => 'x'], 'unsafe name'],
            'drive' => [['C:/x' => 'x'], 'unsafe name'],
            'symlink' => [['data/entries/link' => ['/etc/passwd', 0120777]], 'link'],
            'secret folder' => [['data/auth/keys/private.key' => 'x'], 'never holds'],
            'staging' => [['media/.staging/a' => 'x'], 'never holds'],
            'media dotfile' => [['media/.htaccess' => 'php_flag engine on'], 'never holds'],
        ];
        foreach ($crafted as $label => [$bad, $reason]) {
            $zip = $this->zip($valid + $bad);
            try {
                $restorer->restore($zip);
                self::fail("$label: accepted");
            } catch (\RuntimeException $e) {
                self::assertStringContainsString($reason, $e->getMessage(), $label);
                self::assertStringNotContainsString($site->root(), $e->getMessage(), $label);
            }
            self::assertSame($before, self::listing($site->root()), "$label: something was written");
            self::assertFileDoesNotExist(dirname($site->root()) . '/x', $label);
        }

        // Not a backup at all: no manifest.json, not a zip.
        $this->expectExceptionMessageMatches('/backup/i');
        try {
            $restorer->restore($this->zip($valid, manifest: false));
        } finally {
            self::assertSame($before, self::listing($site->root()));
        }
    }

    public function test_not_a_zip_is_refused(): void
    {
        $site = TempSite::createFromShipped();
        $this->cleanup[] = $site;
        file_put_contents($this->tmp . '/nope.zip', 'not a zip');
        $this->expectException(\RuntimeException::class);
        (new SiteRestorer($site->paths))->restore($this->tmp . '/nope.zip');
    }

    public function test_restore_round_trip(): void
    {
        $h = McpHarness::create();
        $this->cleanup[] = $h;
        $app = $h->app;
        $p = $app->paths;
        // Some content after the install, and a media file.
        $saved = $h->call('save_entry', ['type' => 'page', 'id' => 'contact', 'data' => ['title' => 'Contact', 'slug' => 'contact', 'description' => 'Write to us', 'blocks' => []]]);
        self::assertFalse($saved['is_error'], $saved['text']);
        mkdir($p->media() . '/m_000000000001', 0777, true);
        file_put_contents($p->media() . '/m_000000000001/original.png', 'png bytes');
        $revision = $app->manifests->draft()->revision;
        $entries = $app->manifests->draft()->entries;
        self::assertArrayHasKey('page/contact', $entries);

        $built = (new SiteExporter($app, new AuthStore($p, $app->clock), $app->clock))->build();
        $zip = $this->tmp . '/backup.zip';
        rename("$p->data/exports/" . $built['file'], $zip);

        // Restore over the installed site without --replace: refused, nothing changed.
        $restorer = new SiteRestorer($p);
        try {
            $restorer->restore($zip);
            self::fail('restored over an installed site');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('installed', $e->getMessage());
        }

        // Wipe data/ (but keep the sign-in keys, which a backup never holds) and media/, as on a new host.
        $keep = "$p->data/auth/keep.txt";
        mkdir(dirname($keep), 0777, true);
        file_put_contents($keep, 'kept');
        foreach (['entries', 'releases', 'installed', 'preview', 'cache'] as $rel) {
            exec('rm -rf ' . escapeshellarg("$p->data/$rel"));
        }
        foreach (glob("$p->data/audit-*.log") ?: [] as $f) {
            unlink($f);
        }
        exec('rm -rf ' . escapeshellarg($p->media()));
        exec('rm -rf ' . escapeshellarg($p->public . '/releases'));

        $restorer->restore($zip);
        self::assertFileExists("$p->data/installed");
        self::assertSame('kept', file_get_contents($keep));
        self::assertSame('png bytes', file_get_contents($p->media() . '/m_000000000001/original.png'));
        self::assertSame([], glob("$p->data/*.tmp.*") ?: []);

        $fresh = App::boot($p, Config::fromFile($p->app . '/config.php'), new FixedClock('2026-12-03T11:00:00Z'));
        self::assertSame($revision, $fresh->manifests->draft()->revision);
        self::assertEquals($entries, $fresh->manifests->draft()->entries);
        self::assertSame('Contact', $fresh->draft->get('page', 'contact')->data['title']);
        self::assertSame('r_0001', $fresh->manifests->currentId());

        // The rendered release is not in the backup: rerender brings the live site back.
        $release = $fresh->releases->rerender(Actors::publisher());
        self::assertFileExists($p->rendered($release->id) . '/index.html');
        self::assertSame($release->id, $fresh->live->liveId());

        // With --replace over the installed site: content goes back to the backup's.
        $saved = $h->call('save_entry', ['type' => 'page', 'id' => 'later', 'data' => ['title' => 'Later', 'slug' => 'later', 'description' => 'Later', 'blocks' => []]]);
        self::assertFalse($saved['is_error'], $saved['text']);
        self::assertArrayHasKey('page/later', $app->manifests->draft()->entries);
        $restorer->restore($zip, true);
        self::assertEquals($entries, $app->manifests->draft()->entries);
        self::assertFalse(is_dir("$p->data/entries/page/later"));
        self::assertSame('kept', file_get_contents($keep));
    }
}
