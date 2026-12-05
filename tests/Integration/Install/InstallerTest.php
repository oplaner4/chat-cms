<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Install;

use ChatCms\App;
use ChatCms\Config;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\TempSite;
use ChatCms\Error\AlreadyInstalled;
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

    public function test_broken_seed_file_fails_install_and_leaves_nothing_behind(): void
    {
        file_put_contents($this->site->paths->seedFile(), '<?php return [["type" => "page", "id" => "home"]];');
        try {
            $this->app->installer->install();
            self::fail('install() must fail');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString($this->site->paths->seedFile(), $e->getMessage());
        }
        self::assertFileDoesNotExist($this->site->paths->data . '/installed');
        self::assertSame([], glob($this->site->paths->entries() . '/*') ?: []);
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
        } catch (AlreadyInstalled $e) {
            self::assertSame('Already installed', $e->getMessage());
        }
        self::assertCount(1, $this->app->manifests->releases());
        self::assertSame($revision, $this->app->manifests->draft()->revision);
    }

    public function test_install_refuses_when_releases_exist_without_marker(): void
    {
        $this->app->installer->install();
        unlink($this->site->paths->data . '/installed');
        $this->expectException(AlreadyInstalled::class);
        $this->expectExceptionMessage('Already installed');
        $this->app->installer->install();
    }

    public function test_install_can_be_retried_after_a_failed_first_publish(): void
    {
        $page = $this->site->paths->templates() . '/page.html.twig';
        $good = (string) file_get_contents($page);
        $this->site->writeTemplate('page.html.twig', "{% extends 'layout.html.twig' %}{% block content %}{{ no_such_variable }}{% endblock %}");
        try {
            $this->app->installer->install();
            self::fail('Broken template did not fail the publish');
        } catch (\ChatCms\Error\RenderFailed) {
        }
        self::assertFalse($this->app->installer->isInstalled());
        self::assertSame('failed', $this->app->manifests->release('r_0001')?->status);

        $this->site->writeTemplate('page.html.twig', $good);
        $m = $this->app->installer->install();
        self::assertSame('r_0002', $m->id);
        self::assertSame('ready', $m->status);
        self::assertTrue($this->app->installer->isInstalled());
        self::assertSame('r_0002', $this->app->live->liveId());
        self::assertSame(2, $this->app->manifests->draft()->version('page', 'home'));
        self::assertSame([], $this->app->draft->changes()->changes);
    }

    public function test_install_refuses_when_a_ready_release_exists_among_failed_ones(): void
    {
        $this->app->installer->install();
        unlink($this->site->paths->data . '/installed');
        $failed = $this->app->manifests->release('r_0001');
        $failed->id = 'r_0002';
        $failed->status = 'failed';
        $this->app->manifests->saveRelease($failed);
        $this->expectException(AlreadyInstalled::class);
        $this->expectExceptionMessage('Already installed');
        $this->app->installer->install();
    }
}
