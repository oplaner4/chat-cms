<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Draft;

use ChatCms\Draft\DraftService;
use ChatCms\Error\Conflict;
use ChatCms\Error\Forbidden;
use ChatCms\Error\NotAllowed;
use ChatCms\Error\NotFound;
use ChatCms\Error\SlugTaken;
use ChatCms\Error\UnknownType;
use ChatCms\Error\ValidationFailed;
use ChatCms\Schema\ContentValidator;
use ChatCms\Schema\SchemaRegistry;
use ChatCms\Store\AuditLog;
use ChatCms\Store\EntryStore;
use ChatCms\Store\Manifest;
use ChatCms\Store\ManifestStore;
use ChatCms\Store\WriteLock;
use ChatCms\Tests\Support\Actors;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class DraftServiceTest extends TestCase
{
    private TempSite $site;
    private DraftService $svc;
    private EntryStore $entries;
    private ManifestStore $manifests;
    private AuditLog $audit;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
        $p = $this->site->paths;
        $schema = SchemaRegistry::fromFile($p->schemaFile());
        $clock = new FixedClock('2026-12-03T10:00:00Z');
        $this->entries = new EntryStore($p);
        $this->manifests = new ManifestStore($p);
        $this->audit = new AuditLog($p, $clock);
        $this->svc = new DraftService($schema, new ContentValidator($schema), $this->entries, $this->manifests, new WriteLock($p), $this->audit, $clock);
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    private function page(string $slug): array
    {
        return ['slug' => $slug, 'title' => 'T', 'description' => 'D', 'blocks' => []];
    }

    public function test_create_then_update_with_base_version(): void
    {
        $ed = Actors::editor();
        self::assertSame(1, $this->svc->save($ed, 'page', 'home', $this->page(''), null));
        self::assertSame(2, $this->svc->save($ed, 'page', 'home', $this->page(''), 1));
        self::assertSame(2, $this->svc->get('page', 'home')->version);
        self::assertSame(2, $this->manifests->draft()->revision);
    }

    public function test_stale_base_version_conflicts_and_writes_nothing(): void
    {
        $this->svc->save(Actors::editor('ann'), 'page', 'home', $this->page(''), null);
        $this->svc->save(Actors::editor('ann'), 'page', 'home', $this->page(''), 1);
        try {
            $this->svc->save(Actors::editor('bob'), 'page', 'home', $this->page(''), 1);
            self::fail();
        } catch (Conflict $e) {
            self::assertSame(2, $e->currentVersion);
            self::assertSame('ann', $e->by);
            self::assertSame('2026-12-03T10:00:00Z', $e->at);
        }
        self::assertSame([1, 2], $this->entries->versions('page', 'home'));
    }

    public function test_create_with_base_version_or_update_without_conflicts(): void
    {
        try {
            $this->svc->save(Actors::editor(), 'page', 'new', $this->page('new'), 1);
            self::fail();
        } catch (NotFound $e) {
            self::assertSame('page/new (not in the draft; create it without base_version)', $e->what);
        }
        self::assertSame([], $this->entries->versions('page', 'new'));
        $this->svc->save(Actors::editor('ann'), 'page', 'new', $this->page('new'), null);
        try {
            $this->svc->save(Actors::editor(), 'page', 'new', $this->page('new'), null);
            self::fail();
        } catch (Conflict $e) {
            self::assertSame(1, $e->currentVersion);
            self::assertSame('ann', $e->by);
        }
    }

    public function test_invalid_data_is_rejected_with_field_errors(): void
    {
        try {
            $this->svc->save(Actors::editor(), 'page', 'x', ['slug' => 'x'], null);
            self::fail();
        } catch (ValidationFailed $e) {
            self::assertNotEmpty($e->errors);
        }
        self::assertSame([], $this->entries->versions('page', 'x'));
        self::assertSame(0, $this->manifests->draft()->revision);
    }

    public function test_slug_must_be_unique_and_not_reserved(): void
    {
        $this->svc->save(Actors::editor(), 'page', 'a', $this->page('about'), null);
        try {
            $this->svc->save(Actors::editor(), 'page', 'b', $this->page('about'), null);
            self::fail();
        } catch (SlugTaken $e) {
            self::assertSame('page/a', $e->byEntry);
        }
        foreach ([
            'media/x' => 'is reserved (cannot start with media)',
            '_preview' => 'is reserved (cannot start with _preview)',
            'signin' => 'is reserved (cannot start with signin)',
            'signout/x' => 'is reserved (cannot start with signout)',
            'About Us' => 'must be lowercase letters, digits and hyphens, separated by /',
            'a//b' => 'must be lowercase letters, digits and hyphens, separated by /',
        ] as $slug => $msg) {
            try {
                $this->svc->save(Actors::editor(), 'page', 'c', $this->page($slug), null);
                self::fail("accepted $slug");
            } catch (ValidationFailed $e) {
                self::assertSame('/slug', $e->errors[0]->path);
                self::assertSame($msg, $e->errors[0]->message);
            }
        }
        self::assertSame([], $this->entries->versions('page', 'c'));
    }

    /** Characterization: when a save breaks several rules, the first check in this order decides the error. */
    public function test_save_check_order(): void
    {
        $this->svc->save(Actors::editor('ann'), 'page', 'a', $this->page('taken'), null);
        $this->svc->save(Actors::editor('ann'), 'page', 'a', $this->page('taken'), 1);
        $cases = [
            'role before singleton id' => [fn () => $this->svc->save(Actors::editor(), 'guidelines', 'other', [], 5), Forbidden::class],
            'singleton id before base' => [fn () => $this->svc->save(Actors::publisher(), 'guidelines', 'other', [], 5), NotFound::class],
            'entry id before base' => [fn () => $this->svc->save(Actors::editor(), 'page', 'Bad Id', [], 5), \ChatCms\Error\InvalidId::class],
            'conflict before validation' => [fn () => $this->svc->save(Actors::editor(), 'page', 'a', ['slug' => 'taken'], 1), Conflict::class],
            'missing before validation' => [fn () => $this->svc->save(Actors::editor(), 'page', 'b', ['slug' => 'taken'], 1), NotFound::class],
            'validation before slug' => [fn () => $this->svc->save(Actors::editor(), 'page', 'b', ['slug' => 'taken', 'title' => 'T'], null), ValidationFailed::class],
            'bad slug before taken check' => [fn () => $this->svc->save(Actors::editor(), 'page', 'b', $this->page('Taken'), null), ValidationFailed::class],
            'slug taken' => [fn () => $this->svc->save(Actors::editor(), 'page', 'b', $this->page('taken'), null), SlugTaken::class],
        ];
        foreach ($cases as $label => [$fn, $class]) {
            try {
                $fn();
                self::fail("$label: accepted");
            } catch (\PHPUnit\Framework\AssertionFailedError $e) {
                throw $e;
            } catch (\Throwable $e) {
                self::assertSame($class, $e::class, "$label: " . $e->getMessage());
            }
        }
        self::assertSame(2, $this->manifests->draft()->revision);
    }

    /** Characterization: a page keeps its own slug; an unchanged slug records no redirect; the audit row carries `from` only for restores. */
    public function test_resave_keeps_slug_and_audit_details(): void
    {
        $ed = Actors::editor();
        $this->svc->save($ed, 'page', 'a', $this->page('x'), null);
        $this->svc->save($ed, 'settings', 'settings', ['siteName' => 'S'], null);
        self::assertSame(2, $this->svc->save($ed, 'page', 'a', $this->page('x'), 1));
        self::assertSame([], $this->manifests->draft()->redirects);
        self::assertSame(1, $this->svc->save($ed, 'page', 'b', $this->page('y'), null));
        self::assertSame(3, $this->svc->restore($ed, 'page', 'a', 1));
        $draft = $this->manifests->draft();
        self::assertSame(['page/a' => 3, 'settings/settings' => 1, 'page/b' => 1], $draft->entries);
        self::assertSame(5, $draft->revision);
        self::assertSame(['page/a' => 5, 'settings/settings' => 2, 'page/b' => 4], $draft->changedAt);
        self::assertSame(['key' => 'page/a', 'version' => 3, 'from' => 1], $this->audit->read(1)[0]['details']);
    }

    public function test_write_role_is_enforced(): void
    {
        $this->expectException(Forbidden::class);
        $this->svc->save(Actors::editor(), 'guidelines', 'guidelines', ['text' => 'x'], null);
    }

    public function test_publisher_may_write_publisher_types(): void
    {
        self::assertSame(1, $this->svc->save(Actors::publisher(), 'guidelines', 'guidelines', ['text' => 'x'], null));
    }

    public function test_singleton_id_must_equal_type(): void
    {
        $this->expectException(NotFound::class);
        $this->svc->save(Actors::publisher(), 'guidelines', 'other', ['text' => 'x'], null);
    }

    public function test_singletons_cannot_be_deleted(): void
    {
        $this->svc->save(Actors::editor(), 'settings', 'settings', ['siteName' => 'S'], null);
        try {
            $this->svc->delete(Actors::publisher(), 'settings', 'settings', 1);
            self::fail();
        } catch (NotAllowed $e) {
            self::assertSame('singletons cannot be deleted', $e->reason);
        }
        self::assertSame(1, $this->manifests->draft()->version('settings', 'settings'));
    }

    public function test_media_entries_cannot_be_changed_here(): void
    {
        $this->entries->append('media', 'm_0123456789ab', ['file' => 'x.png'], \ChatCms\Store\VersionMeta::from(Actors::publisher(), new FixedClock('2026-12-03T10:00:00Z'), null));
        foreach ([
            fn () => $this->svc->save(Actors::publisher(), 'media', 'm_0123456789ab', [], null),
            fn () => $this->svc->delete(Actors::publisher(), 'media', 'm_0123456789ab', 1),
            fn () => $this->svc->restore(Actors::publisher(), 'media', 'm_0123456789ab', 1),
        ] as $f) {
            try {
                $f();
                self::fail();
            } catch (NotAllowed $e) {
                self::assertSame('media is changed through uploads, not entry tools', $e->reason);
            }
        }
    }

    public function test_unknown_type(): void
    {
        $this->expectException(UnknownType::class);
        $this->svc->save(Actors::editor(), 'nope', 'a', [], null);
    }

    public function test_slug_change_records_redirect(): void
    {
        $ed = Actors::editor();
        $this->svc->save($ed, 'page', 'a', $this->page('old'), null);
        $this->svc->save($ed, 'page', 'a', $this->page('new'), 1);
        self::assertSame(['old' => 'new'], $this->manifests->draft()->redirects);
    }

    public function test_delete_and_restore(): void
    {
        $ed = Actors::editor();
        $this->svc->save($ed, 'page', 'a', $this->page('a'), null);
        $this->svc->delete($ed, 'page', 'a', 1);
        self::assertNull($this->manifests->draft()->version('page', 'a'));
        self::assertSame(2, $this->svc->restore($ed, 'page', 'a', 1));
        self::assertSame('a', $this->svc->get('page', 'a')->data['slug']);
        self::assertSame([2, 1], array_map(fn ($v) => $v->version, $this->svc->history('page', 'a')));
    }

    public function test_delete_with_stale_version_conflicts(): void
    {
        $this->svc->save(Actors::editor(), 'page', 'a', $this->page('a'), null);
        $this->svc->save(Actors::editor(), 'page', 'a', $this->page('a'), 1);
        $this->expectException(Conflict::class);
        $this->svc->delete(Actors::editor(), 'page', 'a', 1);
    }

    public function test_get_unknown_throws_not_found(): void
    {
        $this->expectException(NotFound::class);
        $this->svc->get('page', 'nope');
    }

    public function test_get_specific_version(): void
    {
        $this->svc->save(Actors::editor(), 'page', 'a', $this->page('a'), null);
        $this->svc->save(Actors::editor(), 'page', 'a', $this->page('b'), 1);
        self::assertSame('a', $this->svc->get('page', 'a', 1)->data['slug']);
    }

    public function test_list_sorted_with_changed_flag_and_slug(): void
    {
        $ed = Actors::editor('ann');
        $this->svc->save($ed, 'page', 'b', $this->page('b'), null);
        $this->svc->save($ed, 'page', 'a', $this->page('a'), null);
        $this->svc->save($ed, 'settings', 'settings', ['siteName' => 'S'], null);
        $all = $this->svc->list();
        self::assertSame(['page/a', 'page/b', 'settings/settings'], array_map(fn ($s) => $s->key, $all));
        self::assertTrue($all[0]->changed);
        self::assertSame('a', $all[0]->slug);
        self::assertNull($all[2]->slug);
        self::assertSame('ann', $all[0]->lastByName);
        self::assertCount(2, $this->svc->list('page'));

        $live = new Manifest();
        $live->id = 'r_0001';
        $live->entries = ['page/a' => 1];
        $this->manifests->saveRelease($live);
        $this->manifests->setCurrentId('r_0001');
        $byKey = [];
        foreach ($this->svc->list() as $s) {
            $byKey[$s->key] = $s->changed;
        }
        self::assertSame(['page/a' => false, 'page/b' => true, 'settings/settings' => true], $byKey);
    }

    public function test_changes_since_revision(): void
    {
        $ed = Actors::editor('ann');
        $this->svc->save($ed, 'page', 'a', $this->page('a'), null);
        $rev = $this->svc->changes()->revision;
        $this->svc->save($ed, 'page', 'b', $this->page('b'), null);
        self::assertCount(2, $this->svc->changes()->changes);
        $since = $this->svc->changes($rev)->changes;
        self::assertCount(1, $since);
        self::assertSame('page/b', $since[0]->key);
        self::assertSame('added', $since[0]->kind);
        self::assertSame('ann', $since[0]->byName);
    }

    public function test_changes_reports_modified_and_removed_against_live(): void
    {
        $ed = Actors::editor();
        $this->svc->save($ed, 'page', 'a', $this->page('a'), null);
        $this->svc->save($ed, 'page', 'b', $this->page('b'), null);
        $live = new Manifest();
        $live->id = 'r_0001';
        $live->entries = ['page/a' => 1, 'page/b' => 1];
        $this->manifests->saveRelease($live);
        $this->manifests->setCurrentId('r_0001');
        self::assertSame([], $this->svc->changes()->changes);
        $rev = $this->svc->changes()->revision;
        $this->svc->save($ed, 'page', 'a', $this->page('a'), 1);
        $this->svc->delete($ed, 'page', 'b', 1);
        $kinds = [];
        foreach ($this->svc->changes($rev)->changes as $c) {
            $kinds[$c->key] = [$c->kind, $c->byName];
        }
        self::assertSame(['page/a' => ['modified', 'ed'], 'page/b' => ['removed', null]], $kinds);
        self::assertCount(1, $this->svc->changes($rev + 1)->changes);
    }

    public function test_media_exists_checks_draft(): void
    {
        self::assertFalse($this->svc->mediaExists('m_0123456789ab'));
        $d = $this->manifests->draft();
        $d->entries['media/m_0123456789ab'] = 1;
        $this->manifests->saveDraft($d);
        self::assertTrue($this->svc->mediaExists('m_0123456789ab'));
    }

    public function test_concurrent_saves_to_one_entry_conflict(): void
    {
        $this->svc->save(Actors::editor(), 'page', 'a', $this->page('a'), null);
        $p = $this->site->paths;
        $procs = [];
        for ($i = 0; $i < 6; $i++) {
            $cmd = [PHP_BINARY, __DIR__ . '/../../Support/save_entry.php', $p->app, $p->data, $p->public, 'page', 'a', "s$i", '1'];
            $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $procs[] = [$proc, $pipes];
        }
        $ok = 0;
        $conflict = 0;
        foreach ($procs as [$proc, $pipes]) {
            $out = trim((string) stream_get_contents($pipes[1]));
            $err = (string) stream_get_contents($pipes[2]);
            proc_close($proc);
            self::assertSame('', $err);
            $out === 'ok' ? $ok++ : ($out === 'conflict' ? $conflict++ : self::fail("unexpected output: $out"));
        }
        self::assertSame(1, $ok);
        self::assertSame(5, $conflict);
        self::assertSame([1, 2], $this->entries->versions('page', 'a'));
    }

    public function test_every_write_is_audited(): void
    {
        $this->svc->save(Actors::editor('ann'), 'page', 'a', $this->page('a'), null);
        $row = $this->audit->read(1)[0];
        self::assertSame('entry.save', $row['action']);
        self::assertSame('page/a', $row['details']['key']);
        self::assertSame(1, $row['details']['version']);
        self::assertSame('ann', $row['userName']);

        $this->svc->delete(Actors::editor('ann'), 'page', 'a', 1);
        $row = $this->audit->read(1)[0];
        self::assertSame(['key' => 'page/a', 'version' => 1], $row['details']);
        self::assertSame('entry.delete', $row['action']);

        $this->svc->restore(Actors::editor('ann'), 'page', 'a', 1);
        $row = $this->audit->read(1)[0];
        self::assertSame('entry.restore', $row['action']);
        self::assertSame(['key' => 'page/a', 'version' => 2, 'from' => 1], $row['details']);
    }

    public function test_new_page_at_redirect_source_prunes_the_redirect(): void
    {
        $ed = Actors::editor();
        $this->svc->save($ed, 'page', 'a', $this->page('old'), null);
        $this->svc->save($ed, 'page', 'a', $this->page('new'), 1);
        self::assertSame(['old' => 'new'], $this->manifests->draft()->redirects);
        $this->svc->save($ed, 'page', 'b', $this->page('old'), null);
        self::assertSame([], $this->manifests->draft()->redirects);
        self::assertSame('new', $this->svc->get('page', 'a')->data['slug']);
    }

    public function test_restore_at_redirect_source_prunes_the_redirect(): void
    {
        $ed = Actors::editor();
        $this->svc->save($ed, 'page', 'b', $this->page('old'), null);
        $this->svc->delete($ed, 'page', 'b', 1);
        $this->svc->save($ed, 'page', 'a', $this->page('x'), null);
        $this->svc->save($ed, 'page', 'a', $this->page('new'), 1);
        $d = $this->manifests->draft();
        $d->redirects = ['old' => 'new'];
        $this->manifests->saveDraft($d);
        $this->svc->restore($ed, 'page', 'b', 1);
        self::assertSame([], $this->manifests->draft()->redirects);
    }

    public function test_failures_change_neither_revision_nor_audit(): void
    {
        $ed = Actors::editor();
        $this->svc->save($ed, 'page', 'a', $this->page('a'), null);
        $rev = $this->manifests->draft()->revision;
        $rows = count($this->audit->read(100));
        $attempts = [
            fn () => $this->svc->save($ed, 'page', 'a', $this->page('a'), null),
            fn () => $this->svc->save($ed, 'page', 'b', $this->page('a'), null),
            fn () => $this->svc->save($ed, 'guidelines', 'guidelines', ['text' => 'x'], null),
            fn () => $this->svc->save($ed, 'page', 'c', ['slug' => 'c'], null),
            fn () => $this->svc->delete($ed, 'page', 'a', 9),
        ];
        foreach ($attempts as $f) {
            try {
                $f();
                self::fail('expected failure');
            } catch (\ChatCms\Error\DomainError) {
            }
        }
        self::assertSame($rev, $this->manifests->draft()->revision);
        self::assertCount($rows, $this->audit->read(100));
    }

    public function test_restore_fails_when_slug_is_now_taken(): void
    {
        $ed = Actors::editor();
        $this->svc->save($ed, 'page', 'a', $this->page('about'), null);
        $this->svc->delete($ed, 'page', 'a', 1);
        $this->svc->save($ed, 'page', 'b', $this->page('about'), null);
        $rev = $this->manifests->draft()->revision;
        try {
            $this->svc->restore($ed, 'page', 'a', 1);
            self::fail();
        } catch (SlugTaken $e) {
            self::assertSame('page/b', $e->byEntry);
        }
        self::assertSame($rev, $this->manifests->draft()->revision);
        self::assertSame([1], $this->entries->versions('page', 'a'));
    }

    public function test_patch_saves_validated_new_version(): void
    {
        $ed = Actors::editor();
        $this->svc->save($ed, 'page', 'a', $this->page('a'), null);
        self::assertSame(2, $this->svc->patch($ed, 'page', 'a', [['op' => 'set', 'path' => '/title', 'value' => 'New']], 1, 'rename'));
        self::assertSame('New', $this->svc->get('page', 'a')->data['title']);
        $row = $this->audit->read(1)[0];
        self::assertSame('entry.save', $row['action']);
        self::assertTrue($row['details']['patched']);
        self::assertSame(2, $row['details']['version']);
        $this->expectException(ValidationFailed::class);
        $this->svc->patch($ed, 'page', 'a', [['op' => 'set', 'path' => '/title', 'value' => 5]], 2);
    }

    public function test_patch_with_stale_base_conflicts(): void
    {
        $ed = Actors::editor();
        $this->svc->save($ed, 'page', 'a', $this->page('a'), null);
        $this->svc->save($ed, 'page', 'a', $this->page('a'), 1);
        $this->expectException(Conflict::class);
        $this->svc->patch($ed, 'page', 'a', [['op' => 'set', 'path' => '/title', 'value' => 'N']], 1);
    }

    private static function mediaData(string $id, string $alt = 'Alt'): array
    {
        return ['file' => "$id/original.jpg", 'variants' => ['800' => "$id/w800.webp"], 'mime' => 'image/jpeg', 'width' => 1000, 'height' => 500, 'bytes' => 1234, 'sha256' => str_repeat('a', 64), 'alt' => $alt];
    }

    public function test_put_media_appends_version_and_audits(): void
    {
        $id = 'm_0123456789ab';
        $rev = $this->manifests->draft()->revision;
        self::assertSame(1, $this->svc->putMedia(Actors::editor(), $id, self::mediaData($id), null, 'media.add'));
        self::assertTrue($this->svc->mediaExists($id));
        $d = $this->manifests->draft();
        self::assertSame($rev + 1, $d->revision);
        self::assertSame($d->revision, $d->changedAt["media/$id"]);
        self::assertSame("$id/w800.webp", $this->svc->get('media', $id)->data['variants']['800']);
        $row = $this->audit->read(1)[0];
        self::assertSame('media.add', $row['action']);
        self::assertSame(['key' => "media/$id", 'version' => 1], $row['details']);

        self::assertSame(2, $this->svc->putMedia(Actors::editor(), $id, self::mediaData($id, 'New'), 1, 'media.update', true));
        try {
            $this->svc->putMedia(Actors::editor(), $id, self::mediaData($id, 'Again'), 1, 'media.update');
            self::fail('expected Conflict');
        } catch (Conflict $e) {
            self::assertSame(2, $e->currentVersion);
        }
    }

    public function test_put_media_validates_schema_id_and_text(): void
    {
        $id = 'm_0123456789ab';
        $cases = [
            '/bytes' => ['bytes' => 'many'] + self::mediaData($id),
            '/alt' => self::mediaData($id, ''),
            '/caption' => ['caption' => str_repeat('c', 1001)] + self::mediaData($id),
        ];
        foreach ($cases as $path => $data) {
            try {
                $this->svc->putMedia(Actors::editor(), $id, $data, null, 'media.add');
                self::fail("expected ValidationFailed for $path");
            } catch (ValidationFailed $e) {
                self::assertContains($path, array_map(static fn ($f) => $f->path, $e->errors));
            }
        }
        $pdf = ['file' => "$id/original.pdf", 'variants' => [], 'mime' => 'application/pdf', 'bytes' => 10, 'sha256' => str_repeat('b', 64), 'alt' => ''];
        self::assertSame(1, $this->svc->putMedia(null, $id, $pdf, null, 'media.add'));
        $this->expectException(\ChatCms\Error\InvalidId::class);
        $this->svc->putMedia(Actors::editor(), '../etc', self::mediaData('x'), null, 'media.add');
    }

    public function test_remove_media_takes_it_out_of_the_draft(): void
    {
        $id = 'm_0123456789ab';
        $this->svc->removeMedia(Actors::editor(), $id, 'media.delete');   // absent: no-op
        self::assertSame(0, $this->manifests->draft()->revision);
        self::assertSame([], $this->audit->read());
        $this->svc->putMedia(Actors::editor(), $id, self::mediaData($id), null, 'media.add');
        $this->svc->removeMedia(Actors::editor(), $id, 'media.delete');
        $d = $this->manifests->draft();
        self::assertFalse($this->svc->mediaExists($id));
        self::assertSame(2, $d->revision);
        self::assertSame(2, $d->changedAt["media/$id"]);
        self::assertSame('media.delete', $this->audit->read(1)[0]['action']);
        self::assertSame([1], $this->entries->versions('media', $id), 'versions stay');
    }
}
