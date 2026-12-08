<?php

declare(strict_types=1);

namespace ChatCms\Mcp;

use ChatCms\Actor;
use ChatCms\Config;
use ChatCms\Error\NotAllowed;
use ChatCms\Role;
use ChatCms\Users\UserStore;

final class ActorResolver
{
    public function __construct(private readonly Config $config, private readonly UserStore $users)
    {
    }

    /**
     * Config users first (they win), then people added from the chat once linked to their account.
     *
     * @param array{provider:string, uid:string, client:string} $claims
     * @throws NotAllowed
     */
    public function resolve(array $claims): Actor
    {
        $id = $claims['provider'] . ':' . $claims['uid'];
        $user = $this->configUser($claims['provider'], $claims['uid']);
        if ($user !== null) {
            return new Actor($id, $user['name'], Role::from($user['role']), $claims['client']);
        }
        try {
            $managed = $this->users->findLinked($claims['provider'], $claims['uid']);
        } catch (\RuntimeException) {
            $managed = null; // unreadable users.json: only the config users stay signed in
        }
        if ($managed !== null) {
            return new Actor($id, $managed->name ?? $managed->email, $managed->role, $claims['client']);
        }
        throw new NotAllowed("your account is not on this site's allow-list");
    }

    /** @return array{provider:string,id:string|int,name:string,role:string}|null the config.php entry for this identity */
    public function configUser(string $provider, string $uid): ?array
    {
        foreach ($this->config->users as $user) {
            if ($user['provider'] === $provider && (string) $user['id'] === $uid) {
                return $user;
            }
        }
        return null;
    }
}
