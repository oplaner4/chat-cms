<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Ops;

use ChatCms\App;
use ChatCms\Auth\AuthStore;
use ChatCms\Config;
use ChatCms\Media\S3\StorageConfig;
use ChatCms\Ops\Export\SiteExporter;
use ChatCms\Tests\Support\Actors;
use ChatCms\Tests\Support\FakeBucket;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\McpHarness;
use PHPUnit\Framework\TestCase;

final class SiteExporterTest extends TestCase
{
    private McpHarness $h;

    protected function setUp(): void
    {
        $this->h = McpHarness::create();
    }

    protected function tearDown(): void
    {
        $this->h->destroy();
    }

    private function exporter(?App $app = null): SiteExporter
    {
        $app ??= $this->h->app;
        return new SiteExporter($app->paths, $app->config, $app->manifests, new AuthStore($app->paths, $app->clock), $app->clock);
    }

    /** @return list<string> */
    private function entries(string $zip): array
    {
        $z = new \ZipArchive();
        self::assertTrue($z->open($zip, \ZipArchive::RDONLY));
        $names = [];
        for ($i = 0; $i < $z->numFiles; $i++) {
            $names[] = (string) $z->getNameIndex($i);
        }
        $z->close();
        return $names;
    }

    private static function put(string $file, string $content = 'x'): void
    {
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0777, true);
        }
        file_put_contents($file, $content);
    }

    public function test_export_excludes_secrets(): void
    {
        $p = $this->h->app->paths;
        foreach (['auth/keys/private.key', 'auth/sessions/abc.json', 'locks/write.lock', 'preview/index.html', 'cache/twig/x.php',
            'logs/cleanup.log', 'exports/old.zip', 'entries/page/half-written.json.tmp.abc123'] as $rel) {
            self::put("$p->data/$rel", 'secret');
        }
        self::put($p->media() . '/m_000000000001/original.png', str_repeat('p', 100));
        self::put($p->mediaStaging() . '/u1/upload.bin', 'staged');
        self::put($p->media() . '/.htaccess', 'shipped');
        // Names the site never writes under data/ are left out (a restore would refuse them); data/.htaccess is the site's own.
        self::put("$p->data/stray.php", '<?php');
        self::put("$p->data/entries/notes.txt", 'x');
        self::assertFileExists("$p->data/.htaccess");

        $built = $this->exporter()->build();
        self::assertMatchesRegularExpression('/^export-\d{8}-\d{6}-[0-9a-f]{8}\.zip$/D', $built['file']);
        $zip = "$p->data/exports/" . $built['file'];
        self::assertFileExists($zip);
        self::assertSame(filesize($zip), $built['bytes']);
        self::assertTrue($built['media_included']);
        self::assertSame(100, $built['media_bytes']);
        // Only the finished zip is left in exports/ (plus the planted one).
        self::assertSame([$built['file'], 'old.zip'], array_values(array_diff(scandir("$p->data/exports"), ['.', '..'])));

        $names = $this->entries($zip);
        foreach ($names as $n) {
            self::assertMatchesRegularExpression('#^(manifest\.json|data/|media/)#', $n);
            foreach (['data/auth', 'data/locks', 'data/preview', 'data/cache', 'data/logs', 'data/exports', 'media/.staging', 'media/.htaccess', 'data/.htaccess', 'data/stray.php', 'data/entries/notes.txt'] as $no) {
                self::assertStringStartsNotWith($no, $n);
            }
            self::assertStringNotContainsString('.tmp.', $n);
        }
        self::assertContains('manifest.json', $names);
        self::assertContains('data/installed', $names);
        self::assertContains('data/releases/current.json', $names);
        self::assertContains('data/releases/draft.json', $names);
        self::assertContains('data/releases/r_0001.json', $names);
        self::assertNotEmpty(preg_grep('#^data/entries/.+\.json$#', $names));
        self::assertNotEmpty(preg_grep('#^data/audit-\d{4}\.log$#', $names));
        self::assertContains('media/m_000000000001/original.png', $names);

        $z = new \ZipArchive();
        $z->open($zip, \ZipArchive::RDONLY);
        $manifest = json_decode((string) $z->getFromName('manifest.json'), true);
        $z->close();
        self::assertSame(['created_at' => '2026-12-03T10:00:00Z', 'release' => 'r_0001', 'media_included' => true, 'media_store' => 'local'], $manifest);

        // Above the limit (1 byte): media left out entirely.
        $c = $this->h->app->config;
        $small = App::boot($p, new Config($c->baseUrl, false, 20, $c->users, exportMaxMediaBytes: 1), new FixedClock('2026-12-03T10:00:00Z'));
        $built = $this->exporter($small)->build();
        self::assertFalse($built['media_included']);
        self::assertSame(100, $built['media_bytes']);
        $names = $this->entries("$p->data/exports/" . $built['file']);
        self::assertSame([], array_values(preg_grep('#^media/#', $names)));
        self::assertContains('data/installed', $names);
    }

    public function test_private_files_are_exported_with_media(): void
    {
        $p = $this->h->app->paths;
        self::put($p->files() . '/m_000000000002/model.ifc', str_repeat('i', 50));
        self::put($p->files() . '/.staging/u1/upload.bin', 'staged');
        self::put($p->files() . '/m_000000000002/x.php', '<?php');
        self::put($p->files() . '/m_000000000002/.hidden.ifc', 'x');
        self::put($p->files() . '/stray.ifc', 'x');
        self::put($p->files() . '/m_000000000003/a.pdf', 'pdf');

        $built = $this->exporter()->build();
        $names = $this->entries("$p->data/exports/" . $built['file']);
        self::assertContains('files/m_000000000002/model.ifc', $names);
        self::assertSame([], array_values(preg_grep('#^data/files#', $names)));
        self::assertSame(['files/m_000000000002/model.ifc', 'files/m_000000000003/a.pdf'], array_values(preg_grep('#^files/#', $names)));
        self::assertTrue($built['media_included']);
        self::assertSame(53, $built['media_bytes']);

        $c = $this->h->app->config;
        $small = App::boot($p, new Config($c->baseUrl, false, 20, $c->users, exportMaxMediaBytes: 10), new FixedClock('2026-12-03T10:00:00Z'));
        $built = $this->exporter($small)->build();
        self::assertFalse($built['media_included']);
        $names = $this->entries("$p->data/exports/" . $built['file']);
        self::assertSame([], array_values(preg_grep('#^(files|media)/#', $names)));
        self::assertContains('data/installed', $names);
    }

    public function test_backup_contains_users_json(): void
    {
        $p = $this->h->app->paths;
        self::put("$p->data/users.json", '{"users":[]}');
        $built = $this->exporter()->build();
        $zip = new \ZipArchive();
        self::assertTrue($zip->open("$p->data/exports/" . $built['file'], \ZipArchive::RDONLY));
        self::assertSame('{"users":[]}', $zip->getFromName('data/users.json'));
        $zip->close();
    }

    public function test_symlinks_are_not_followed(): void
    {
        $p = $this->h->app->paths;
        $outside = $this->h->site->root() . '/outside';
        self::put("$outside/secret.txt", 'secret');
        symlink($outside, "$p->data/entries/linked");
        self::put($p->media() . '/m_000000000001/original.png');
        symlink("$outside/secret.txt", $p->media() . '/secret.txt');

        $names = $this->entries("$p->data/exports/" . $this->exporter()->build()['file']);
        self::assertSame([], array_values(preg_grep('#linked|secret#', $names)));
    }

    public function test_download_is_single_use_and_bound(): void
    {
        $e = $this->exporter();
        $built = $e->build();
        $alice = Actors::publisher('alice');
        $link = $e->issueDownload($alice, $built['file']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $link['url_token']);
        self::assertNotSame('', $link['download_id']);
        self::assertSame('2026-12-03T10:15:00Z', $link['expires_at']);
        $path = $this->h->app->paths->data . '/exports/' . $built['file'];

        // Another user cannot use it, and that does not burn it.
        self::assertNull($e->claimDownload($link['url_token'], Actors::publisher('mallory')->id));
        self::assertNull($e->checkDownload($link['url_token'], Actors::publisher('mallory')->id));
        // Checking does not burn it either.
        self::assertSame($path, $e->checkDownload($link['url_token'], $alice->id));
        self::assertSame($path, $e->claimDownload($link['url_token'], $alice->id));
        self::assertNull($e->claimDownload($link['url_token'], $alice->id));
        self::assertNull($e->checkDownload($link['url_token'], $alice->id));

        // Expired after 900 s.
        $late = $e->issueDownload($alice, $built['file']);
        $this->h->app->clock->advance('+901 seconds');
        self::assertNull($e->claimDownload($late['url_token'], $alice->id));
        // Garbage tokens and unknown files.
        self::assertNull($e->claimDownload('../../etc/passwd', $alice->id));
        $this->expectException(\InvalidArgumentException::class);
        $e->issueDownload($alice, '../installed');
    }

    public function test_unavailable_without_zip(): void
    {
        $app = $this->h->app;
        $e = new SiteExporter($app->paths, $app->config, $app->manifests, new AuthStore($app->paths, $app->clock), $app->clock, static fn (): bool => false);
        self::assertFalse($e->available());
        self::assertTrue($this->exporter()->available());
        $this->expectException(\RuntimeException::class);
        $e->build();
    }

    public function test_keeps_the_three_newest_exports(): void
    {
        $p = $this->h->app->paths;
        self::put("$p->data/exports/old.zip", 'not ours');   // not an export name: left alone
        $files = [];
        for ($i = 0; $i < 4; $i++) {
            $files[] = $this->exporter()->build()['file'];
            $this->h->app->clock->advance('+1 second');
        }
        $left = array_values(array_diff(scandir("$p->data/exports"), ['.', '..']));
        self::assertSame([...array_slice($files, 1), 'old.zip'], $left);
    }

    /** The harness's site booted with media.storage set to $driver (an in-memory bucket) and a media limit of $limit bytes. */
    private function withStorage(string $driver, int $limit = 300_000_000): App
    {
        $c = $this->h->app->config;
        $storage = new StorageConfig($driver, 'https://s3.example.com', 'eu-central-1', 'media-bucket', 'AKIAEXAMPLEACCESS1', 'secretExampleKey0123456789');
        return App::boot($this->h->app->paths, new Config($c->baseUrl, false, 20, $c->users, exportMaxMediaBytes: $limit, storage: $storage), new FixedClock('2026-12-03T10:00:00Z'), null, new FakeBucket());
    }

    /** @return array<string, mixed> */
    private function manifest(string $zip): array
    {
        $z = new \ZipArchive();
        self::assertTrue($z->open($zip, \ZipArchive::RDONLY));
        $m = json_decode((string) $z->getFromName('manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        $z->close();
        return $m;
    }

    public function test_s3_backup_has_no_media(): void
    {
        $p = $this->h->app->paths;
        self::put($p->media() . '/m_000000000001/original.png', str_repeat('p', 100));
        self::put($p->files() . '/m_000000000002/model.ifc', str_repeat('i', 50));
        // A 300 MB limit would take both; with the media in the bucket it is not consulted.
        $built = $this->exporter($this->withStorage('s3'))->build();
        $zip = "$p->data/exports/" . $built['file'];
        $names = $this->entries($zip);
        self::assertSame([], array_values(preg_grep('#^(media|files)/#', $names)));
        self::assertSame([], array_values(preg_grep('#^(?!data/|manifest\.json$)#', $names)));
        self::assertContains('data/installed', $names);
        self::assertFalse($built['media_included']);
        self::assertSame('s3', $built['media_store']);
        $m = $this->manifest($zip);
        self::assertFalse($m['media_included']);
        self::assertSame('s3', $m['media_store']);
    }

    public function test_local_backup_says_local(): void
    {
        $p = $this->h->app->paths;
        self::put($p->media() . '/m_000000000001/original.png', str_repeat('p', 100));
        foreach ([$this->h->app, $this->withStorage('local')] as $app) {
            $built = $this->exporter($app)->build();
            $zip = "$p->data/exports/" . $built['file'];
            self::assertTrue($built['media_included']);
            self::assertSame('local', $built['media_store']);
            self::assertContains('media/m_000000000001/original.png', $this->entries($zip));
            self::assertSame(['created_at', 'release', 'media_included', 'media_store'], array_keys($this->manifest($zip)));
            self::assertSame('local', $this->manifest($zip)['media_store']);
            $this->h->app->clock->advance('+1 second');
        }
        // The size limit still applies with driver local.
        self::assertFalse($this->exporter($this->withStorage('local', 10))->build()['media_included']);
    }
}
