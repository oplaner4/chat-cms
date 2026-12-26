<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Draft;

use ChatCms\Error\Conflict;
use ChatCms\Error\ContentInvalid;
use ChatCms\Error\EntryInUse;
use ChatCms\Error\NotAllowed;
use ChatCms\Error\NotFound;
use ChatCms\Error\ValidationFailed;
use ChatCms\Media\MediaUrl;
use ChatCms\Render\ContentSnapshot;
use ChatCms\Schema\Kind;
use ChatCms\Store\Manifest;
use ChatCms\Tests\Support\Actors;
use ChatCms\Tests\Support\EventsSchema;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\SiteServices;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class CollectionsTest extends TestCase
{
    private const array CONCERT = ['title' => 'Concert', 'date' => '2027-06-12'];

    private TempSite $site;
    private SiteServices $s;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
        $this->useSchema(EventsSchema::array());
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    private function useSchema(array $schema): void
    {
        $this->site->writeSchema($schema);
        $this->s = new SiteServices($this->site, new FixedClock('2026-12-26T10:00:00Z'));
    }

    private function save(string $type, string $id, array $data, ?int $base = null): int
    {
        return $this->s->draft->save(Actors::editor(), $type, $id, $data, $base);
    }

    private function delete(string $type, string $id, int $base): void
    {
        $this->s->draft->delete(Actors::editor(), $type, $id, $base);
    }

    private function snapshot(Manifest $m): ContentSnapshot
    {
        return ContentSnapshot::load($m, $this->s->entries, $this->s->schema, $this->s->validator, new MediaUrl());
    }

    private function assertMissingVenue(callable $do): void
    {
        try {
            $do();
            self::fail('expected ValidationFailed');
        } catch (ValidationFailed $e) {
            self::assertSame(["/venue: venue 'town-hall' does not exist"], array_map(static fn ($f): string => "$f->path: $f->message", $e->errors));
        }
    }

    public function test_save_checks_references(): void
    {
        $event = self::CONCERT + ['venue' => 'town-hall'];
        $this->assertMissingVenue(fn () => $this->save('event', 'concert', $event));
        $this->save('venue', 'town-hall', ['name' => 'Town hall']);
        self::assertSame(1, $this->save('event', 'concert', $event));
    }

    public function test_an_entry_may_refer_to_itself_on_its_first_save(): void
    {
        self::assertSame(1, $this->save('event', 'a', self::CONCERT + ['related' => ['a']]));
        $this->delete('event', 'a', 1);
        $this->expectException(NotFound::class);
        $this->s->draft->get('event', 'a');
    }

    public function test_delete_is_refused_while_referenced(): void
    {
        $this->save('venue', 'town-hall', ['name' => 'Town hall']);
        $this->save('event', 'fair', self::CONCERT + ['venue' => 'town-hall']);
        $this->save('event', 'concert', self::CONCERT + ['venue' => 'town-hall']);
        $revision = $this->s->manifests->draft()->revision;
        try {
            $this->delete('venue', 'town-hall', 1);
            self::fail('expected EntryInUse');
        } catch (EntryInUse $e) {
            self::assertSame('venue/town-hall', $e->key);
            self::assertSame(['event/concert', 'event/fair'], $e->usedBy);
        }
        self::assertSame(1, $this->s->manifests->draft()->version('venue', 'town-hall'));
        self::assertSame($revision, $this->s->manifests->draft()->revision);

        $this->save('event', 'fair', self::CONCERT, 1);
        $this->save('event', 'concert', self::CONCERT, 1);
        $this->delete('venue', 'town-hall', 1);
        self::assertNull($this->s->manifests->draft()->version('venue', 'town-hall'));
    }

    public function test_an_entry_of_another_type_with_the_same_id_does_not_block(): void
    {
        $this->save('venue', 'hall', ['name' => 'Hall']);
        $this->save('event', 'hall', self::CONCERT);
        $this->save('event', 'b', self::CONCERT + ['related' => ['hall']]);
        $this->delete('venue', 'hall', 1);
        self::assertNull($this->s->manifests->draft()->version('venue', 'hall'));
    }

    public function test_delete_reports_a_stale_base_version_before_references(): void
    {
        $this->save('venue', 'town-hall', ['name' => 'Town hall']);
        $this->save('venue', 'town-hall', ['name' => 'Old town hall'], 1);
        $this->save('event', 'concert', self::CONCERT + ['venue' => 'town-hall']);
        $this->expectException(Conflict::class);
        $this->delete('venue', 'town-hall', 1);
    }

    public function test_a_referenced_page_cannot_be_deleted(): void
    {
        $this->useSchema(EventsSchema::array(['link' => ['kind' => 'collection', 'fields' => ['page' => ['type' => 'reference', 'to' => 'page']]]]));
        $this->save('page', 'about', ['slug' => 'about', 'title' => 'T', 'description' => 'D', 'blocks' => []]);
        $this->save('link', 'l', ['page' => 'about']);
        $this->expectException(EntryInUse::class);
        $this->delete('page', 'about', 1);
    }

    public function test_restore_with_a_missing_reference_is_refused(): void
    {
        $this->save('venue', 'town-hall', ['name' => 'Town hall']);
        $this->save('event', 'concert', self::CONCERT + ['venue' => 'town-hall']);
        $this->save('event', 'concert', self::CONCERT, 1);
        $this->delete('venue', 'town-hall', 1);
        $this->assertMissingVenue(fn () => $this->s->draft->restore(Actors::editor(), 'event', 'concert', 1));
    }

    public function test_delete_ignores_entries_of_a_type_the_schema_lost(): void
    {
        $this->save('venue', 'town-hall', ['name' => 'Town hall']);
        $this->save('event', 'concert', self::CONCERT);
        $schema = EventsSchema::array();
        unset($schema['types']['event']);
        $this->useSchema($schema);
        $this->delete('venue', 'town-hall', 1);
        self::assertNull($this->s->manifests->draft()->version('venue', 'town-hall'));
    }

    public function test_singletons_still_cannot_be_deleted(): void
    {
        $this->save('settings', 'settings', ['siteName' => 'S']);
        $this->expectExceptionObject(new NotAllowed('singletons cannot be deleted'));
        $this->delete('settings', 'settings', 1);
    }

    public function test_snapshot_holds_collections_and_checks_references(): void
    {
        $this->save('settings', 'settings', ['siteName' => 'S']);
        $this->save('venue', 'town-hall', ['name' => 'Town hall']);
        $this->save('event', 'concert', self::CONCERT + ['venue' => 'town-hall']);
        $this->save('event', '2024', self::CONCERT);
        $m = $this->s->manifests->draft();
        $c = $this->snapshot($m);
        self::assertSame([['id' => '2024', 'data' => self::CONCERT], ['id' => 'concert', 'data' => self::CONCERT + ['venue' => 'town-hall']]], $c->entries('event'));
        self::assertSame([], $c->entries('page'));
        self::assertSame(self::CONCERT, $c->entry('event', '2024'));
        self::assertNull($c->entry('event', 'ghost'));
        self::assertSame(Kind::Collection, $c->type('venue')?->kind);
        self::assertSame(Kind::Page, $c->type('page')?->kind);
        self::assertNull($c->type('settings'));
        self::assertNull($c->type('media'));
        self::assertNull($c->type('ghost'));

        unset($m->entries['venue/town-hall']);
        try {
            $this->snapshot($m);
            self::fail('expected ContentInvalid');
        } catch (ContentInvalid $e) {
            self::assertSame(['event/concert'], array_keys($e->byEntry));
            self::assertSame("venue 'town-hall' does not exist", $e->byEntry['event/concert'][0]->message);
        }
    }
}
