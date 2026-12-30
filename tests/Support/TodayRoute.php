<?php

declare(strict_types=1);

namespace ChatCms\Tests\Support;

use ChatCms\Clock;
use ChatCms\Render\ContentSnapshot;
use ChatCms\Render\RenderMode;
use ChatCms\Render\Route;
use ChatCms\Render\RouteProvider;
use Twig\Environment;

/** The route today.html with the clock's UTC date: output that changes with the day, like a list by date. */
final class TodayRoute implements RouteProvider
{
    /** @var ?\Closure(): void runs while the route renders, e.g. to throw or to move the clock */
    public ?\Closure $during = null;

    public function __construct(private readonly Clock $clock)
    {
    }

    #[\Override]
    public function routes(ContentSnapshot $c, Environment $twig, RenderMode $mode, string $baseUrl): iterable
    {
        yield new Route('today.html', function (): string {
            $day = $this->clock->now()->format('Y-m-d');
            if ($this->during !== null) {
                ($this->during)();
            }
            return $day;
        });
    }
}
