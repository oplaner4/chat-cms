<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Render;

use ChatCms\App;
use ChatCms\Tests\Support\Actors;
use ChatCms\Tests\Support\SampleContent;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

/** Builds a site from the code in docs/recipes.md, "List news, events or a team", so that the recipe keeps working. */
final class RecipeTest extends TestCase
{
    private const string HEADING = '## List news, events or a team';

    private TempSite $site;
    private App $app;
    /** @var array<string, mixed> */
    private array $schema;

    protected function setUp(): void
    {
        $this->site = TempSite::createDemo();
        $section = $this->section();
        $php = $this->code($section, 'php');
        self::assertCount(2, $php, 'the types, then the blocks');
        $this->schema = require $this->site->paths->schemaFile();
        $this->schema['types'] += eval("return [{$php[0]}];");
        $blocks = eval("return [{$php[1]}];");
        $this->schema['blocks'] += $blocks;
        array_push($this->schema['types']['page']['fields']['blocks']['items']['blocks'], ...array_keys($blocks));
        $this->site->writeSchema($this->schema);

        // each template follows a line that names its file
        self::assertGreaterThan(0, preg_match_all('#`app/templates/([a-zA-Z/]+\.html\.twig)`(?:(?!```).)*```twig\n(.*?)```#s', $section, $m, PREG_SET_ORDER));
        foreach ($m as [, $file, $twig]) {
            $this->site->writeTemplate($file, $twig);
        }
        $this->app = $this->site->boot();
        $this->app->installer->install();
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    private function section(): string
    {
        $md = (string) file_get_contents(__DIR__ . '/../../../docs/recipes.md');
        $start = strpos($md, self::HEADING . "\n");
        self::assertNotFalse($start, 'the recipe is in docs/recipes.md');
        $end = strpos($md, "\n## ", $start + 1);
        // code inside a numbered list is indented
        return (string) preg_replace('/^   /m', '', substr($md, $start, $end === false ? null : $end - $start));
    }

    /** @return list<string> */
    private function code(string $section, string $language): array
    {
        preg_match_all("/```$language\n(.*?)```/s", $section, $m);
        return $m[1];
    }

    private function save(string $type, string $id, array $data, ?int $base = null): void
    {
        $this->app->draft->save(Actors::publisher(), $type, $id, $data, $base);
    }

    /** Publishes the draft and returns the folder of the release. */
    private function publish(): string
    {
        return $this->site->paths->rendered($this->app->releases->publish(Actors::publisher(), 'Recipe', $this->app->manifests->draft()->revision)->id);
    }

    public function test_news_and_team_are_listed(): void
    {
        $this->save('person', 'ann', ['name' => 'Ann', 'role' => 'Editor', 'order' => 2]);
        $this->save('person', 'zoe', ['name' => 'Zoe', 'order' => 1]);
        foreach ([1, 2, 3, 4] as $n) {
            $this->save('news', "n$n", ['slug' => "news/n$n", 'title' => "News $n", 'description' => 'D', 'date' => "2027-01-0$n", 'text' => "Text **$n**"] + ($n === 4 ? ['author' => 'ann'] : []));
        }
        $this->save('page', 'overview', ['slug' => 'overview', 'title' => 'Overview', 'description' => 'D', 'blocks' => [
            ['type' => 'latestNews', 'heading' => 'Latest'],
            ['type' => 'team', 'heading' => 'Our team'],
        ]]);
        $out = $this->publish();

        $h = (string) file_get_contents("$out/overview/index.html");
        preg_match_all('#href="(/news/n\d/)"#', $h, $links);
        self::assertSame(['/news/n4/', '/news/n3/', '/news/n2/'], $links[1], 'the newest three, newest first');
        self::assertLessThan(strpos($h, 'Ann'), strpos($h, 'Zoe'), 'people by their order');

        $article = (string) file_get_contents("$out/news/n4/index.html");
        self::assertStringContainsString('<strong>4</strong>', $article);
        self::assertStringContainsString('Ann', $article);
        self::assertStringContainsString('4. 1. 2027', $article);
        self::assertStringNotContainsString('Ann', (string) file_get_contents("$out/news/n1/index.html"), 'an article without an author');
    }

    public function test_the_lists_are_fine_without_entries(): void
    {
        $this->save('page', 'overview', ['slug' => 'overview', 'title' => 'Overview', 'description' => 'D', 'blocks' => [
            ['type' => 'latestNews', 'heading' => 'Latest'],
            ['type' => 'team', 'heading' => 'Our team'],
        ]]);
        self::assertStringNotContainsString('Our team', (string) file_get_contents($this->publish() . '/overview/index.html'));
    }

    public function test_the_shipped_checks_can_fill_it_with_samples(): void
    {
        $this->site->addMedia($this->app->manifests, 'm_00112233aabb');
        self::assertContains('sample-news', $this->site->addSamples($this->app, new SampleContent($this->schema, '<i>x</i>', 'm_00112233aabb')));
        $h = (string) file_get_contents($this->publish() . '/sample-news/index.html');
        self::assertStringNotContainsString('<i>x</i>', $h);
        self::assertStringContainsString('&lt;i&gt;x&lt;/i&gt;', $h);
    }
}
