<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Store;

use ChatCms\Store\AuditLog;
use ChatCms\Tests\Support\Actors;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class AuditLogTest extends TestCase
{
    private TempSite $site;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    public function test_appends_and_reads_newest_first_with_filters(): void
    {
        $log = new AuditLog($this->site->paths, new FixedClock('2026-12-03T10:00:00Z'));
        $log->append(Actors::editor('ed'), 'entry.save', ['key' => 'page/home', 'version' => 2]);
        $log->append(Actors::publisher('pub'), 'release.publish', ['release' => 'r_0002']);
        $log->append(null, 'signin.denied', []);
        $rows = $log->read();
        self::assertSame('signin.denied', $rows[0]['action']);
        self::assertCount(3, $rows);
        self::assertCount(1, $log->read(50, Actors::editor('ed')->id));
        self::assertCount(1, $log->read(50, null, 'release.publish'));
        self::assertFileExists($this->site->paths->data . '/audit-2026.log');
        self::assertSame(
            ['at' => '2026-12-03T10:00:00Z', 'userId' => null, 'userName' => null, 'role' => null, 'client' => null, 'action' => 'signin.denied', 'details' => []],
            $rows[0],
        );
        self::assertSame(['userId' => 'github:ed', 'userName' => 'ed', 'role' => 'editor', 'client' => 'test'], array_intersect_key($rows[2], array_flip(['userId', 'userName', 'role', 'client'])));
        self::assertSame(['key' => 'page/home', 'version' => 2], $rows[2]['details']);
    }

    public function test_spans_years_newest_first_and_honours_limit(): void
    {
        $clock = new FixedClock('2025-12-31T23:00:00Z');
        $log = new AuditLog($this->site->paths, $clock);
        $log->append(null, 'a');
        $clock->advance('+2 hours');
        $log->append(null, 'b');
        $log->append(null, 'c');
        self::assertSame(['c', 'b', 'a'], array_column($log->read(), 'action'));
        self::assertSame(['c', 'b'], array_column($log->read(2), 'action'));
        self::assertSame(['a'], array_column($log->read(10, null, 'a'), 'action'));
        self::assertFileExists($this->site->paths->data . '/audit-2025.log');
        self::assertFileExists($this->site->paths->data . '/audit-2026.log');
    }

    public function test_empty_details_is_array_and_read_when_no_files(): void
    {
        $log = new AuditLog($this->site->paths, new FixedClock('2026-12-03T10:00:00Z'));
        self::assertSame([], $log->read());
    }
}
