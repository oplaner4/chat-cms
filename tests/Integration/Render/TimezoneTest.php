<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Render;

use ChatCms\Config;
use ChatCms\Error\RenderFailed;
use ChatCms\Tests\Support\Actors;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

/** The 'timezone' setting: PHP's default zone while a render runs, and only then. */
final class TimezoneTest extends TestCase
{
    private const DATES = "{{ '2027-06-12'|date('Y-m-d') }} {{ 'now'|date('e') }}";

    private TempSite $site;
    private string $zone;

    protected function setUp(): void
    {
        $this->zone = date_default_timezone_get();
        date_default_timezone_set('UTC');
        $this->site = TempSite::create();
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->zone);
        $this->site->destroy();
    }

    private function publish(string $twig, ?string $zone): string
    {
        $this->site->writeTemplate('404.html.twig', $twig);
        $app = $this->site->boot(new Config('https://example.com', false, 20, [], timezone: $zone));
        $m = $app->releases->publish(Actors::publisher(), 'x', $app->manifests->draft()->revision);
        return (string) file_get_contents($this->site->paths->rendered($m->id) . '/404.html');
    }

    public function test_plain_dates_do_not_shift(): void
    {
        self::assertSame('2027-06-12 America/New_York', $this->publish(self::DATES, 'America/New_York'));
    }

    public function test_preview_uses_the_zone(): void
    {
        $this->site->writeTemplate('404.html.twig', self::DATES);
        $this->site->boot(new Config('https://example.com', false, 20, [], timezone: 'America/New_York'))->preview->render();
        self::assertSame('2027-06-12 America/New_York', file_get_contents($this->site->paths->preview() . '/404.html'));
    }

    public function test_without_a_timezone_nothing_changes(): void
    {
        self::assertSame('2027-06-12 UTC', $this->publish(self::DATES, null));
    }

    public function test_the_default_zone_comes_back(): void
    {
        $this->publish(self::DATES, 'America/New_York');
        self::assertSame('UTC', date_default_timezone_get());
        try {
            $this->publish('{{ missing_variable }}', 'America/New_York');
            self::fail('Expected RenderFailed');
        } catch (RenderFailed) {
            self::assertSame('UTC', date_default_timezone_get());
        }
    }
}
