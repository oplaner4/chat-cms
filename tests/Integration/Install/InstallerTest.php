<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Install;

use ChatCms\App;
use ChatCms\Config;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class InstallerTest extends TestCase
{
    private TempSite $site;
    private App $app;

    protected function setUp(): void
    {
        $this->site = TempSite::createFromShipped();
        $this->app = App::boot($this->site->paths, new Config('https://example.com', false, 20, []), new FixedClock('2026-12-03T10:00:00Z'));
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    public function test_install_publishes_seed_site(): void
    {
        self::assertFalse($this->app->installer->isInstalled());
        $m = $this->app->installer->install();
        self::assertSame('r_0001', $m->id);
        self::assertSame('Initial content', $m->note);
        self::assertTrue($this->app->installer->isInstalled());
        self::assertSame('2026-12-03T10:00:00Z', trim((string) file_get_contents($this->site->paths->data . '/installed')));

        $out = $this->site->paths->rendered('r_0001');
        self::assertFileExists("$out/index.html");
        self::assertFileExists("$out/about/index.html");
        self::assertSame('r_0001', $this->app->live->liveId());

        self::assertNotNull($this->app->manifests->draft()->version('guidelines', 'guidelines'));
        self::assertNotNull($this->app->manifests->draft()->version('settings', 'settings'));
        self::assertSame([], $this->app->draft->changes()->changes);
    }

    public function test_seed_entries_use_system_actor(): void
    {
        $this->app->installer->install();
        $e = $this->app->draft->get('page', 'home');
        self::assertSame('system', $e->meta->by);
        self::assertSame('Setup', $e->meta->byName);
        self::assertSame('', $e->data['slug']);
    }

    public function test_install_twice_is_refused_and_changes_nothing(): void
    {
        $this->app->installer->install();
        $revision = $this->app->manifests->draft()->revision;
        try {
            $this->app->installer->install();
            self::fail('Second install was not refused');
        } catch (\LogicException $e) {
            self::assertSame('Already installed', $e->getMessage());
        }
        self::assertCount(1, $this->app->manifests->releases());
        self::assertSame($revision, $this->app->manifests->draft()->revision);
    }

    public function test_install_refuses_when_releases_exist_without_marker(): void
    {
        $this->app->installer->install();
        unlink($this->site->paths->data . '/installed');
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Already installed');
        $this->app->installer->install();
    }
}
