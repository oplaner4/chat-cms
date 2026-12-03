<?php

declare(strict_types=1);

namespace ChatCms\Mcp;

use ChatCms\Actor;
use ChatCms\Config;
use ChatCms\Error\NotAllowed;
use ChatCms\Role;

final class ActorResolver
{
    public function __construct(private readonly Config $config)
    {
    }

    /**
     * @param array{provider:string, uid:string, client:string} $claims
     * @throws NotAllowed
     */
    public function resolve(array $claims): Actor
    {
        foreach ($this->config->users as $user) {
            if ($user['provider'] === $claims['provider'] && (string) $user['id'] === $claims['uid']) {
                return new Actor($claims['provider'] . ':' . $claims['uid'], $user['name'], Role::from($user['role']), $claims['client']);
            }
        }
        throw new NotAllowed("your account is not on this site's allow-list");
    }
}
