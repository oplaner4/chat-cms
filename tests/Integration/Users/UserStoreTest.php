<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Users;

use ChatCms\Role;
use ChatCms\Store\JsonFile;
use ChatCms\Store\WriteLock;
use ChatCms\Tests\Support\TempSite;
use ChatCms\Users\ManagedUser;
use ChatCms\Users\UserStore;
use PHPUnit\Framework\TestCase;

final class UserStoreTest extends TestCase
{
    private TempSite $site;
    private UserStore $store;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
        $this->store = new UserStore($this->site->paths, new WriteLock($this->site->paths));
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    private function pending(string $email, Role $role = Role::Editor): ManagedUser
    {
        return new ManagedUser($email, $role, null, null, null, 'github:1', '2026-12-08T10:00:00Z', null);
    }

    public function test_missing_file_is_empty(): void
    {
        self::assertSame($this->site->paths->data . '/users.json', $this->store->file());
        self::assertSame([], $this->store->all());
    }

    public function test_round_trip_keeps_fields(): void
    {
        $linked = new ManagedUser('ann@dlubal.com', Role::Admin, 'Ann', 'github', '42', 'github:1', '2026-12-08T10:00:00Z', '2026-12-09T08:00:00Z');
        $pending = $this->pending('bob@dlubal.com', Role::Publisher);
        $this->store->update(fn (array $u): array => [[...$u, $linked, $pending], null]);

        $all = $this->store->all();
        self::assertEquals([$linked, $pending], $all);
        self::assertSame('github:42', $all[0]->id());
        self::assertFalse($all[0]->pending());
        self::assertNull($all[1]->id());
        self::assertTrue($all[1]->pending());
        self::assertSame($linked->toArray(), ManagedUser::fromArray($linked->toArray())->toArray());
    }

    public function test_normalises(): void
    {
        self::assertSame('jana@dlubal.com', UserStore::normaliseEmail(" Jana@Dlubal.COM "));
        $this->store->update(fn (array $u): array => [[$this->pending(' Jana@Dlubal.COM ')], null]);
        self::assertSame('jana@dlubal.com', $this->store->all()[0]->email);
        self::assertNotNull($this->store->findByEmail('JANA@dlubal.com'));
        self::assertNull($this->store->findByEmail('other@dlubal.com'));
    }

    public function test_find_linked_ignores_pending(): void
    {
        $linked = new ManagedUser('ann@dlubal.com', Role::Editor, null, 'github', '42', 'github:1', '2026-12-08T10:00:00Z', '2026-12-09T08:00:00Z');
        $this->store->update(fn (array $u): array => [[$this->pending('bob@dlubal.com'), $linked], null]);
        self::assertSame('ann@dlubal.com', $this->store->findLinked('github', '42')?->email);
        self::assertNull($this->store->findLinked('github', '43'));
        self::assertNull($this->store->findLinked('', ''));
    }

    public function test_invalid_json_or_role_throws(): void
    {
        file_put_contents($this->store->file(), '{nope');
        try {
            $this->store->all();
            self::fail('expected exception');
        } catch (\RuntimeException) {
            self::assertTrue(true);
        }
        JsonFile::writeAtomic($this->store->file(), ['users' => [[
            'email' => 'a@b.c', 'role' => 'wizard', 'name' => null, 'provider' => null, 'uid' => null,
            'added_by' => 'x', 'added_at' => '2026-12-08T10:00:00Z', 'linked_at' => null,
        ]]]);
        $this->expectException(\RuntimeException::class);
        $this->store->all();
    }

    public function test_update_reads_inside_the_lock(): void
    {
        $this->store->update(fn (array $u): array => [[...$u, $this->pending('a@dlubal.com')], null]);
        $b = $this->pending('b@dlubal.com');
        JsonFile::writeAtomic($this->store->file(), ['users' => [
            $this->store->all()[0]->toArray(), $b->toArray(),
        ]]);
        $result = $this->store->update(fn (array $u): array => [[...$u, $this->pending('c@dlubal.com')], count($u)]);
        self::assertSame(2, $result);
        self::assertSame(['a@dlubal.com', 'b@dlubal.com', 'c@dlubal.com'], array_map(fn (ManagedUser $u): string => $u->email, $this->store->all()));
    }
}
