<?php

declare(strict_types=1);

namespace ChatCms\Tests\Support;

use ChatCms\Actor;
use ChatCms\Role;

final class Actors
{
    public static function editor(string $name = 'ed'): Actor
    {
        return new Actor('github:' . $name, $name, Role::Editor, 'test');
    }

    public static function publisher(string $name = 'pub'): Actor
    {
        return new Actor('github:' . $name, $name, Role::Publisher, 'test');
    }

    public static function admin(string $name = 'adm'): Actor
    {
        return new Actor('github:' . $name, $name, Role::Admin, 'test');
    }
}
