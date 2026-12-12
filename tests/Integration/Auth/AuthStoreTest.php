<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Auth;

use ChatCms\Auth\AuthStore;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class AuthStoreTest extends TestCase
{
    private TempSite $site;
    private FixedClock $clock;
    private AuthStore $s;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
        $this->clock = new FixedClock('2026-12-03T10:00:00Z');
        $this->s = new AuthStore($this->site->paths, $this->clock);
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    public function test_delete_where_removes_matching_live_records_only(): void
    {
        $this->s->put('sessions', 'a', ['u' => 1], 60);
        $this->s->put('sessions', 'b', ['u' => 2], 60);
        $this->s->put('sessions', 'c', ['u' => 1], 60);
        $this->s->put('csrf', 'd', ['u' => 1], 60);
        self::assertSame(2, $this->s->deleteWhere('sessions', static fn (array $r): bool => $r['u'] === 1));
        self::assertNull($this->s->get('sessions', 'a'));
        self::assertNull($this->s->get('sessions', 'c'));
        self::assertSame(['u' => 2], $this->s->get('sessions', 'b'));
        self::assertSame(['u' => 1], $this->s->get('csrf', 'd'));
        self::assertSame(0, $this->s->deleteWhere('sessions', static fn (array $r): bool => $r['u'] === 1));
    }

    public function test_put_get_expire_and_hashed_names(): void
    {
        $p = $this->site->paths;
        $this->s->put('sessions', 'secret-id', ['u' => 1], 60);
        self::assertSame(['u' => 1], $this->s->get('sessions', 'secret-id'));
        self::assertSame([], glob($p->data . '/auth/sessions/*secret-id*'));
        self::assertFileExists($p->data . '/auth/sessions/' . hash('sha256', 'secret-id') . '.json');
        $this->clock->advance('PT61S');
        self::assertNull($this->s->get('sessions', 'secret-id'));
        self::assertSame(1, $this->s->purgeExpired());
        self::assertSame([], glob($p->data . '/auth/sessions/*.json'));
    }

    public function test_modes(): void
    {
        $p = $this->site->paths;
        $this->s->put('sessions', 'k', [], 60);
        self::assertSame(0660, fileperms($p->data . '/auth/sessions/' . hash('sha256', 'k') . '.json') & 0777);
        self::assertSame(0770, fileperms($p->data . '/auth/sessions') & 0777);
    }

    public function test_update_is_read_modify_write(): void
    {
        $inc = fn (?array $c): array => ['n' => ($c['n'] ?? 0) + 1];
        self::assertSame(['n' => 1], $this->s->update('counters', 'k', $inc, 60));
        self::assertSame(['n' => 2], $this->s->update('counters', 'k', $inc, 60));
        $this->clock->advance('PT61S');
        self::assertSame(['n' => 1], $this->s->update('counters', 'k', $inc, 60));
        self::assertSame(0660, fileperms($this->site->paths->data . '/auth/counters/' . hash('sha256', 'k') . '.json') & 0777);
    }

    public function test_update_existing_never_recreates(): void
    {
        $inc = static function (array $r): array {
            $r['n']++;
            return $r;
        };
        self::assertNull($this->s->updateExisting('flows', 'missing', $inc, 60));
        self::assertNull($this->s->get('flows', 'missing'));

        $this->s->put('flows', 'k', ['n' => 1], 10);
        self::assertSame(['n' => 2], $this->s->updateExisting('flows', 'k', $inc, 60));
        $this->clock->advance('+59 seconds');
        self::assertSame(['n' => 2], $this->s->get('flows', 'k'), 'ttl taken from the update');
        $this->clock->advance('+1 second');
        self::assertNull($this->s->updateExisting('flows', 'k', $inc, 60), 'expired record is not revived');
        self::assertNull($this->s->get('flows', 'k'));
    }

    public function test_update_existing_can_take_its_ttl_from_the_record_written(): void
    {
        $this->s->put('flows', 'k', ['ttl' => 30], 600);
        $written = $this->s->updateExisting('flows', 'k', static fn (array $r): array => ['ttl' => 20] + $r, static fn (array $new): int => $new['ttl']);
        self::assertSame(['ttl' => 20], $written);
        $this->clock->advance('+19 seconds');
        self::assertSame(['ttl' => 20], $this->s->get('flows', 'k'));
        $this->clock->advance('+1 second');
        self::assertNull($this->s->get('flows', 'k'));
    }

    public function test_take_is_single_use(): void
    {
        $this->s->put('states', 'abc', ['x' => 1], 60);
        self::assertSame(['x' => 1], $this->s->take('states', 'abc'));
        self::assertNull($this->s->take('states', 'abc'));
    }

    public function test_take_expired_is_null(): void
    {
        $this->s->put('states', 'abc', ['x' => 1], 5);
        $this->clock->advance('PT6S');
        self::assertNull($this->s->take('states', 'abc'));
    }

    public function test_delete_count_all(): void
    {
        $this->s->put('k_a', '1', ['n' => 1], 60);
        $this->s->put('k_a', '2', ['n' => 2], 10);
        $this->s->put('k_a', '3', ['n' => 3], 60);
        $this->s->delete('k_a', '3');
        $this->s->delete('k_a', 'missing');
        self::assertSame(2, $this->s->count('k_a'));
        $this->clock->advance('PT11S');
        self::assertSame(1, $this->s->count('k_a'));
        self::assertSame([['n' => 1]], iterator_to_array($this->s->all('k_a'), false));
        self::assertSame(0, $this->s->count('nothing'));
    }

    public function test_rejects_bad_kind(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->s->put('../x', 'k', [], 1);
    }

    public function test_rejects_bad_kind_on_get(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->s->get('A', 'k');
    }

    public function test_purge_takes_kind_locks_and_removes_tmp_files(): void
    {
        $p = $this->site->paths;
        $this->s->put('sessions', 'k', ['n' => 1], 60);
        $dir = $p->data . '/auth/sessions';
        $old = $dir . '/abc.json.tmp.123';
        $fresh = $dir . '/def.json.tmp.456';
        file_put_contents($old, '{');
        file_put_contents($fresh, '{');
        touch($old, time() - 3600);
        self::assertSame(0, $this->s->purgeExpired());
        self::assertFileDoesNotExist($old);
        self::assertFileExists($fresh, 'a write may be in flight');
        self::assertSame(['n' => 1], $this->s->get('sessions', 'k'));

        $this->clock->advance('PT61S');
        $code = '$h = fopen($argv[1], "c"); flock($h, LOCK_EX); echo "locked\\n"; usleep(500000);';
        $proc = proc_open([PHP_BINARY, '-r', $code, $p->locks() . '/auth-sessions.lock'], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($proc);
        try {
            self::assertSame("locked\n", fgets($pipes[1]));
            $start = microtime(true);
            self::assertSame(1, $this->s->purgeExpired());
            self::assertGreaterThanOrEqual(0.3, microtime(true) - $start, 'purge waited for the kind lock');
        } finally {
            fclose($pipes[1]);
            proc_close($proc);
        }
    }
}
