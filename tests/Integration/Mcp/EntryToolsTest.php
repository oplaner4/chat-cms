<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Mcp;

use ChatCms\Tests\Support\EventsSchema;
use ChatCms\Tests\Support\McpHarness;
use PHPUnit\Framework\TestCase;

final class EntryToolsTest extends TestCase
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

    private function patchTitle(string $title, int $base, string $as = 'alice'): array
    {
        return $this->h->call('patch_entry', ['type' => 'page', 'id' => 'about', 'ops' => [['op' => 'set', 'path' => '/title', 'value' => $title]], 'base_version' => $base], $as);
    }

    public function test_read_edit_cycle(): void
    {
        $e = $this->h->call('get_entry', ['type' => 'page', 'id' => 'about'])['structured'];
        self::assertSame($e['version'], $e['draft_version']);
        $data = $e['data'];
        $data['title'] = 'About us';
        $s = $this->h->call('save_entry', ['type' => 'page', 'id' => 'about', 'data' => $data, 'base_version' => $e['version'], 'note' => 'title'], 'bob')['structured'];
        self::assertSame($e['version'] + 1, $s['version']);
        self::assertSame('page/about', $s['key']);
        self::assertIsInt($s['draft_revision']);
        $after = $this->h->call('get_entry', ['type' => 'page', 'id' => 'about'])['structured'];
        self::assertSame('About us', $after['data']['title']);
        self::assertSame(['by' => 'bob', 'at' => '2026-12-03T10:00:00Z', 'client' => 'test', 'note' => 'title'], $after['meta']);
    }

    public function test_get_older_version_reports_draft_version(): void
    {
        $this->patchTitle('A', 1);
        $old = $this->h->call('get_entry', ['type' => 'page', 'id' => 'about', 'version' => 1])['structured'];
        self::assertSame(1, $old['version']);
        self::assertSame(2, $old['draft_version']);
        self::assertSame('About', $old['data']['title']);
    }

    public function test_null_optional_arguments_are_absent(): void
    {
        $r = $this->h->call('get_entry', ['type' => 'page', 'id' => 'about', 'version' => null]);
        self::assertFalse($r['is_error']);
    }

    public function test_stale_base_version_returns_conflict_with_author(): void
    {
        $v = $this->h->call('get_entry', ['type' => 'page', 'id' => 'about'])['structured']['version'];
        $this->patchTitle('A', $v, 'alice');
        $r = $this->patchTitle('B', $v, 'bob');
        self::assertSame('Conflict', $r['structured']['error']);
        self::assertSame('alice', $r['structured']['details']['by']);
        self::assertSame($v + 1, $r['structured']['details']['current_version']);
    }

    public function test_editor_cannot_write_guidelines(): void
    {
        $r = $this->h->call('save_entry', ['type' => 'guidelines', 'id' => 'guidelines', 'data' => ['text' => 'x'], 'base_version' => 1], 'bob');
        self::assertSame('Forbidden', $r['structured']['error']);
    }

    public function test_media_is_not_a_write_type(): void
    {
        foreach (['save_entry', 'patch_entry', 'delete_entry', 'restore_entry_version'] as $w) {
            self::assertNotContains('media', $this->h->definition($w)->inputSchema['properties']['type']['enum'], $w);
        }
        foreach (['get_entry', 'list_entries', 'entry_history'] as $rd) {
            self::assertContains('media', $this->h->definition($rd)->inputSchema['properties']['type']['enum'], $rd);
        }
    }

    public function test_schemas_have_the_agreed_shape(): void
    {
        foreach ($this->h->definitions() as $d) {
            $s = $d->inputSchema;
            self::assertSame('object', $s['type'], $d->name);
            self::assertFalse($s['additionalProperties'], $d->name);
            self::assertArrayHasKey('required', $s, $d->name);
            self::assertNotSame('', $d->description);
        }
        $p = $this->h->definition('patch_entry')->inputSchema;
        self::assertSame(['type', 'id', 'ops', 'base_version'], $p['required']);
        self::assertSame(['type' => 'array', 'items' => ['type' => 'object']], $p['properties']['ops']);
        self::assertSame(['type' => 'integer', 'minimum' => 1], $p['properties']['base_version']);
        self::assertSame(['type' => 'object'], $this->h->definition('save_entry')->inputSchema['properties']['data']);
    }

    public function test_descriptions_name_the_right_fields(): void
    {
        self::assertStringContainsString('draft_version', $this->h->definition('get_entry')->description);
        self::assertStringStartsWith('Remove an entry from the draft', $this->h->definition('delete_entry')->description);
    }

    public function test_history_and_restore(): void
    {
        $this->patchTitle('A', 1);
        $this->patchTitle('B', 2);
        $h = $this->h->call('entry_history', ['type' => 'page', 'id' => 'about'])['structured']['versions'];
        self::assertSame([3, 2, 1], array_column($h, 'version'));
        self::assertArrayNotHasKey('data', $h[0]);
        self::assertSame(['version', 'by', 'at', 'client', 'note'], array_keys($h[0]));
        $r = $this->h->call('restore_entry_version', ['type' => 'page', 'id' => 'about', 'version' => 1])['structured'];
        self::assertSame(4, $r['version']);
        self::assertSame(1, $r['restored_from']);
        self::assertSame('page/about', $r['key']);
        self::assertSame('About', $this->h->call('get_entry', ['type' => 'page', 'id' => 'about'])['structured']['data']['title']);
    }

    public function test_delete_then_get_reports_not_in_draft(): void
    {
        $r = $this->h->call('delete_entry', ['type' => 'page', 'id' => 'about', 'base_version' => 1]);
        self::assertSame(['key' => 'page/about', 'deleted_version' => 1, 'draft_revision' => $r['structured']['draft_revision']], $r['structured']);
        $g = $this->h->call('get_entry', ['type' => 'page', 'id' => 'about']);
        self::assertSame('NotFound', $g['structured']['error']);
        $old = $this->h->call('get_entry', ['type' => 'page', 'id' => 'about', 'version' => 1])['structured'];
        self::assertNull($old['draft_version']);
    }

    public function test_list_entries_marks_changed(): void
    {
        $this->patchTitle('A', 1);
        $l = $this->h->call('list_entries', ['type' => 'page'])['structured']['entries'];
        $by = array_column($l, null, 'id');
        self::assertTrue($by['about']['changed']);
        self::assertFalse($by['home']['changed']);
        self::assertSame('alice', $by['about']['last_by']);
        self::assertSame('about', $by['about']['slug']);
        self::assertSame(['key', 'type', 'id', 'version', 'changed', 'last_by', 'slug'], array_keys($by['about']));
        self::assertCount(4, $this->h->call('list_entries')['structured']['entries']);
    }

    public function test_deleting_a_referenced_entry_is_a_clear_tool_error(): void
    {
        $h = McpHarness::create(types: EventsSchema::types());
        try {
            $h->call('save_entry', ['type' => 'venue', 'id' => 'hall', 'data' => ['name' => 'Hall']]);
            $h->call('save_entry', ['type' => 'event', 'id' => 'a', 'data' => ['title' => 'A', 'date' => '2027-01-01', 'venue' => 'hall']]);
            $r = $h->call('delete_entry', ['type' => 'venue', 'id' => 'hall', 'base_version' => 1]);
            self::assertTrue($r['is_error']);
            self::assertSame('EntryInUse', $r['structured']['error']);
            self::assertSame(['entry' => 'venue/hall', 'used_by' => ['event/a']], $r['structured']['details']);
            self::assertStringContainsString('EntryInUse', $h->definition('delete_entry')->description);
        } finally {
            $h->destroy();
        }
    }

    public function test_empty_data_is_an_object_in_results(): void
    {
        $r = $this->h->call('get_entry', ['type' => 'page', 'id' => 'about'])['structured'];
        self::assertIsArray($r['meta']);
        $json = json_encode($this->h->call('get_entry', ['type' => 'guidelines', 'id' => 'guidelines'])['structured']);
        self::assertStringContainsString('"meta":{', $json);
    }

    public function test_bad_shapes_are_tool_errors(): void
    {
        $r = $this->h->call('get_entry', ['type' => 'page', 'id' => 'about', 'version' => '1']);
        self::assertSame('ValidationFailed', $r['structured']['error']);
        self::assertSame('UnknownType', $this->h->call('get_entry', ['type' => 'nope', 'id' => 'x'])['structured']['error']);
    }
}
