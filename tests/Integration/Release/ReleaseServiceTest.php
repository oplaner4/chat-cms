<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Release;

use ChatCms\Config;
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
use ChatCms\Media\S3\StorageConfig;
use ChatCms\Release\LiveSwitch;
use ChatCms\Release\ReleaseService;
use ChatCms\Release\Retention;
use ChatCms\Render\ContentSnapshot;
use ChatCms\Render\FixedRoutes;
use ChatCms\Render\RenderMode;
use ChatCms\Render\Route;
use ChatCms\Render\RouteProvider;
use ChatCms\Role;
use ChatCms\Store\AuditLog;
use ChatCms\Store\EntryStore;
use ChatCms\Store\Manifest;
use ChatCms\Store\ManifestStore;
use ChatCms\Store\PublishLock;
use ChatCms\Tests\Support\Actors;
use ChatCms\Tests\Support\FakeBucket;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\SiteServices;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class ReleaseServiceTest extends TestCase
{
    private const CDN = 'https://cdn.example.net';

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
            self::assertSame($this->rev(), $e->revision);
            $confirmed = $e->revision;
        }
        self::assertSame('r_0002', $this->switch->liveId());
        self::assertNotNull($this->manifests->draft()->version('page', 'wip'));

        $this->rel->rollback(Actors::publisher(), 'r_0001', discardDraft: true, draftRevision: $confirmed);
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

    public function test_discarding_needs_the_confirmed_draft_revision(): void
    {
        $this->rel->publish(Actors::publisher(), 'one', $this->rev());
        $this->put('page', 'home', $this->page('', 'Home 2', [['type' => 'text', 'body' => 'Two']]));
        $this->rel->publish(Actors::publisher(), 'two', $this->rev());
        $this->draft->save(Actors::editor('eve'), 'page', 'wip', $this->page('wip', 'WIP', []), null);

        try {
            $this->rel->rollback(Actors::publisher(), 'r_0001', discardDraft: true);
            self::fail('expected ValidationFailed');
        } catch (ValidationFailed $e) {
            self::assertSame('/draft_revision', $e->errors[0]->path);
            self::assertSame('is required when discarding changes', $e->errors[0]->message);
        }
        self::assertSame('r_0002', $this->switch->liveId());
        self::assertNotNull($this->manifests->draft()->version('page', 'wip'));
    }

    public function test_edit_after_refusal_makes_the_confirmation_stale(): void
    {
        $this->rel->publish(Actors::publisher(), 'one', $this->rev());
        $this->put('page', 'home', $this->page('', 'Home 2', [['type' => 'text', 'body' => 'Two']]));
        $this->rel->publish(Actors::publisher(), 'two', $this->rev());
        $this->draft->save(Actors::editor('eve'), 'page', 'wip', $this->page('wip', 'WIP', []), null);
        try {
            $this->rel->rollback(Actors::publisher(), 'r_0001');
            self::fail('expected DraftHasChanges');
        } catch (DraftHasChanges $e) {
            $confirmed = $e->revision;
        }
        $this->draft->save(Actors::editor('zoe'), 'page', 'late', $this->page('late', 'Late', []), null);

        try {
            $this->rel->rollback(Actors::publisher(), 'r_0001', discardDraft: true, draftRevision: $confirmed);
            self::fail('expected StaleDraft');
        } catch (StaleDraft $e) {
            self::assertSame($this->rev(), $e->currentRevision);
            self::assertSame(['page/late'], array_map(static fn ($c) => $c->key, $e->changesSince));
            self::assertSame('zoe', $e->changesSince[0]->byName);
        }
        self::assertSame('r_0002', $this->switch->liveId());
        self::assertNotNull($this->manifests->draft()->version('page', 'late'));

        $this->rel->rollback(Actors::publisher(), 'r_0001', discardDraft: true, draftRevision: $this->rev());
        self::assertSame('r_0001', $this->switch->liveId());
        self::assertNull($this->manifests->draft()->version('page', 'late'));
    }

    public function test_publish_repairs_a_pointer_that_disagrees_with_current(): void
    {
        $armed = false;
        $sw = $this->flakySwitch($armed);
        $this->rel = $this->services()->releases(20, $sw);
        $this->rel->publish(Actors::publisher(), 'one', $this->rev());
        $this->failNextSwitch($armed, fn () => $this->rel->publish(Actors::publisher(), 'two', $this->rev()));
        self::assertSame('r_0002', $this->manifests->currentId());
        self::assertSame('r_0001', $sw->liveId());

        // A publish that then fails to render still leaves the pointer repaired.
        $this->draft->patch(Actors::editor(), 'page', 'home', [['op' => 'insert_block', 'index' => 0, 'block' => ['type' => 'cta', 'label' => 'x', 'href' => '/missing/']]], $this->draft->get('page', 'home')->version);
        try {
            $this->rel->publish(Actors::publisher(), 'three', $this->rev());
            self::fail('expected RenderFailed');
        } catch (RenderFailed) {
        }
        self::assertSame('r_0002', $sw->liveId());
        self::assertSame('r_0002', $this->manifests->currentId());
        $repairs = $this->audit->read(50, null, 'release.repair');
        self::assertCount(1, $repairs);
        self::assertSame(['release' => 'r_0002'], $repairs[0]['details']);
    }

    public function test_rollback_and_rerender_repair_a_pointer_that_disagrees_with_current(): void
    {
        $armed = false;
        $sw = $this->flakySwitch($armed);
        $this->rel = $this->services()->releases(20, $sw);
        $this->rel->publish(Actors::publisher(), 'one', $this->rev());
        $this->failNextSwitch($armed, fn () => $this->rel->publish(Actors::publisher(), 'two', $this->rev()));

        try {
            $this->rel->rollback(Actors::publisher(), 'r_0099');
            self::fail('expected NotFound');
        } catch (NotFound) {
        }
        self::assertSame('r_0002', $sw->liveId());
        self::assertSame(['release' => 'r_0002'], $this->audit->read(1)[0]['details']);
        self::assertSame('release.repair', $this->audit->read(1)[0]['action']);

        $this->failNextSwitch($armed, fn () => $this->rel->rollback(Actors::publisher(), 'r_0001'));
        self::assertSame('r_0001', $this->manifests->currentId());
        self::assertSame('r_0002', $sw->liveId());
        $this->rel->rerender(Actors::publisher());
        self::assertSame('r_0003', $sw->liveId());
        self::assertSame('r_0003', $this->manifests->currentId());
        self::assertSame(['r_0001', 'r_0002'], array_map(static fn ($r) => $r['details']['release'], $this->audit->read(50, null, 'release.repair')));
    }

    public function test_publish_recovers_when_the_current_release_folder_is_missing(): void
    {
        $this->rel->publish(Actors::publisher(), 'one', $this->rev());
        $this->wipeRendered('r_0001');

        $m = $this->rel->publish(Actors::publisher(), 'two', $this->rev());

        self::assertSame('r_0002', $m->id);
        self::assertSame('r_0002', $this->switch->liveId());
        $rows = $this->audit->read(50, null, 'release.repair_failed');
        self::assertCount(1, $rows);
        self::assertSame('r_0001', $rows[0]['details']['release']);
        self::assertIsString($rows[0]['details']['error']);
    }

    public function test_rollback_works_when_the_current_release_folder_is_missing(): void
    {
        $this->rel->publish(Actors::publisher(), 'one', $this->rev());
        $this->put('page', 'home', $this->page('', 'Home 2', [['type' => 'text', 'body' => 'Two']]));
        $this->rel->publish(Actors::publisher(), 'two', $this->rev());
        $this->wipeRendered('r_0002');

        $m = $this->rel->rollback(Actors::publisher(), 'r_0001');

        self::assertSame('r_0001', $m->id);
        self::assertSame('r_0001', $this->switch->liveId());
        self::assertCount(1, $this->audit->read(50, null, 'release.repair_failed'));
    }

    public function test_rerender_works_when_the_current_release_folder_is_missing(): void
    {
        $this->rel->publish(Actors::publisher(), 'one', $this->rev());
        $this->wipeRendered('r_0001');

        $m = $this->rel->rerender(Actors::publisher());

        self::assertSame('r_0002', $m->id);
        self::assertSame('r_0002', $this->switch->liveId());
        self::assertDirectoryExists($this->site->paths->rendered('r_0002'));
        self::assertCount(1, $this->audit->read(50, null, 'release.repair_failed'));
    }

    private function wipeRendered(string $id): void
    {
        $dir = $this->site->paths->rendered($id);
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }

    public function test_prune_failure_does_not_fail_the_publish(): void
    {
        $p = $this->site->paths;
        $failing = new class ($p, $this->manifests, $this->switch) extends Retention {
            public function prune(int $keepCount): array
            {
                throw new \RuntimeException('disk on fire');
            }
        };
        $this->rel = $this->services()->releases(1, null, $failing);

        $m = $this->rel->publish(Actors::publisher(), 'one', $this->rev());

        self::assertSame('r_0001', $m->id);
        self::assertSame('ready', $this->manifests->release('r_0001')->status);
        self::assertSame('r_0001', $this->switch->liveId());
        $rows = $this->audit->read(2);
        self::assertSame('release.prune_failed', $rows[0]['action']);
        self::assertSame(['release' => 'r_0001', 'error' => 'disk on fire'], $rows[0]['details']);
        self::assertSame('release.publish', $rows[1]['action']);
    }

    public function test_failure_handler_errors_do_not_hide_the_render_failure(): void
    {
        $this->rel->publish(Actors::publisher(), 'one', $this->rev());
        $releases = $this->site->paths->releases();
        // Renders a broken route and makes the release manifests unwritable, so saving the 'failed' status throws.
        $sabotage = new class ($releases) implements RouteProvider {
            public function __construct(private string $dir)
            {
            }

            public function routes(ContentSnapshot $c, \Twig\Environment $twig, RenderMode $mode, string $baseUrl): iterable
            {
                chmod($this->dir, 0555);
                yield new Route('broken.html', static fn (): string => throw new \Twig\Error\RuntimeError('boom'));
            }
        };
        $this->rel = $this->services()->releases(20, null, null, $this->services()->rendererWith($sabotage));
        try {
            $this->rel->publish(Actors::publisher(), 'two', $this->rev());
            self::fail('expected RenderFailed');
        } catch (RenderFailed $e) {
            self::assertStringContainsString('boom', implode("\n", $e->problems));
        } finally {
            chmod($releases, 0775);
        }
        self::assertSame('r_0001', $this->switch->liveId());
        self::assertSame('rendering', $this->manifests->release('r_0002')->status);
        self::assertSame('release.failed', $this->audit->read(1)[0]['action']);
    }

    public function test_failed_rollback_to_pruned_release_leaves_no_folder_behind(): void
    {
        $this->rel = $this->services()->releases(1);
        $this->rel->publish(Actors::publisher(), 'one', $this->rev());
        $this->put('page', 'home', $this->page('', 'Home 2', [['type' => 'text', 'body' => 'Two']]));
        $this->rel->publish(Actors::publisher(), 'two', $this->rev());
        $releasesDir = $this->site->paths->public . '/releases';
        // A temp folder left by an earlier crashed rollback is never trusted and gets cleaned up.
        mkdir("$releasesDir/.r_0001.tmp.0123456789ab");
        file_put_contents("$releasesDir/.r_0001.tmp.0123456789ab/index.html", 'half');
        $this->site->writeTemplate('blocks/text.html.twig', '<section class="text">{{ no_such_variable.x }}</section>');

        try {
            $this->rel->rollback(Actors::publisher(), 'r_0001');
            self::fail('expected RenderFailed');
        } catch (RenderFailed) {
        }
        self::assertDirectoryDoesNotExist($this->site->paths->rendered('r_0001'));
        self::assertSame([], glob("$releasesDir/.r_*", GLOB_NOSORT) ?: []);
        self::assertSame('r_0002', $this->switch->liveId());
    }

    public function test_csp_holds_the_media_origin(): void
    {
        $storage = new StorageConfig('s3', 'https://s3.example.com', 'eu-central-1', 'media-bucket', 'AKIAEXAMPLE', 'secret', self::CDN . '/site-a');
        $app = $this->site->boot(new Config('https://example.com', false, 20, [], cspOrigins: ['https://x.example.org'], storage: $storage), new FakeBucket());
        self::assertSame(['https://x.example.org', self::CDN], $app->config->siteCspOrigins());
        $m = $app->releases->publish(Actors::publisher(), 'one', $this->rev());

        $htaccess = (string) file_get_contents($this->site->paths->rendered($m->id) . '/.htaccess');
        self::assertStringContainsString('"' . FixedRoutes::csp(['https://x.example.org', self::CDN]) . '"', $htaccess);
        self::assertStringContainsString("default-src 'self' https://x.example.org " . self::CDN . ';', $htaccess);
        self::assertStringContainsString("img-src 'self' data: https://x.example.org " . self::CDN . ';', $htaccess);
        self::assertSame(self::CDN . '/site-a', $m->mediaBase);
    }

    public function test_release_records_the_media_base(): void
    {
        $one = $this->rel->publish(Actors::publisher(), 'one', $this->rev());
        self::assertSame('', $one->mediaBase);
        self::assertSame('', $this->manifests->release('r_0001')->mediaBase);

        $this->put('page', 'home', $this->page('', 'Home 2', [['type' => 'text', 'body' => 'Two']]));
        $this->services(self::CDN)->releases()->publish(Actors::publisher(), 'two', $this->rev());
        self::assertSame(self::CDN, $this->manifests->release('r_0002')->mediaBase);
        $raw = json_decode((string) file_get_contents($this->site->paths->releases() . '/r_0002.json'), true);
        self::assertSame(self::CDN, $raw['mediaBase']);
    }

    public function test_rollback_re_renders_a_release_with_another_base(): void
    {
        $id = 'm_0123456789ab';
        $this->draft->putMedia(null, $id, [
            'file' => "$id/original.jpg", 'variants' => [480 => "$id/480.jpg"], 'mime' => 'image/jpeg', 'width' => 1200, 'height' => 800,
            'bytes' => 1234, 'sha256' => str_repeat('a', 64), 'alt' => 'A cat',
        ], null, 'media.add');
        $this->put('page', 'home', $this->page('', 'Home', [['type' => 'hero', 'title' => 'Hi', 'image' => $id]]));
        $this->rel->publish(Actors::publisher(), 'one', $this->rev());
        $index = $this->site->paths->rendered('r_0001') . '/index.html';
        self::assertStringContainsString('src="/media/' . $id . '/original.jpg"', (string) file_get_contents($index));
        file_put_contents($this->site->paths->rendered('r_0001') . '/stale.txt', 'from the old render');
        $this->put('page', 'about', $this->page('about', 'About 2', [['type' => 'text', 'body' => 'Two']]));
        $this->rel->publish(Actors::publisher(), 'two', $this->rev());

        $this->services(self::CDN)->releases()->rollback(Actors::publisher(), 'r_0001');

        self::assertSame('r_0001', $this->switch->liveId());
        $html = (string) file_get_contents($index);
        self::assertStringContainsString('src="' . self::CDN . '/media/' . $id . '/original.jpg"', $html);
        self::assertStringNotContainsString('src="/media/', $html);
        self::assertFileDoesNotExist($this->site->paths->rendered('r_0001') . '/stale.txt');
        self::assertSame(self::CDN, $this->manifests->release('r_0001')->mediaBase);
        self::assertSame('ready', $this->manifests->release('r_0001')->status);
        self::assertSame([], glob($this->site->paths->public . '/releases/.r_*', GLOB_NOSORT) ?: []);
    }

    public function test_failed_re_render_for_another_base_keeps_the_old_folder(): void
    {
        $this->rel->publish(Actors::publisher(), 'one', $this->rev());
        $this->put('page', 'home', $this->page('', 'Home 2', [['type' => 'text', 'body' => 'Two']]));
        $this->rel->publish(Actors::publisher(), 'two', $this->rev());
        $index = $this->site->paths->rendered('r_0001') . '/index.html';
        $before = (string) file_get_contents($index);
        $this->site->writeTemplate('blocks/text.html.twig', '<section class="text">{{ no_such_variable.x }}</section>');

        try {
            $this->services(self::CDN)->releases()->rollback(Actors::publisher(), 'r_0001');
            self::fail('expected RenderFailed');
        } catch (RenderFailed) {
        }
        self::assertSame($before, file_get_contents($index));
        self::assertSame('', $this->manifests->release('r_0001')->mediaBase);
        self::assertSame('r_0002', $this->switch->liveId());
        self::assertSame([], glob($this->site->paths->public . '/releases/.r_*', GLOB_NOSORT) ?: []);
    }

    public function test_rollback_to_the_live_release_leaves_its_folder_alone(): void
    {
        $this->rel->publish(Actors::publisher(), 'one', $this->rev());
        $index = $this->site->paths->rendered('r_0001') . '/index.html';
        file_put_contents($index, 'as rendered');
        touch($index, 1_000_000_000);
        clearstatcache();

        $this->services(self::CDN)->releases()->rollback(Actors::publisher(), 'r_0001');

        clearstatcache();
        self::assertSame('r_0001', $this->switch->liveId());
        self::assertSame('as rendered', file_get_contents($index));
        self::assertSame(1_000_000_000, filemtime($index));
        self::assertSame('', $this->manifests->release('r_0001')->mediaBase);
        self::assertSame('release.rollback', $this->audit->read(1)[0]['action']);
    }

    public function test_rollback_with_the_same_base_does_not_render(): void
    {
        $rel = $this->services(self::CDN)->releases();
        $rel->publish(Actors::publisher(), 'one', $this->rev());
        $this->put('page', 'home', $this->page('', 'Home 2', [['type' => 'text', 'body' => 'Two']]));
        $rel->publish(Actors::publisher(), 'two', $this->rev());
        $index = $this->site->paths->rendered('r_0001') . '/index.html';
        file_put_contents($index, 'as rendered');
        touch($index, 1_000_000_000);
        clearstatcache();

        $this->services(self::CDN)->releases()->rollback(Actors::publisher(), 'r_0001');

        clearstatcache();
        self::assertSame('r_0001', $this->switch->liveId());
        self::assertSame('as rendered', file_get_contents($index));
        self::assertSame(1_000_000_000, filemtime($index));
        self::assertSame(self::CDN, $this->manifests->release('r_0001')->mediaBase);
    }

    /** A switch whose symlink rename fails once when armed, after current.json was written; the old pointer is kept. */
    private function flakySwitch(bool &$armed): LiveSwitch
    {
        $dir = $this->site->paths->public . '/releases';
        return new LiveSwitch($this->site->paths, $this->manifests, static function (string $target, string $link) use (&$armed, $dir): bool {
            if ($armed) {
                $armed = false;
                rename("$dir/current", "$dir/current.kept");
                mkdir("$dir/current");
                touch("$dir/current/blocker");
            }
            return symlink($target, $link);
        });
    }

    /** Runs $f with the switch armed, expects the pointer switch to fail, then restores the old pointer. */
    private function failNextSwitch(bool &$armed, \Closure $f): void
    {
        $dir = $this->site->paths->public . '/releases';
        $armed = true;
        try {
            $f();
            self::fail('expected the pointer switch to fail');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Cannot switch', $e->getMessage());
        }
        unlink("$dir/current/blocker");
        rmdir("$dir/current");
        rename("$dir/current.kept", "$dir/current");
    }

    private function services(string $mediaBase = ''): SiteServices
    {
        return new SiteServices($this->site, $this->clock, $mediaBase);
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
