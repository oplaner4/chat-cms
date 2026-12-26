<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Install;

use ChatCms\Tests\Support\EventsSchema;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class SeedReferencesTest extends TestCase
{
    private const array VENUE = ['type' => 'venue', 'id' => 'hall', 'data' => ['name' => 'Hall']];
    private const array EVENT = ['type' => 'event', 'id' => 'a', 'data' => ['title' => 'A', 'date' => '2027-06-12', 'venue' => 'hall', 'related' => ['a']]];

    private TempSite $site;

    protected function setUp(): void
    {
        $this->site = TempSite::createDemo();
        $schema = require $this->site->paths->schemaFile();
        $schema['types'] += EventsSchema::types();
        $this->site->writeSchema($schema);
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    /** @param array<string, mixed> ...$entries added after the demo's seed */
    private function seed(array ...$entries): void
    {
        $file = $this->site->paths->seedFile();
        file_put_contents($file, '<?php return ' . var_export([...require $file, ...$entries], true) . ';');
    }

    public function test_a_seed_may_refer_to_earlier_entries_and_to_itself(): void
    {
        $this->seed(self::VENUE, self::EVENT);
        $app = $this->site->boot();
        self::assertSame('r_0001', $app->installer->install()->id);
        self::assertSame('hall', $app->draft->get('event', 'a')->data['venue']);
    }

    public function test_a_reference_to_a_later_entry_stops_before_anything_is_created(): void
    {
        $this->seed(self::EVENT, self::VENUE);
        try {
            $this->site->boot()->installer->install();
            self::fail('install() must fail');
        } catch (\RuntimeException $e) {
            foreach (['Seed entry event/a', "/venue: venue 'hall' does not exist", 'a seed entry may refer only to itself and to entries above it'] as $part) {
                self::assertStringContainsString($part, $e->getMessage());
            }
        }
        self::assertDirectoryDoesNotExist($this->site->paths->entries());
    }

    public function test_the_order_hint_is_only_given_for_references(): void
    {
        $this->seed(['type' => 'venue', 'id' => 'hall', 'data' => []]);
        try {
            $this->site->boot()->installer->install();
            self::fail('install() must fail');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('/name: is required', $e->getMessage());
            self::assertStringNotContainsString('entries above it', $e->getMessage());
        }
    }
}
