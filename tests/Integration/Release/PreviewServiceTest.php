<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Release;

use ChatCms\Error\RenderFailed;
use ChatCms\Release\PreviewService;
use ChatCms\Release\ReleaseService;
use ChatCms\Tests\Support\Actors;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\SiteServices;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class PreviewServiceTest extends TestCase
{
    private TempSite $site;
    private SiteServices $s;
    private ReleaseService $rel;
    private PreviewService $preview;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
        $this->s = new SiteServices($this->site, new FixedClock('2026-12-03T10:00:00Z'));
        $this->rel = $this->s->releases();
        $this->preview = $this->s->preview();
        $this->put('settings', 'settings', ['siteName' => 'Acme', 'menu' => [['label' => 'Home', 'href' => '/']]]);
        $this->put('page', 'home', $this->page('', 'Home', [['type' => 'text', 'body' => 'Hello']]));
        $this->put('page', 'about', $this->page('about', 'About', [['type' => 'text', 'body' => 'About us']]));
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    public function test_renders_draft_and_returns_revision_without_touching_live(): void
    {
        $this->rel->publish(Actors::publisher(), 'one', $this->rev());
        $this->s->draft->save(Actors::editor(), 'page', 'wip', $this->page('wip', 'WIP', []), null);
        $liveBefore = file_get_contents($this->site->paths->rendered('r_0001') . '/index.html');

        $r = $this->preview->render();

        self::assertSame($this->rev(), $r->revision);
        self::assertSame(3, $r->pages);
        self::assertFileExists($this->site->paths->preview() . '/wip/index.html');
        self::assertStringContainsString('noindex', file_get_contents($this->site->paths->preview() . '/index.html'));
        self::assertFileDoesNotExist($this->site->paths->rendered('r_0001') . '/wip/index.html');
        self::assertSame($liveBefore, file_get_contents($this->site->paths->rendered('r_0001') . '/index.html'));
        self::assertCount(1, $this->s->manifests->releases());
        self::assertSame('r_0001', $this->s->switch->liveId());
    }

    public function test_preview_of_broken_draft_reports_problems(): void
    {
        $this->s->draft->patch(Actors::editor(), 'page', 'home', [['op' => 'insert_block', 'index' => 0, 'block' => ['type' => 'cta', 'label' => 'x', 'href' => '/missing/']]], $this->s->draft->get('page', 'home')->version);
        try {
            $this->preview->render();
            self::fail('expected RenderFailed');
        } catch (RenderFailed $e) {
            self::assertStringContainsString('/missing/', implode("\n", $e->problems));
        }
        self::assertFileDoesNotExist($this->site->paths->preview() . '/index.html');
    }

    public function test_sequential_previews_leave_one_folder_with_the_latest_draft(): void
    {
        $this->preview->render();
        $this->put('page', 'about', $this->page('about', 'About', [['type' => 'text', 'body' => 'Second take']]));
        $r = $this->preview->render();

        self::assertSame($this->rev(), $r->revision);
        self::assertSame(['preview'], $this->previewDirs());
        self::assertStringContainsString('Second take', file_get_contents($this->site->paths->preview() . '/about/index.html'));
    }

    public function test_failed_preview_keeps_the_previous_one(): void
    {
        $this->preview->render();
        $before = file_get_contents($this->site->paths->preview() . '/index.html');
        $this->s->draft->patch(Actors::editor(), 'page', 'home', [['op' => 'insert_block', 'index' => 0, 'block' => ['type' => 'cta', 'label' => 'x', 'href' => '/missing/']]], $this->s->draft->get('page', 'home')->version);
        try {
            $this->preview->render();
            self::fail('expected RenderFailed');
        } catch (RenderFailed) {
        }
        self::assertSame($before, file_get_contents($this->site->paths->preview() . '/index.html'));
        self::assertFileExists($this->site->paths->preview() . '/about/index.html');
        self::assertSame(['preview'], $this->previewDirs());
    }

    public function test_stale_temp_folders_from_a_crashed_preview_are_removed(): void
    {
        $stale = $this->site->paths->data . '/preview.tmp.0123456789ab';
        mkdir($stale);
        file_put_contents("$stale/index.html", 'half');
        $this->preview->render();
        self::assertSame(['preview'], $this->previewDirs());
    }

    public function test_preview_waits_for_a_preview_running_elsewhere(): void
    {
        $lock = $this->site->paths->locks() . '/preview.lock';
        if (!is_dir(dirname($lock))) {
            mkdir(dirname($lock), 0777, true);
        }
        $code = '$h = fopen($argv[1], "c"); flock($h, LOCK_EX); echo "locked\n"; usleep(800000); flock($h, LOCK_UN);';
        $proc = proc_open([PHP_BINARY, '-r', $code, $lock], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($proc);
        self::assertSame("locked\n", fgets($pipes[1]));
        $t = microtime(true);
        $this->preview->render();
        $waited = microtime(true) - $t;
        fclose($pipes[1]);
        proc_close($proc);
        self::assertGreaterThan(0.5, $waited);
    }

    /** @return list<string> entries of {data} whose name starts with 'preview' */
    private function previewDirs(): array
    {
        return array_values(array_filter(scandir($this->site->paths->data) ?: [], static fn (string $f): bool => str_starts_with($f, 'preview')));
    }

    private function rev(): int
    {
        return $this->s->draft->changes()->revision;
    }

    /** @param list<array<string, mixed>> $blocks */
    private function page(string $slug, string $title, array $blocks): array
    {
        return ['slug' => $slug, 'title' => $title, 'description' => 'D', 'blocks' => $blocks];
    }

    private function put(string $type, string $id, array $data): void
    {
        $this->s->draft->save(Actors::editor(), $type, $id, $data, $this->s->manifests->draft()->version($type, $id));
    }
}
