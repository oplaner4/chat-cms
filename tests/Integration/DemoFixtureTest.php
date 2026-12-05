<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration;

use ChatCms\Install\SeedFile;
use ChatCms\Schema\ContentValidator;
use ChatCms\Schema\SchemaRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Guards the frozen demo in tests/fixtures/demo/: its seed must stay installable on its own schema. The fixture is
 * intentionally NOT compared with app/, because a fork changes app/ freely (see ShippedThemeTest for that).
 */
final class DemoFixtureTest extends TestCase
{
    public function test_demo_seed_is_valid_against_the_demo_schema(): void
    {
        $dir = dirname(__DIR__) . '/fixtures/demo';
        $validator = new ContentValidator(SchemaRegistry::fromFile("$dir/schema.php"));
        $entries = SeedFile::load("$dir/seed.php");
        self::assertNotSame([], $entries);
        foreach ($entries as $e) {
            self::assertSame([], $validator->validate($e['type'], $e['data'], static fn (): bool => false), "{$e['type']}/{$e['id']}");
        }
    }
}
