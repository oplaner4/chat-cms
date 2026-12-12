<?php

declare(strict_types=1);

namespace ChatCms\Mcp\Tools;

use ChatCms\Actor;
use ChatCms\Clock;
use ChatCms\Config;
use ChatCms\Error\NotAllowed;
use ChatCms\Error\NotFound;
use ChatCms\Error\ValidationFailed;
use ChatCms\Mcp\ActorResolver;
use ChatCms\Mcp\ToolArgs;
use ChatCms\Mcp\ToolDefinition;
use ChatCms\Role;
use ChatCms\Schema\FieldError;
use ChatCms\Store\AuditLog;
use ChatCms\Users\ManagedUser;
use ChatCms\Users\UserStore;

/**
 * Admin-only tools for the people who may use the site: config.php users are shown but never changed;
 * people added from the chat live in data/users.json. Every change runs inside UserStore::update, so its
 * checks (duplicate e-mail, last admin) see the current list.
 */
final class UserTools
{
    private const string USER = 'An e-mail address, or provider:id as shown in list_users (such as github:8)';

    /** @param \Closure(string $user): array{families:int, sessions:int} $revokeUser App::revokeUser */
    public function __construct(
        private readonly UserStore $users,
        private readonly Config $config,
        private readonly AuditLog $audit,
        private readonly Clock $clock,
        private readonly \Closure $revokeUser,
    )
    {
    }

    /** @return list<ToolDefinition> */
    public function definitions(): array
    {
        $role = ['type' => 'string', 'enum' => ['editor', 'publisher', 'admin']];
        $user = ['type' => 'string', 'description' => self::USER];
        return [
            new ToolDefinition('list_users', 'List people', 'Everyone who may use this site: people from config.php (source config, changed only there) and people added from the chat (source chat; pending until their first sign-in). Admin only.',
                ['type' => 'object', 'properties' => new \stdClass(), 'required' => [], 'additionalProperties' => false],
                ['read_only' => true], Role::Admin, fn (ToolArgs $a, Actor $u): array => $this->list()),
            new ToolDefinition('add_user', 'Add a person', 'Give someone access by e-mail. They get access when they first sign in with that address; no e-mail is sent, so pass on the returned message yourself. Admin only.',
                ['type' => 'object', 'properties' => ['email' => ['type' => 'string'], 'role' => $role], 'required' => ['email', 'role'], 'additionalProperties' => false],
                [], Role::Admin, fn (ToolArgs $a, Actor $u): array => $this->add($a, $u)),
            new ToolDefinition('set_user_role', 'Change a role', 'Change the role of a person added from the chat; it applies to their next call. People from config.php are changed only there. Admin only.',
                ['type' => 'object', 'properties' => ['user' => $user, 'role' => $role], 'required' => ['user', 'role'], 'additionalProperties' => false],
                ['idempotent' => true], Role::Admin, fn (ToolArgs $a, Actor $u): array => $this->setRole($a, $u)),
            new ToolDefinition('remove_user', 'Remove a person', 'Remove a person added from the chat and end their sign-ins. People from config.php are removed only there. Ask the user first. Admin only.',
                ['type' => 'object', 'properties' => ['user' => $user], 'required' => ['user'], 'additionalProperties' => false],
                ['destructive' => true], Role::Admin, fn (ToolArgs $a, Actor $u): array => $this->remove($a, $u)),
        ];
    }

    /** @return array<string,mixed> */
    private function list(): array
    {
        $managed = $this->users->all();
        $out = [];
        foreach ($this->config->users as $c) {
            $id = $c['provider'] . ':' . $c['id'];
            $chat = null;
            foreach ($managed as $u) {
                if ($u->id() === $id) {
                    $chat = $u;
                }
            }
            $entry = ['name' => $c['name'], 'email' => $chat?->email, 'role' => $c['role'], 'id' => $id, 'source' => 'config', 'status' => 'active'];
            $out[] = $chat === null ? $entry : $entry + ['also_in_chat' => true];
        }
        foreach ($managed as $u) {
            if ($this->configOf($u) === null) {
                $out[] = self::entry($u);
            }
        }
        return ['users' => $out];
    }

    /** @return array<string,mixed> */
    private function add(ToolArgs $a, Actor $actor): array
    {
        $signin = $this->config->signin;
        if ($signin === null || $signin['provider'] === 'dev') {
            throw new NotAllowed('people added from the chat get access on their first sign-in with their e-mail, which needs signin in config.php with provider github or oidc (the dev sign-in reports no e-mail); see signin and trusted_email_domains in the configuration docs');
        }
        $email = UserStore::normaliseEmail($a->string('email'));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new ValidationFailed([new FieldError('/email', 'must be an e-mail address')]);
        }
        $role = self::role($a);
        $user = new ManagedUser($email, $role, null, null, null, $actor->id, $this->clock->now()->format('Y-m-d\TH:i:s\Z'), null);
        $this->users->update(static function (array $all) use ($user): array {
            foreach ($all as $u) {
                if ($u->email === $user->email) {
                    throw new ValidationFailed([new FieldError('/email', 'is already on the list')]);
                }
            }
            $all[] = $user;
            return [$all, null];
        });
        $this->audit->append($actor, 'user.added', ['email' => $email, 'role' => $role->value]);
        return ['user' => self::entry($user), 'message' => $this->invitation($user)];
    }

    private function invitation(ManagedUser $u): string
    {
        $text = "You now have {$u->role->value} access to edit the website {$this->config->baseUrl}. In Claude or another AI app that supports MCP connectors, add a custom connector with the URL {$this->config->baseUrl}/mcp, then sign in with {$u->email}.";
        $domain = substr($u->email, (int) strrpos($u->email, '@') + 1);
        if (!in_array($domain, $this->config->trustedEmailDomains(), true)) {
            $text .= ' Access starts once your sign-in provider confirms this address.';
        }
        if (($this->config->signin['provider'] ?? null) === 'github') {
            $text .= ' With GitHub the address must be the primary, verified e-mail of their GitHub account.';
        }
        return $text;
    }

    /** @return array<string,mixed> */
    private function setRole(ToolArgs $a, Actor $actor): array
    {
        $user = $a->string('user');
        $role = self::role($a);
        /** @var array{0: ManagedUser, 1: ManagedUser} $change */
        $change = $this->users->update(function (array $all) use ($user, $role, $actor): array {
            [$i, $config] = $this->find($all, $user);
            if ($i === null || $config !== null) {
                throw self::inConfig($config);
            }
            $before = $all[$i];
            $all[$i] = $before->withRole($role);
            $this->guard($all, $before, $actor);
            return [$all, [$before, $all[$i]]];
        });
        [$before, $after] = $change;
        if ($before->role !== $after->role) {
            $this->audit->append($actor, 'user.role_changed', ['email' => $after->email, 'id' => $after->id(), 'from' => $before->role->value, 'to' => $after->role->value]);
        }
        return ['user' => self::entry($after)];
    }

    /** @return array<string,mixed> */
    private function remove(ToolArgs $a, Actor $actor): array
    {
        $user = $a->string('user');
        /** @var array{0: ManagedUser, 1: bool} $removal */
        $removal = $this->users->update(function (array $all) use ($user, $actor): array {
            [$i, $config] = $this->find($all, $user);
            if ($i === null) {
                throw self::inConfig($config);
            }
            $removed = $all[$i];
            unset($all[$i]);
            $all = array_values($all);
            if ($config === null) {
                $this->guard($all, $removed, $actor);
            }
            return [$all, [$removed, $config !== null]];
        });
        [$removed, $inConfig] = $removal;
        $this->audit->append($actor, 'user.removed', ['email' => $removed->email, 'id' => $removed->id()]);
        // Someone also in config.php keeps their access through it: their sign-ins stay.
        $id = $removed->id();
        $revoked = $id !== null && !$inConfig ? ($this->revokeUser)($id) : null;
        return ['removed' => self::entry($removed), 'revoked' => $revoked];
    }

    /**
     * The managed entry (index) and the config.php entry the argument names; NotFound when neither exists.
     *
     * @param list<ManagedUser> $all
     * @return array{0: ?int, 1: ?array{provider:string,id:string|int,name:string,role:string}}
     */
    private function find(array $all, string $user): array
    {
        $user = trim($user);
        $byEmail = str_contains($user, '@');
        $key = $byEmail ? UserStore::normaliseEmail($user) : $user;
        foreach ($all as $i => $u) {
            if (($byEmail ? $u->email : $u->id()) === $key) {
                return [$i, $this->configOf($u)];
            }
        }
        $parts = explode(':', $user, 2);
        $config = !$byEmail && count($parts) === 2 ? $this->resolver()->configUser($parts[0], $parts[1]) : null;
        return $config !== null ? [null, $config] : throw new NotFound("user $user");
    }

    /**
     * Refuses a change that leaves no admin able to sign in, or that changes the caller's own access.
     *
     * @param list<ManagedUser> $after the list with the change applied
     */
    private function guard(array $after, ManagedUser $target, Actor $actor): void
    {
        if ($this->countsAsAdmin($target) && $this->admins($after) === 0) {
            throw new NotAllowed(($target->name ?? $target->email) . ' is the last admin');
        }
        if ($target->id() === $actor->id) {
            throw new NotAllowed('You cannot change your own access; ask another admin');
        }
    }

    /** @param list<ManagedUser> $managed config.php admins plus linked chat admins not overridden by config.php */
    private function admins(array $managed): int
    {
        $n = count(array_filter($this->config->users, static fn (array $c): bool => $c['role'] === Role::Admin->value));
        return $n + count(array_filter($managed, $this->countsAsAdmin(...)));
    }

    private function countsAsAdmin(ManagedUser $u): bool
    {
        return $u->role === Role::Admin && !$u->pending() && $this->configOf($u) === null;
    }

    /** @return array{provider:string,id:string|int,name:string,role:string}|null */
    private function configOf(ManagedUser $u): ?array
    {
        return $u->provider !== null && $u->uid !== null ? $this->resolver()->configUser($u->provider, $u->uid) : null;
    }

    private function resolver(): ActorResolver
    {
        return new ActorResolver($this->config, $this->users);
    }

    /** @param array{name:string}|null $config */
    private static function inConfig(?array $config): NotAllowed
    {
        return new NotAllowed(($config['name'] ?? 'this person') . ' is set in config.php; change them there');
    }

    private static function role(ToolArgs $a): Role
    {
        return Role::tryFrom($a->string('role')) ?? throw new ValidationFailed([new FieldError('/role', 'must be editor, publisher or admin')]);
    }

    /** @return array<string,mixed> */
    private static function entry(ManagedUser $u): array
    {
        return [
            'name' => $u->name,
            'email' => $u->email,
            'role' => $u->role->value,
            'id' => $u->id(),
            'source' => 'chat',
            'status' => $u->pending() ? 'pending' : 'active',
            'added_by' => $u->addedBy,
            'added_at' => $u->addedAt,
        ];
    }
}
