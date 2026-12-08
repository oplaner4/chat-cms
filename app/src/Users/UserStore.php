<?php

declare(strict_types=1);

namespace ChatCms\Users;

use ChatCms\Paths;
use ChatCms\Store\JsonFile;
use ChatCms\Store\WriteLock;

/** data/users.json: the people managed from the chat. Every change goes through update(). */
final class UserStore
{
    public function __construct(private Paths $p, private WriteLock $lock)
    {
    }

    public function file(): string
    {
        return $this->p->data . '/users.json';
    }

    public static function normaliseEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /** @return list<ManagedUser> */
    public function all(): array
    {
        $data = JsonFile::read($this->file());
        if ($data === null) {
            return [];
        }
        $rows = $data['users'] ?? null;
        if (!is_array($rows)) {
            throw new \RuntimeException('Invalid users.json: "users" must be a list');
        }
        $users = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new \RuntimeException('Invalid user record in users.json');
            }
            $u = ManagedUser::fromArray($row);
            $users[] = $u->withEmail(self::normaliseEmail($u->email));
        }
        return $users;
    }

    public function findLinked(string $provider, string $uid): ?ManagedUser
    {
        foreach ($this->all() as $u) {
            if (!$u->pending() && $u->provider === $provider && $u->uid === $uid) {
                return $u;
            }
        }
        return null;
    }

    public function findByEmail(string $email): ?ManagedUser
    {
        $email = self::normaliseEmail($email);
        foreach ($this->all() as $u) {
            if ($u->email === $email) {
                return $u;
            }
        }
        return null;
    }

    /**
     * Read, change and write under the write lock.
     *
     * @param callable(list<ManagedUser>): array{0: list<ManagedUser>, 1: mixed} $fn
     */
    public function update(callable $fn): mixed
    {
        return $this->lock->run(function () use ($fn): mixed {
            $before = $this->all();
            [$after, $result] = $fn($before);
            $after = array_map(fn (ManagedUser $u): ManagedUser => $u->withEmail(self::normaliseEmail($u->email)), array_values($after));
            if ($after != $before) {
                JsonFile::writeAtomic($this->file(), ['users' => array_map(fn (ManagedUser $u): array => $u->toArray(), $after)]);
            }
            return $result;
        });
    }
}
