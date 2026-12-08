<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit;

use ChatCms\Role;
use PHPUnit\Framework\TestCase;

final class RoleTest extends TestCase
{
    public function test_publisher_allows_everything_editor_only_editor(): void
    {
        self::assertTrue(Role::Publisher->allows(Role::Editor));
        self::assertTrue(Role::Publisher->allows(Role::Publisher));
        self::assertTrue(Role::Editor->allows(Role::Editor));
        self::assertFalse(Role::Editor->allows(Role::Publisher));
    }

    public function test_roles_rank_editor_publisher_admin(): void
    {
        self::assertTrue(Role::Admin->allows(Role::Publisher));
        self::assertTrue(Role::Admin->allows(Role::Admin));
        self::assertFalse(Role::Publisher->allows(Role::Admin));
        self::assertFalse(Role::Editor->allows(Role::Admin));
    }
}
