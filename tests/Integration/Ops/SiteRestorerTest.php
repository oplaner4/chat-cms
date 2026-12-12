<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Ops;

use ChatCms\App;
use ChatCms\Auth\AuthStore;
use ChatCms\Config;
use ChatCms\Install\Installer;
use ChatCms\Media\S3\StorageConfig;
use ChatCms\Media\S3\StorageError;
use ChatCms\Ops\Export\SiteExporter;
use ChatCms\Ops\Export\RestoreResult;
use ChatCms\Ops\Export\SiteRestorer;
use ChatCms\Tests\Support\Actors;
use ChatCms\Tests\Support\FakeBucket;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\McpHarness;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class SiteRestorerTest extends TestCase
{
    private const string MANIFEST = '{"created_at":"2026-12-03T10:00:00Z","release":"r_0001","media_included":false}';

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

    /** The RuntimeException $fn throws (PHPUnit's own failures are RuntimeExceptions too, so this stays outside the try). */
    private static function refusal(\Closure $fn, string $label): \RuntimeException
    {
        try {
            $fn();
        } catch (\PHPUnit\Framework\Exception $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            return $e;
        }
        self::fail("$label: accepted");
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
        $site = $this->demoSite();
        $before = self::listing($site->root());
        $restorer = new SiteRestorer($site->paths);
        $valid = ['data/installed' => "x\n", 'data/entries/page/home/v1.json' => '{}'];
        // label => [entries, the reason the error names]
        $crafted = [
            'parent' => [['../x' => 'x'], 'unsafe name'],
            'absolute' => [['/etc/x' => 'x'], 'unsafe name'],
            'dotdot inside' => [['data/../../x' => 'x'], 'unsafe name'],
            'dot segment' => [['data/./x' => 'x'], 'unsafe name'],
            'other prefix' => [['other/x' => 'x'], 'outside data/, media/ and files/'],
            'backslash' => [['data\\..\\..\\x' => 'x'], 'unsafe name'],
            'drive' => [['C:/x' => 'x'], 'unsafe name'],
            'symlink' => [['data/entries/link' => ['/etc/passwd', 0120777]], 'link'],
            'secret folder' => [['data/auth/keys/private.key' => 'x'], 'never holds'],
            'staging' => [['media/.staging/a' => 'x'], 'never holds'],
            'media dotfile' => [['media/.htaccess' => 'php_flag engine on'], 'never holds'],
            // data/ may sit under the web root: its deny-all .htaccess stays the site's, and nothing executable gets in.
            'data htaccess' => [['data/.htaccess' => 'Require all granted'], 'never holds'],
            'data dot folder' => [['data/entries/.hidden/v1.json' => '{}'], 'never holds'],
            'data php' => [['data/x.php' => '<?php echo 1;'], 'never holds'],
            'data nested phtml' => [['data/entries/page/x.phtml' => '<?php echo 1;'], 'never holds'],
            'data other extension' => [['data/entries/page/home/v2.json.phar' => 'x'], 'never holds'],
            // Private downloads: files/<media id>/<stored name> only.
            'files php' => [['files/m_000000000001/x.php' => '<?php echo 1;'], 'never holds'],
            'files uppercase' => [['files/m_000000000001/X.ifc' => 'x'], 'never holds'],
            'files bad id' => [['files/notanid/a.ifc' => 'x'], 'never holds'],
            'files nested' => [['files/m_000000000001/a/b.ifc' => 'x'], 'never holds'],
            'files loose' => [['files/a.ifc' => 'x'], 'never holds'],
            'files folder in folder' => [['files/m_000000000001/sub/' => null], 'never holds'],
            'data files' => [['data/files/m_000000000001/a.ifc' => 'x'], 'never holds'],
            // A file that is also a folder of another entry: found before anything is written.
            'file and folder' => [['media/m_000000000001' => 'x', 'media/m_000000000001/original.png' => 'y'], 'both a file and a folder'],
            'data file and folder' => [['data/entries/page' => 'x'], 'both a file and a folder'],
        ];
        foreach ($crafted as $label => [$bad, $reason]) {
            $zip = $this->zip($valid + $bad);
            $e = self::refusal(static fn () => $restorer->restore($zip), $label);
            self::assertStringContainsString($reason, $e->getMessage(), $label);
            self::assertStringNotContainsString($site->root(), $e->getMessage(), $label);
            self::assertSame($before, self::listing($site->root()), "$label: something was written");
            self::assertFileDoesNotExist(dirname($site->root()) . '/x', $label);
        }

        // Not a backup at all: no manifest.json, not a zip.
        $this->expectExceptionMessageMatches('/backup/i');
        try {
            $restorer->restore($this->zip($valid, manifest: null));
        } finally {
            self::assertSame($before, self::listing($site->root()));
        }
    }

    /** Characterization: the exact message, and which check wins when an entry breaks several. */
    public function test_validation_messages_and_order(): void
    {
        $site = $this->demoSite();
        $before = self::listing($site->root());
        $restorer = new SiteRestorer($site->paths);
        $valid = ['data/installed' => "x\n"];
        $long = 'other/' . str_repeat('a', 300);
        $cases = [
            'empty' => [['/' => ''], 'The backup has an entry with an unsafe name: /'],
            'empty segment' => [['data//x' => 'x'], 'The backup has an entry with an unsafe name: data//x'],
            'unsafe before outside' => [['other/../x' => 'x'], 'The backup has an entry with an unsafe name: other/../x'],
            'manifest folder' => [['manifest.json/' => null], 'The backup has an entry outside data/, media/ and files/: manifest.json/'],
            'nested manifest' => [['x/manifest.json' => 'x'], 'The backup has an entry outside data/, media/ and files/: x/manifest.json'],
            'long name' => [[$long => 'x'], 'The backup has an entry outside data/, media/ and files/: ' . substr($long, 0, 200) . '…'],
            'outside before link' => [['other/x' => ['x', 0120777]], 'The backup has an entry outside data/, media/ and files/: other/x'],
            'excluded folder' => [['data/locks/' => null], 'The backup has an entry a backup never holds: data/locks/'],
            'data temp' => [['data/entries/a.tmp.json' => 'x'], 'The backup has an entry a backup never holds: data/entries/a.tmp.json'],
            'media temp' => [['media/m_000000000001/a.tmp.png' => 'x'], 'The backup has an entry a backup never holds: media/m_000000000001/a.tmp.png'],
            'media nested dot' => [['media/m_000000000001/.git/x' => 'x'], 'The backup has an entry a backup never holds: media/m_000000000001/.git/x'],
            'never holds before link' => [['data/auth/x' => ['x', 0120777]], 'The backup has an entry a backup never holds: data/auth/x'],
            'symlink' => [['media/m_000000000001/l.png' => ['x', 0120777]], 'The backup has a link or special file: media/m_000000000001/l.png'],
            'fifo' => [['media/m_000000000001/f.png' => ['x', 0010644]], 'The backup has a link or special file: media/m_000000000001/f.png'],
            'folder marked as file' => [['media/m_000000000002/' => [null, 0100644]], 'The backup has a link or special file: media/m_000000000002/'],
            'file marked as folder' => [['media/m_000000000003/a.png' => ['x', 0040755]], 'The backup has a link or special file: media/m_000000000003/a.png'],
            'link before clash' => [['media/m_000000000001' => 'x', 'media/m_000000000001/a.png' => ['x', 0120777]], 'The backup has a link or special file: media/m_000000000001/a.png'],
            'folder entry clash' => [['media/m_000000000001' => 'x', 'media/m_000000000001/' => null], 'The backup has a path that is both a file and a folder: media/m_000000000001'],
        ];
        foreach ($cases as $label => [$bad, $message]) {
            $e = self::refusal(fn () => $restorer->restore($this->zip($valid + $bad, '{}')), $label);
            self::assertSame($message, $e->getMessage(), $label);
            self::assertSame($before, self::listing($site->root()), "$label: something was written");
        }
        $e = self::refusal(fn () => $restorer->restore($this->zip(['media/m_000000000001' => 'x', 'media/m_000000000001/a.png' => 'y'], manifest: null)), 'clash before manifest');
        self::assertSame('The backup has a path that is both a file and a folder: media/m_000000000001', $e->getMessage());
        $e = self::refusal(fn () => $restorer->restore($this->zip(['data/' => null, 'media/' => null, 'data' => 'x'], manifest: null)), 'no manifest');
        self::assertSame('The file is not a chat-cms backup (no manifest.json).', $e->getMessage());
    }

    /**
     * A backup zip with $manifest as manifest.json (none when null) and $entries: name => content, null for a folder
     * entry, or [content, Unix mode].
     *
     * @param array<string, string|null|array{?string, int}> $entries
     */
    private function zip(array $entries, ?string $manifest = self::MANIFEST): string
    {
        $file = $this->tmp . '/' . bin2hex(random_bytes(4)) . '.zip';
        $z = new \ZipArchive();
        self::assertTrue($z->open($file, \ZipArchive::CREATE));
        if ($manifest !== null) {
            $z->addFromString('manifest.json', $manifest);
        }
        foreach ($entries as $name => $content) {
            [$data, $mode] = is_array($content) ? $content : [$content, null];
            $name = (string) $name;
            self::assertTrue($data === null ? $z->addEmptyDir(rtrim($name, '/')) : $z->addFromString($name, $data), $name);
            $stored = $data === null ? rtrim($name, '/') . '/' : $name;
            if ($mode !== null) {
                self::assertTrue($z->setExternalAttributesName($stored, \ZipArchive::OPSYS_UNIX, $mode << 16));
            }
        }
        self::assertTrue($z->close());
        return $file;
    }

    /** A demo site, destroyed after the test. */
    private function demoSite(): TempSite
    {
        $site = TempSite::createDemo();
        $this->cleanup[] = $site;
        return $site;
    }

    public function test_not_a_zip_is_refused(): void
    {
        $site = $this->demoSite();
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
        mkdir($p->files() . '/m_000000000002', 0777, true);
        file_put_contents($p->files() . '/m_000000000002/model.ifc', 'ifc bytes');
        $revision = $app->manifests->draft()->revision;
        $entries = $app->manifests->draft()->entries;
        self::assertArrayHasKey('page/contact', $entries);

        $built = (new SiteExporter($app->paths, $app->config, $app->manifests, new AuthStore($p, $app->clock), $app->clock))->build();
        $zip = $this->tmp . '/backup.zip';
        rename("$p->data/exports/" . $built['file'], $zip);

        // Restore over the installed site without --replace: refused, nothing changed.
        $restorer = new SiteRestorer($p);
        self::assertStringContainsString('installed', self::refusal(static fn () => $restorer->restore($zip), 'over an installed site')->getMessage());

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
        unlink("$p->data/.htaccess");
        exec('rm -rf ' . escapeshellarg($p->media()));
        exec('rm -rf ' . escapeshellarg($p->files()));
        exec('rm -rf ' . escapeshellarg($p->public . '/releases'));

        $restorer->restore($zip);
        self::assertSame('ifc bytes', file_get_contents($p->files() . '/m_000000000002/model.ifc'));
        self::assertFileExists("$p->data/installed");
        // The backup holds no .htaccess; a site without one gets the deny-all.
        self::assertSame(Installer::DENY_ALL, file_get_contents("$p->data/.htaccess"));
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
        file_put_contents("$p->data/.htaccess", "# the site's own\n" . Installer::DENY_ALL);
        $restorer->restore($zip, true);
        self::assertSame("# the site's own\n" . Installer::DENY_ALL, file_get_contents("$p->data/.htaccess"));
        self::assertEquals($entries, $app->manifests->draft()->entries);
        self::assertFalse(is_dir("$p->data/entries/page/later"));
        self::assertSame('kept', file_get_contents($keep));
    }

    /** @return array<string, string> path => sha1 of every file and folder under data/ but locks/ (the restore takes its locks) */
    private static function snapshot(string $data): array
    {
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($data, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $f) {
            $rel = substr((string) $f, strlen($data));
            if (!str_starts_with($rel, '/locks')) {
                $out[$rel] = $f->isDir() ? 'dir' : sha1_file((string) $f);
            }
        }
        ksort($out);
        return $out;
    }

    /** An installed site with one more entry than its backup; returns [harness, zip]. */
    private function siteWithBackup(): array
    {
        $h = McpHarness::create();
        $this->cleanup[] = $h;
        $app = $h->app;
        $built = (new SiteExporter($app->paths, $app->config, $app->manifests, new AuthStore($app->paths, $app->clock), $app->clock))->build();
        $zip = $this->tmp . '/backup.zip';
        rename($app->paths->data . '/exports/' . $built['file'], $zip);
        $saved = $h->call('save_entry', ['type' => 'page', 'id' => 'later', 'data' => ['title' => 'Later', 'slug' => 'later', 'description' => 'Later', 'blocks' => []]]);
        self::assertFalse($saved['is_error'], $saved['text']);
        return [$h, $zip];
    }

    public function test_restore_keeps_private_files_when_left_out(): void
    {
        [$h, $zip] = $this->siteWithBackup();   // a backup without files/ entries, as one made before private downloads
        $p = $h->app->paths;
        mkdir($p->files() . '/m_000000000001', 0777, true);
        file_put_contents($p->files() . '/m_000000000001/a.ifc', 'kept ifc');
        (new SiteRestorer($p))->restore($zip, true);
        self::assertSame('kept ifc', file_get_contents($p->files() . '/m_000000000001/a.ifc'));
        // A backup with files/ adds to the site's own.
        $zip2 = $this->zip(['data/installed' => "x\n", 'files/m_000000000003/b.ifc' => 'new ifc']);
        (new SiteRestorer($p))->restore($zip2, true);
        self::assertSame('kept ifc', file_get_contents($p->files() . '/m_000000000001/a.ifc'));
        self::assertSame('new ifc', file_get_contents($p->files() . '/m_000000000003/b.ifc'));
    }

    public function test_private_file_with_a_catalogue_extension_round_trips(): void
    {
        $h = McpHarness::create();
        $this->cleanup[] = $h;
        $app = $h->app;
        $p = $app->paths;
        mkdir($p->files() . '/m_000000000004', 0777, true);
        file_put_contents($p->files() . '/m_000000000004/a.pdf', 'private pdf');
        $built = (new SiteExporter($app->paths, $app->config, $app->manifests, new AuthStore($p, $app->clock), $app->clock))->build();
        $zip = $this->tmp . '/backup.zip';
        rename($p->data . '/exports/' . $built['file'], $zip);
        unlink($p->files() . '/m_000000000004/a.pdf');

        (new SiteRestorer($p))->restore($zip, true);
        self::assertSame('private pdf', file_get_contents($p->files() . '/m_000000000004/a.pdf'));

        $bad = $this->zip(['data/installed' => "x\n", 'files/m_000000000004/x.php' => '<?php']);
        self::assertStringContainsString('never holds', self::refusal(static fn () => (new SiteRestorer($p))->restore($bad, true), 'x.php')->getMessage());
    }

    public function test_failed_swap_keeps_private_files(): void
    {
        [$h, $zip] = $this->siteWithBackup();
        $p = $h->app->paths;
        mkdir($p->files() . '/m_000000000001', 0777, true);
        file_put_contents($p->files() . '/m_000000000001/a.ifc', 'kept ifc');
        $failing = new SiteRestorer($p, static fn (string $from, string $to): bool => false);
        self::refusal(static fn () => $failing->restore($zip, true), 'failed swap');
        self::assertSame('kept ifc', file_get_contents($p->files() . '/m_000000000001/a.ifc'));
    }

    public function test_restore_keeps_existing_users_json(): void
    {
        [$h, $zip] = $this->siteWithBackup();
        $file = $h->app->paths->data . '/users.json';
        // The backup was made without users.json; add one to the zip's era and another now.
        $z = new \ZipArchive();
        self::assertTrue($z->open($zip));
        self::assertTrue($z->addFromString('data/users.json', '{"users":[{"old":"backup"}]}'));
        self::assertTrue($z->close());
        file_put_contents($file, '{"users":[]}');

        $kept = (new SiteRestorer($h->app->paths))->restore($zip, true);

        self::assertEquals(new RestoreResult(true, false), $kept);
        self::assertSame('{"users":[]}', file_get_contents($file));
        self::assertSame([], glob($h->app->paths->data . '/*.tmp.*') ?: []);
    }

    public function test_restore_on_fresh_site_takes_backup_users_json(): void
    {
        $site = $this->demoSite();
        $zip = $this->zip(['data/users.json' => '{"users":[]}']);
        self::assertFileDoesNotExist($site->paths->data . '/users.json');

        $kept = (new SiteRestorer($site->paths))->restore($zip);

        self::assertEquals(new RestoreResult(false, false), $kept);
        self::assertSame('{"users":[]}', file_get_contents($site->paths->data . '/users.json'));
    }

    public function test_failed_swap_puts_the_old_data_back(): void
    {
        [$h, $zip] = $this->siteWithBackup();
        $data = $h->app->paths->data;
        $before = self::snapshot($data);
        // Moving the staged releases/ into place fails: entries/ and the audit log were already swapped by then.
        $rename = static fn (string $from, string $to): bool => str_contains($from, 'restore.tmp.') && $to === "$data/releases" ? false : rename($from, $to);
        $e = self::refusal(static fn () => (new SiteRestorer($h->app->paths, $rename))->restore($zip, true), 'a rename failed');
        self::assertStringNotContainsString($data, $e->getMessage());
        self::assertSame($before, self::snapshot($data));
        self::assertTrue(is_dir("$data/entries/page/later"));
    }

    public function test_failed_rollback_keeps_the_old_data_and_says_where(): void
    {
        [$h, $zip] = $this->siteWithBackup();
        $data = $h->app->paths->data;
        // releases/ cannot be moved into place, and entries/ cannot be moved back either.
        $rename = static function (string $from, string $to) use ($data): bool {
            if ((str_contains($from, 'restore.tmp.') && $to === "$data/releases") || (str_contains($from, 'restore-old.tmp.') && $to === "$data/entries")) {
                return false;
            }
            return rename($from, $to);
        };
        $e = self::refusal(static fn () => (new SiteRestorer($h->app->paths, $rename))->restore($zip, true), 'a rename failed');
        self::assertStringNotContainsString($data, $e->getMessage());
        self::assertSame(1, preg_match('#data/(restore-old\.tmp\.[0-9a-f]+)/#', $e->getMessage(), $m), $e->getMessage());
        // The old entries are still there, nothing deleted.
        self::assertTrue(is_dir("$data/{$m[1]}/entries/page/later"));
    }

    private const string S3_MANIFEST = '{"created_at":"2026-12-03T10:00:00Z","release":"r_0001","media_included":false,"media_store":"s3"}';
    private const string A = 'm_aaaaaaaaaaaa';
    private const string D = 'm_dddddddddddd';

    /** A demo site whose media are in $bucket (driver s3), and its restorer as App::restorer() builds it. */
    private function s3Site(FakeBucket $bucket): array
    {
        $site = $this->demoSite();
        $storage = new StorageConfig('s3', 'https://s3.example.com', 'eu-central-1', 'media-bucket', 'AKIAEXAMPLEACCESS1', 'secretExampleKey0123456789', prefix: 'site/');
        $app = $site->boot(new Config('https://example.com', false, 20, [], storage: $storage), $bucket);
        return [$site, $app->restorer()];
    }

    /** A backup with one public media file and one listed download, made with the media on the disk. */
    private function localBackup(): string
    {
        return $this->zip([
            'data/installed' => "x\n",
            'media/' . self::A . '/original.png' => 'png bytes',
            'media/' . self::A . '/report.pdf' => 'pdf bytes',
            'files/' . self::D . '/model.ifc' => 'ifc bytes',
        ], '{"created_at":"2026-12-03T10:00:00Z","release":"r_0001","media_included":true,"media_store":"local"}');
    }

    /** No public_html/media/ and no data/files/ (the restore removes the .staging/ it made, and files/ with it). */
    private static function assertNothingLocal(TempSite $site): void
    {
        self::assertDirectoryDoesNotExist($site->paths->media());
        self::assertDirectoryDoesNotExist($site->paths->files());
    }

    public function test_restore_into_s3_uploads_media_and_files(): void
    {
        $bucket = new FakeBucket();
        [$site, $restorer] = $this->s3Site($bucket);

        $result = $restorer->restore($this->localBackup());

        self::assertEquals(new RestoreResult(false, false), $result);
        self::assertSame(['site/files/' . self::D . '/model.ifc', 'site/media/' . self::A . '/original.png', 'site/media/' . self::A . '/report.pdf'], self::keys($bucket));
        $png = $bucket->objects['site/media/' . self::A . '/original.png'];
        self::assertSame(['png bytes', 'image/png', null], [$png['body'], $png['contentType'], $png['disposition']]);
        $pdf = $bucket->objects['site/media/' . self::A . '/report.pdf'];
        self::assertSame(['application/pdf', 'attachment'], [$pdf['contentType'], $pdf['disposition']]);
        $ifc = $bucket->objects['site/files/' . self::D . '/model.ifc'];
        self::assertSame(['ifc bytes', 'application/octet-stream', 'attachment; filename="model.ifc"'], [$ifc['body'], $ifc['contentType'], $ifc['disposition']]);
        self::assertFileExists($site->paths->data . '/installed');
        self::assertNothingLocal($site);
    }

    public function test_restore_into_s3_follows_the_tier(): void
    {
        $bucket = new FakeBucket('media-bucket');
        $private = new FakeBucket('media-private');
        $site = $this->demoSite();
        $storage = new StorageConfig('s3', 'https://s3.example.com', 'eu-central-1', 'media-bucket', 'AKIAEXAMPLEACCESS1', 'secretExampleKey0123456789', prefix: 'site/', privateBucket: 'media-private');
        $restorer = $site->boot(new Config('https://example.com', false, 20, [], storage: $storage), $bucket, $private)->restorer();

        $restorer->restore($this->localBackup());

        self::assertSame(['site/media/' . self::A . '/original.png', 'site/media/' . self::A . '/report.pdf'], self::keys($bucket));
        self::assertSame(['site/files/' . self::D . '/model.ifc'], self::keys($private));
        $ifc = $private->objects['site/files/' . self::D . '/model.ifc'];
        self::assertSame(['ifc bytes', 'application/octet-stream', 'attachment; filename="model.ifc"'], [$ifc['body'], $ifc['contentType'], $ifc['disposition']]);
        self::assertNothingLocal($site);
    }

    public function test_restore_into_s3_skips_objects_of_the_same_size(): void
    {
        $bucket = new FakeBucket();
        [, $restorer] = $this->s3Site($bucket);
        $bucket->put('site/media/' . self::A . '/original.png', 'PNG BYTES', 'image/png');   // same size, kept
        $bucket->put('site/media/' . self::A . '/report.pdf', 'old', 'application/pdf');      // other size, replaced
        $puts = 0;
        $bucket->failOn = static function (string $method) use (&$puts): ?StorageError {
            $puts += $method === 'put' ? 1 : 0;
            return null;
        };

        $restorer->restore($this->localBackup());

        self::assertSame(2, $puts);
        self::assertSame('PNG BYTES', $bucket->objects['site/media/' . self::A . '/original.png']['body']);
        self::assertSame('pdf bytes', $bucket->objects['site/media/' . self::A . '/report.pdf']['body']);
        self::assertSame('ifc bytes', $bucket->objects['site/files/' . self::D . '/model.ifc']['body']);
    }

    public function test_restore_into_s3_stops_on_a_storage_error(): void
    {
        $bucket = new FakeBucket();
        [$site, $restorer] = $this->s3Site($bucket);
        $bucket->failOn = static fn (string $method, string $key): ?StorageError => $method === 'put' && str_ends_with($key, '/report.pdf') ? new StorageError('AccessDenied') : null;
        $before = self::snapshot($site->paths->data);

        try {
            $restorer->restore($this->localBackup());
            self::fail('restored');
        } catch (StorageError $e) {
            self::assertSame('AccessDenied', $e->s3Code);
        }

        self::assertNothingLocal($site);
        // data/ is as it was: the media go to the bucket before the locks and the swap.
        self::assertSame($before, self::snapshot($site->paths->data));
        self::assertFileDoesNotExist($site->paths->data . '/installed');
        self::assertSame([], glob($site->paths->data . '/*.tmp.*') ?: []);
    }

    public function test_restore_into_s3_uploads_without_the_locks(): void
    {
        $bucket = new FakeBucket();
        [$site, $restorer] = $this->s3Site($bucket);
        $locks = $site->paths->locks();
        if (!is_dir($locks)) {
            mkdir($locks, 0777, true);
        }
        $probes = [];
        $bucket->failOn = static function (string $method) use ($locks, &$probes): ?StorageError {
            if ($method === 'put') {
                foreach (['write.lock', 'publish.lock'] as $lock) {
                    // A separate open file description: flock conflicts with a lock this process holds through another.
                    $h = fopen("$locks/$lock", 'c');
                    $probes[$lock][] = flock($h, LOCK_EX | LOCK_NB);
                    flock($h, LOCK_UN);
                    fclose($h);
                }
            }
            return null;
        };

        $restorer->restore($this->localBackup());

        self::assertSame([true, true, true], $probes['write.lock'] ?? null, 'the write lock is free during a put');
        self::assertSame([true, true, true], $probes['publish.lock'] ?? null, 'the publish lock is free during a put');
        self::assertFileExists($site->paths->data . '/installed');
    }

    public function test_restore_into_s3_keeps_a_staging_folder_it_did_not_make(): void
    {
        $bucket = new FakeBucket();
        [$site, $restorer] = $this->s3Site($bucket);
        mkdir($site->paths->filesStaging() . '/u1', 0777, true);   // an upload in progress
        $restorer->restore($this->localBackup());
        self::assertSame(['/.staging', '/.staging/u1'], self::listing($site->paths->files()));
        self::assertCount(3, $bucket->objects);
    }

    public function test_restore_into_s3_refuses_a_media_path_before_anything_is_written(): void
    {
        $bucket = new FakeBucket();
        [$site, $restorer] = $this->s3Site($bucket);
        foreach (['not an id' => 'media/logo/original.png', 'too deep' => 'media/' . self::A . '/x/original.png', 'top level' => 'media/original.png'] as $label => $name) {
            $zip = $this->zip(['data/installed' => "x\n", 'media/' . self::A . '/ok.png' => 'ok', $name => 'x']);
            self::assertStringContainsString('never holds', self::refusal(static fn () => $restorer->restore($zip), $label)->getMessage(), $label);
        }
        self::assertSame([], $bucket->objects);
        self::assertSame(0, $bucket->requests);
        self::assertNothingLocal($site);
        self::assertFileDoesNotExist($site->paths->data . '/installed');
    }

    public function test_restore_of_an_s3_backup_into_a_local_site(): void
    {
        $site = $this->demoSite();
        $zip = $this->zip(['data/installed' => "x\n", 'data/users.json' => '{"users":[]}'], self::S3_MANIFEST);

        $result = (new SiteRestorer($site->paths))->restore($zip);

        self::assertEquals(new RestoreResult(false, true), $result);
        self::assertFileExists($site->paths->data . '/installed');
        self::assertSame('{"users":[]}', file_get_contents($site->paths->data . '/users.json'));
        self::assertNothingLocal($site);
    }

    public function test_restore_result_keeps_the_users_flag(): void
    {
        $site = $this->demoSite();
        file_put_contents($site->paths->data . '/users.json', '{"users":[{"now":1}]}');
        $zip = $this->zip(['data/installed' => "x\n", 'data/users.json' => '{"users":[]}'], self::S3_MANIFEST);
        self::assertEquals(new RestoreResult(true, true), (new SiteRestorer($site->paths))->restore($zip));
        self::assertSame('{"users":[{"now":1}]}', file_get_contents($site->paths->data . '/users.json'));
        // A manifest that is no JSON object reads as media on the disk.
        foreach (['not json', '[]', '{"media_store":["s3"]}'] as $manifest) {
            self::assertEquals(new RestoreResult(true, false), (new SiteRestorer($site->paths))->restore($this->zip(['data/installed' => "x\n"], $manifest), true), $manifest);
        }
    }

    /** @return list<string> */
    private static function keys(FakeBucket $bucket): array
    {
        $keys = array_keys($bucket->objects);
        sort($keys);
        return $keys;
    }
}
