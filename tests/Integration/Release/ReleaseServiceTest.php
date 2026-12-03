<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Release;

use ChatCms\Draft\DraftService;
use ChatCms\Error\Busy;
use ChatCms\Error\ContentInvalid;
use ChatCms\Error\DraftHasChanges;
use ChatCms\Error\Forbidden;
use ChatCms\Error\NotFound;
use ChatCms\Error\NotRollbackable;
use ChatCms\Error\RenderFailed;
use ChatCms\Error\StaleDraft;
use ChatCms\Error\ValidationFailed;
use ChatCms\Release\LiveSwitch;
use ChatCms\Release\ReleaseService;
use ChatCms\Role;
use ChatCms\Store\AuditLog;
use ChatCms\Store\EntryStore;
use ChatCms\Store\Manifest;
use ChatCms\Store\ManifestStore;
use ChatCms\Store\PublishLock;
use ChatCms\Tests\Support\Actors;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\SiteServices;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class ReleaseServiceTest extends TestCase
{
    private TempSite $site;
    private FixedClock $clock;
    private DraftService $draft;
    private ManifestStore $manifests;
    private EntryStore $entries;
    private LiveSwitch $switch;
    private AuditLog $audit;
    private ReleaseService $rel;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
        $this->clock = new FixedClock('2026-12-03T10:00:00Z');
        $this->wire();
        $this->put('settings', 'settings', ['siteName' => 'Acme', 'menu' => [['label' => 'Home', 'href' => '/']]]);
        $this->put('page', 'home', $this->page('', 'Home', [
            ['type' => 'hero', 'title' => 'Welcome'],
            ['type' => 'text', 'body' => 'Hello **world**'],
        ]));
        $this->put('page', 'about', $this->page('about', 'About', [['type' => 'text', 'body' => 'About us']]));
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    public function test_publish_renders_switches_and_records(): void
    {
        $m = $this->rel->publish(Actors::publisher('pat'), 'First', $this->rev());
        self::assertSame('r_0001', $m->id);
        self::assertSame('ready', $m->status);
        self::assertSame('pat', $m->byName);
        self::assertSame('First', $m->note);
        self::assertSame('r_0001', $this->switch->liveId());
        self::assertFileExists($this->site->paths->rendered('r_0001') . '/about/index.html');
        self::assertSame([], $this->draft->changes()->changes);
        $saved = $this->manifests->release('r_0001');
        self::assertSame('ready', $saved->status);
        self::assertSame($this->manifests->draft()->entries, $saved->entries);
        self::assertSame($this->rev(), $saved->revision);
        self::assertSame('2026-12-03T10:00:00Z', $saved->at);
        self::assertNotNull($saved->codeHash);
        self::assertArrayNotHasKey('changedAt', $saved->toArray());
        $row = $this->audit->read(1)[0];
        self::assertSame('release.publish', $row['action']);
        self::assertSame(['release' => 'r_0001', 'note' => 'First', 'revision' => $this->rev()], $row['details']);
    }

    public function test_editor_cannot_publish_rollback_or_rerender(): void
    {
        $calls = [
            fn () => $this->rel->publish(Actors::editor(), 'x', $this->rev()),
            fn () => $this->rel->rollback(Actors::editor(), 'r_0001'),
            fn () => $this->rel->rerender(Actors::editor()),
        ];
        foreach ($calls as $f) {
            try {
                $f();
                self::fail('expected Forbidden');
            } catch (Forbidden $e) {
                self::assertSame(Role::Publisher, $e->required);
            }
        }
        self::assertSame([], $this->manifests->releases());
    }

    public function test_stale_revision_refuses_and_lists_what_changed(): void
    {
        $seen = $this->rev();
        $this->draft->save(Actors::editor('eve'), 'page', 'new', $this->page('new', 'New', []), null);
        try {
            $this->rel->publish(Actors::publisher(), 'x', $seen);
            self::fail('expected StaleDraft');
        } catch (StaleDraft $e) {
            self::assertSame($this->rev(), $e->currentRevision);
            self::assertCount(1, $e->changesSince);
            self::assertSame('page/new', $e->changesSince[0]->key);
            self::assertSame('eve', $e->changesSince[0]->byName);
        }
        self::assertSame([], $this->manifests->releases());
    }

    public function test_note_is_required(): void
    {
        try {
            $this->rel->publish(Actors::publisher(), '  ', $this->rev());
            self::fail('expected ValidationFailed');
        } catch (ValidationFailed $e) {
            self::assertSame('/note', $e->errors[0]->path);
            self::assertSame('is required', $e->errors[0]->message);
        }
        self::assertSame([], $this->manifests->releases());
    }

    public function test_failed_render_keeps_previous_live(): void
    {
        $this->rel->publish(Actors::publisher(), 'one', $this->rev());
        $this->draft->patch(Actors::editor(), 'page', 'home', [['op' => 'insert_block', 'index' => 0, 'block' => ['type' => 'cta', 'label' => 'x', 'href' => '/missing/']]], $this->draft->get('page', 'home')->version);
        try {
            $this->rel->publish(Actors::publisher(), 'two', $this->rev());
            self::fail('expected RenderFailed');
        } catch (RenderFailed $e) {
            self::assertStringContainsString('/missing/', implode("\n", $e->problems));
        }
        self::assertSame('r_0001', $this->switch->liveId());
        self::assertSame('r_0001', $this->manifests->currentId());
        self::assertSame('failed', $this->manifests->release('r_0002')->status);
        self::assertDirectoryDoesNotExist($this->site->paths->rendered('r_0002'));
        $row = $this->audit->read(1)[0];
        self::assertSame('release.failed', $row['action']);
        self::assertSame('r_0002', $row['details']['release']);
        self::assertNotSame('', $row['details']['error']);

        $this->draft->patch(Actors::editor(), 'page', 'home', [['op' => 'remove_block', 'index' => 0]], $this->draft->get('page', 'home')->version);
        self::assertSame('r_0003', $this->rel->publish(Actors::publisher(), 'three', $this->rev())->id);
        self::assertSame('r_0003', $this->switch->liveId());
    }

    public function test_stale_rendering_release_is_marked_failed(): void
    {
        $this->rel->publish(Actors::publisher(), 'one', $this->rev());
        $m = new Manifest();
        $m->id = 'r_0002';
        $m->status = 'rendering';
        $m->at = '2026-12-03T10:00:00Z';
        $this->manifests->saveRelease($m);
        mkdir($this->site->paths->rendered('r_0002') . '/about', 0777, true);
        file_put_contents($this->site->paths->rendered('r_0002') . '/about/index.html', 'half');

        self::assertSame(0, $this->rel->sweepStale());
        self::assertSame('rendering', $this->manifests->release('r_0002')->status);
        $this->clock->advance('+11 minutes');
        self::assertSame(1, $this->rel->sweepStale());
        self::assertSame('failed', $this->manifests->release('r_0002')->status);
        self::assertDirectoryDoesNotExist($this->site->paths->rendered('r_0002'));
        self::assertSame('r_0001', $this->switch->liveId());
        self::assertSame('ready', $this->manifests->release('r_0001')->status);
        self::assertSame(0, $this->rel->sweepStale());
    }

    public function test_publish_sweeps_stale_rendering_releases(): void
    {
        $m = new Manifest();
        $m->id = 'r_0001';
        $m->status = 'rendering';
        $m->at = '2026-12-03T09:00:00Z';
        $this->manifests->saveRelease($m);
        self::assertSame('r_0002', $this->rel->publish(Actors::publisher(), 'one', $this->rev())->id);
        self::assertSame('failed', $this->manifests->release('r_0001')->status);
    }

    public function test_overlapping_publish_is_refused(): void
    {
        (new PublishLock($this->site->paths))->run(function (): void {
            foreach ([
                fn () => $this->rel->publish(Actors::publisher(), 'x', $this->rev()),
                fn () => $this->rel->rerender(Actors::publisher()),
                fn () => $this->rel->rollback(Actors::publisher(), 'r_0001'),
            ] as $f) {
                try {
                    $f();
                    self::fail('expected Busy');
                } catch (Busy) {
                }
            }
        });
        self::assertSame([], $this->manifests->releases());
    }

    public function test_rollback_switches_and_resets_draft(): void
    {
        $this->rel->publish(Actors::publisher(), 'one', $this->rev());
        $this->put('page', 'home', $this->page('', 'Home 2', [['type' => 'text', 'body' => 'Two']]));
        $this->rel->publish(Actors::publisher(), 'two', $this->rev());
        $before = $this->rev();

        $m = $this->rel->rollback(Actors::publisher(), 'r_0001');

        self::assertSame('r_0001', $m->id);
        self::assertSame('r_0001', $this->switch->liveId());
        self::assertSame('r_0001', $this->manifests->currentId());
        self::assertSame($m->entries, $this->manifests->draft()->entries);
        self::assertSame($m->redirects, $this->manifests->draft()->redirects);
        self::assertSame($before + 1, $this->rev());
        self::assertSame([], $this->manifests->draft()->changedAt);
        self::assertSame([], $this->draft->changes()->changes);
        self::assertCount(2, $this->manifests->releases());
        $row = $this->audit->read(1)[0];
        self::assertSame('release.rollback', $row['action']);
        self::assertSame(['release' => 'r_0001', 'discardedDraft' => false], $row['details']);
    }

    public function test_rollback_restores_release_redirects_into_draft(): void
    {
        $this->rel->publish(Actors::publisher(), 'one', $this->rev());
        $this->put('page', 'about', $this->page('about-us', 'About', [['type' => 'text', 'body' => 'About us']]));
        $two = $this->rel->publish(Actors::publisher(), 'two', $this->rev());
        self::assertSame(['about' => 'about-us'], $two->redirects);
        $this->rel->rollback(Actors::publisher(), 'r_0001');
        self::assertSame([], $this->manifests->draft()->redirects);
        $this->rel->rollback(Actors::publisher(), 'r_0002');
        self::assertSame(['about' => 'about-us'], $this->manifests->draft()->redirects);
    }

    public function test_rollback_refuses_with_unpublished_changes_until_confirmed(): void
    {
        $this->rel->publish(Actors::publisher(), 'one', $this->rev());
        $this->put('page', 'home', $this->page('', 'Home 2', [['type' => 'text', 'body' => 'Two']]));
        $this->rel->publish(Actors::publisher(), 'two', $this->rev());
        $this->draft->save(Actors::editor('eve'), 'page', 'wip', $this->page('wip', 'WIP', []), null);

        try {
            $this->rel->rollback(Actors::publisher(), 'r_0001');
            self::fail('expected DraftHasChanges');
        } catch (DraftHasChanges $e) {
            self::assertSame('page/wip', $e->changes[0]->key);
            self::assertSame('eve', $e->changes[0]->byName);
        }
        self::assertSame('r_0002', $this->switch->liveId());
        self::assertNotNull($this->manifests->draft()->version('page', 'wip'));

        $this->rel->rollback(Actors::publisher(), 'r_0001', discardDraft: true);
        self::assertSame('r_0001', $this->switch->liveId());
        self::assertNull($this->manifests->draft()->version('page', 'wip'));
        self::assertSame([1], $this->entries->versions('page', 'wip'));
        self::assertSame(['release' => 'r_0001', 'discardedDraft' => true], $this->audit->read(1)[0]['details']);
    }

    public function test_rollback_to_live_release_with_clean_draft_is_a_noop_switch(): void
    {
        $this->rel->publish(Actors::publisher(), 'one', $this->rev());
        $this->rel->rollback(Actors::publisher(), 'r_0001');
        self::assertSame('r_0001', $this->switch->liveId());
        self::assertSame([], $this->draft->changes()->changes);
        self::assertSame('release.rollback', $this->audit->read(1)[0]['action']);
    }

    public function test_rollback_to_failed_or_unknown_release(): void
    {
        $this->rel->publish(Actors::publisher(), 'one', $this->rev());
        $this->draft->patch(Actors::editor(), 'page', 'home', [['op' => 'insert_block', 'index' => 0, 'block' => ['type' => 'cta', 'label' => 'x', 'href' => '/missing/']]], $this->draft->get('page', 'home')->version);
        try {
            $this->rel->publish(Actors::publisher(), 'two', $this->rev());
            self::fail('expected RenderFailed');
        } catch (RenderFailed) {
        }
        try {
            $this->rel->rollback(Actors::publisher(), 'r_0002', discardDraft: true);
            self::fail('expected NotRollbackable');
        } catch (NotRollbackable $e) {
            self::assertSame('r_0002', $e->releaseId);
            self::assertSame('failed', $e->status);
        }
        $this->expectException(NotFound::class);
        $this->rel->rollback(Actors::publisher(), 'r_0099');
    }

    public function test_rollback_to_pruned_release_rerenders_with_current_code(): void
    {
        $this->rel = $this->services()->releases(1);
        $this->rel->publish(Actors::publisher(), 'one', $this->rev());
        $this->put('page', 'home', $this->page('', 'Home 2', [['type' => 'text', 'body' => 'Two']]));
        $this->rel->publish(Actors::publisher(), 'two', $this->rev());
        self::assertDirectoryDoesNotExist($this->site->paths->rendered('r_0001'));
        $this->site->writeTemplate('blocks/text.html.twig', '<section class="text">NEWTPL {{ block.body|markdown }}</section>');

        $this->rel->rollback(Actors::publisher(), 'r_0001');

        self::assertSame('r_0001', $this->switch->liveId());
        $html = file_get_contents($this->site->paths->rendered('r_0001') . '/index.html');
        self::assertStringContainsString('NEWTPL', $html);
        self::assertStringContainsString('Welcome', $html);
    }

    public function test_rollback_to_pruned_release_refuses_when_invalid(): void
    {
        $this->rel = $this->services()->releases(1);
        $this->rel->publish(Actors::publisher(), 'one', $this->rev());
        $this->put('page', 'home', $this->page('', 'Home 2', [['type' => 'text', 'body' => 'Two']]));
        $this->rel->publish(Actors::publisher(), 'two', $this->rev());
        $schema = require $this->site->paths->schemaFile();
        $schema['types']['page']['fields']['title']['maxLength'] = 1;
        $this->site->writeSchema($schema);
        $this->wire(1);

        try {
            $this->rel->rollback(Actors::publisher(), 'r_0001');
            self::fail('expected ContentInvalid');
        } catch (ContentInvalid $e) {
            self::assertArrayHasKey('page/home', $e->byEntry);
        }
        self::assertSame('r_0002', $this->switch->liveId());
        self::assertDirectoryDoesNotExist($this->site->paths->rendered('r_0001'));
        self::assertSame('ready', $this->manifests->release('r_0001')->status);
        self::assertSame('Home 2', $this->draft->get('page', 'home')->data['title']);
        self::assertNotSame('release.rollback', $this->audit->read(1)[0]['action']);
    }

    public function test_rerender_creates_new_release_from_live_content_not_draft(): void
    {
        self::assertFalse($this->rel->codeChanged());
        $this->rel->publish(Actors::publisher(), 'one', $this->rev());
        self::assertFalse($this->rel->codeChanged());
        $this->draft->save(Actors::editor(), 'page', 'wip', $this->page('wip', 'WIP', []), null);
        $draftBefore = $this->manifests->draft()->toArray();
        $this->site->writeTemplate('blocks/text.html.twig', '<section class="text">NEWTPL {{ block.body|markdown }}</section>');
        self::assertTrue($this->rel->codeChanged());

        $m = $this->rel->rerender(Actors::publisher());

        self::assertSame('r_0002', $m->id);
        self::assertSame('ready', $m->status);
        self::assertSame('Re-render after code change', $m->note);
        self::assertSame($this->manifests->release('r_0001')->entries, $m->entries);
        self::assertSame('r_0002', $this->switch->liveId());
        self::assertStringContainsString('NEWTPL', file_get_contents($this->site->paths->rendered('r_0002') . '/index.html'));
        self::assertFileDoesNotExist($this->site->paths->rendered('r_0002') . '/wip/index.html');
        self::assertNotNull($this->manifests->draft()->version('page', 'wip'));
        self::assertEquals($draftBefore, $this->manifests->draft()->toArray());
        self::assertFalse($this->rel->codeChanged());
        $row = $this->audit->read(1)[0];
        self::assertSame('release.rerender', $row['action']);
        self::assertSame(['release' => 'r_0002', 'from' => 'r_0001'], $row['details']);
    }

    public function test_rerender_without_live_release_is_not_found(): void
    {
        $this->expectException(NotFound::class);
        $this->rel->rerender(Actors::publisher());
    }

    public function test_rerender_refuses_when_content_fails_schema(): void
    {
        $this->put('page', 'home', $this->page('', 'Home', [['type' => 'cta', 'label' => 'About', 'href' => '/about/']]));
        $this->rel->publish(Actors::publisher(), 'one', $this->rev());
        $schema = require $this->site->paths->schemaFile();
        unset($schema['blocks']['cta']);
        $schema['types']['page']['fields']['blocks']['items']['blocks'] = ['hero', 'text'];
        $this->site->writeSchema($schema);
        $this->wire();

        try {
            $this->rel->rerender(Actors::publisher());
            self::fail('expected ContentInvalid');
        } catch (ContentInvalid $e) {
            self::assertArrayHasKey('page/home', $e->byEntry);
        }
        self::assertSame('r_0001', $this->switch->liveId());
        self::assertSame('failed', $this->manifests->release('r_0002')->status);
        self::assertDirectoryDoesNotExist($this->site->paths->rendered('r_0002'));
    }

    public function test_diff_between_releases(): void
    {
        $this->rel->publish(Actors::publisher(), 'one', $this->rev());
        $this->put('page', 'home', $this->page('', 'Home 2', [['type' => 'text', 'body' => 'Two']]), Actors::editor('eve'));
        $this->put('page', 'new', $this->page('new', 'New', []));
        $this->draft->delete(Actors::publisher(), 'page', 'about', $this->manifests->draft()->version('page', 'about'));
        $this->rel->publish(Actors::publisher(), 'two', $this->rev());

        $byKey = [];
        foreach ($this->rel->diff('r_0001', 'r_0002') as $c) {
            $byKey[$c->key] = $c;
        }
        self::assertSame(['page/about', 'page/home', 'page/new'], array_keys($byKey));
        self::assertSame(['page/about' => 'removed', 'page/home' => 'modified', 'page/new' => 'added'], array_map(static fn ($c) => $c->kind, $byKey));
        self::assertSame('eve', $byKey['page/home']->byName);
        self::assertSame('2026-12-03T10:00:00Z', $byKey['page/home']->at);
        self::assertNull($byKey['page/about']->byName);
        self::assertSame([], $this->rel->diff('r_0002', 'r_0002'));

        $this->expectException(NotFound::class);
        $this->rel->diff('r_0001', 'r_0042');
    }

    public function test_list_is_newest_first(): void
    {
        $this->rel->publish(Actors::publisher(), 'one', $this->rev());
        $this->rel->publish(Actors::publisher(), 'two', $this->rev());
        self::assertSame(['r_0002', 'r_0001'], array_map(static fn (Manifest $m) => $m->id, $this->rel->list()));
    }

    public function test_retention_prunes_after_publish(): void
    {
        $this->rel = $this->services()->releases(2);
        for ($i = 1; $i <= 3; $i++) {
            $this->rel->publish(Actors::publisher(), "p$i", $this->rev());
        }
        self::assertDirectoryDoesNotExist($this->site->paths->rendered('r_0001'));
        self::assertDirectoryExists($this->site->paths->rendered('r_0002'));
        self::assertDirectoryExists($this->site->paths->rendered('r_0003'));
        self::assertSame('ready', $this->manifests->release('r_0001')->status);
    }

    private function services(): SiteServices
    {
        return new SiteServices($this->site, $this->clock);
    }

    private function wire(int $keep = 20): void
    {
        $s = $this->services();
        $this->draft = $s->draft;
        $this->manifests = $s->manifests;
        $this->entries = $s->entries;
        $this->switch = $s->switch;
        $this->audit = $s->audit;
        $this->rel = $s->releases($keep);
    }

    private function rev(): int
    {
        return $this->draft->changes()->revision;
    }

    /** @param list<array<string, mixed>> $blocks */
    private function page(string $slug, string $title, array $blocks): array
    {
        return ['slug' => $slug, 'title' => $title, 'description' => 'D', 'blocks' => $blocks];
    }

    private function put(string $type, string $id, array $data, ?\ChatCms\Actor $by = null): void
    {
        $this->draft->save($by ?? Actors::editor(), $type, $id, $data, $this->manifests->draft()->version($type, $id));
    }
}
