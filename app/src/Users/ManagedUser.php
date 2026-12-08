<?php

declare(strict_types=1);

namespace ChatCms\Users;

use ChatCms\Role;

/** One person from data/users.json: pending until they sign in and the e-mail is linked to a provider account. */
final readonly class ManagedUser
{
    public function __construct(
        public string $email,
        public Role $role,
        public ?string $name,
        public ?string $provider,
        public ?string $uid,
        public string $addedBy,
        public string $addedAt,
        public ?string $linkedAt,
    ) {
    }

    /** "provider:uid" once linked, else null. */
    public function id(): ?string
    {
        return $this->provider !== null && $this->uid !== null ? $this->provider . ':' . $this->uid : null;
    }

    public function pending(): bool
    {
        return $this->id() === null;
    }

    public function withRole(Role $role): self
    {
        return new self($this->email, $role, $this->name, $this->provider, $this->uid, $this->addedBy, $this->addedAt, $this->linkedAt);
    }

    public function withEmail(string $email): self
    {
        return new self($email, $this->role, $this->name, $this->provider, $this->uid, $this->addedBy, $this->addedAt, $this->linkedAt);
    }

    public function linked(string $provider, string $uid, ?string $name, string $at): self
    {
        return new self($this->email, $this->role, $name, $provider, $uid, $this->addedBy, $this->addedAt, $at);
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'email' => $this->email,
            'role' => $this->role->value,
            'name' => $this->name,
            'provider' => $this->provider,
            'uid' => $this->uid,
            'added_by' => $this->addedBy,
            'added_at' => $this->addedAt,
            'linked_at' => $this->linkedAt,
        ];
    }

    /** @param array<mixed> $a */
    public static function fromArray(array $a): self
    {
        $email = $a['email'] ?? null;
        $role = is_string($a['role'] ?? null) ? Role::tryFrom($a['role']) : null;
        $addedBy = $a['added_by'] ?? null;
        $addedAt = $a['added_at'] ?? null;
        if (!is_string($email) || $email === '' || $role === null || !is_string($addedBy) || !is_string($addedAt)) {
            throw new \RuntimeException('Invalid user record in users.json');
        }
        $opt = static function (string $key) use ($a): ?string {
            $v = $a[$key] ?? null;
            if ($v !== null && !is_string($v)) {
                throw new \RuntimeException("Invalid user record in users.json: $key");
            }
            return $v;
        };
        return new self($email, $role, $opt('name'), $opt('provider'), $opt('uid'), $addedBy, $addedAt, $opt('linked_at'));
    }
}
