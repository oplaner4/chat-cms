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
}
