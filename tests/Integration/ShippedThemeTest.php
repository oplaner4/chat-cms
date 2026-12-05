<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration;

use ChatCms\App;
use ChatCms\Install\SeedFile;
use ChatCms\Schema\ContentValidator;
use ChatCms\Schema\SchemaRegistry;
use ChatCms\Tests\Support\Actors;
use ChatCms\Tests\Support\SampleContent;
use ChatCms\Tests\Support\TempSite;
use ChatCms\Tests\Support\TemplateRules;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The site in app/ (the fork's own: schema.php, seed.php, templates/), checked for what every chat-cms site needs,
 * whatever its theme: it loads, the seed fits the schema, every type has a template, every block renders with
 * content escaped, and no page runs outside or inline scripts. Nothing here names the demo's blocks or pages, so a
 * fork never edits this file; the demo theme itself is tested by DemoThemeTest.
 */
#[Group('site')]
final class ShippedThemeTest extends TestCase
{
    private const APP = __DIR__ . '/../../app';
    private const MEDIA = 'm_00112233aabb';
    private const X = '<i>x</i>';
    private const X_ESCAPED = '&lt;i&gt;x&lt;/i&gt;';

    private TempSite $site;
    private App $app;

    protected function setUp(): void
    {
        $this->site = TempSite::createFromShipped();
        $this->app = $this->site->boot();
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    public function test_seed_fits_the_schema_and_has_a_home_page(): void
    {
        $schema = SchemaRegistry::fromFile(self::APP . '/schema.php');
        $validator = new ContentValidator($schema);
        $home = false;
        foreach (SeedFile::load(self::APP . '/seed.php') as $e) {
            self::assertSame([], $validator->validate($e['type'], $e['data'], static fn (): bool => false), "{$e['type']}/{$e['id']}");
            $home = $home || ($schema->type($e['type'])->kind->value === 'page' && ($e['data']['slug'] ?? null) === '');
        }
        self::assertTrue($home, "app/seed.php has no page with slug '' (the home page)");
    }

    public function test_every_type_and_block_has_a_template(): void
    {
        $schema = $this->schemaArray();
        foreach ($schema['types'] as $name => $type) {
            if (isset($type['template'])) {
                self::assertFileExists(self::APP . '/templates/' . $type['template'], "template of type '$name'");
            }
        }
        foreach (array_keys($schema['blocks'] ?? []) as $block) {
            self::assertFileExists(self::APP . "/templates/blocks/$block.html.twig", "template of block '$block'");
        }
    }

    public function test_templates_use_raw_only_after_markdown(): void
    {
        TemplateRules::assertRawOnlyAfterMarkdown(self::APP . '/templates');
    }

    public function test_every_block_renders_with_content_escaped(): void
    {
        $this->app->installer->install();
        $this->site->addMedia($this->app->manifests, self::MEDIA);
        $sample = new SampleContent($this->schemaArray(), self::X, self::MEDIA);
        $schema = SchemaRegistry::fromFile(self::APP . '/schema.php');
        $pages = [];
        foreach ($schema->types() as $type) {
            if ($type->kind->value !== 'page') {
                continue;
            }
            $name = $type->name;
            $slug = 'sample-' . $name;
            $this->app->draft->save(Actors::publisher(), $name, $slug, ['slug' => $slug] + $sample->entry($name), null);
            $pages[] = $slug;
        }
        self::assertNotSame([], $pages, 'the schema has a page type');
        $m = $this->app->releases->publish(Actors::publisher(), 'Every block', $this->app->manifests->draft()->revision);

        foreach ($pages as $slug) {
            $h = (string) file_get_contents($this->site->paths->rendered($m->id) . "/$slug/index.html");
            self::assertStringNotContainsString(self::X, $h, "$slug: content must be escaped");
            self::assertStringContainsString(self::X_ESCAPED, $h, "$slug: the sample text is shown");
            self::assertLessThanOrEqual(1, substr_count($h, '<h1'), "$slug: at most one h1 per page");
        }
    }

    public function test_installed_pages_run_no_outside_or_inline_scripts(): void
    {
        $this->app->installer->install();
        $dir = $this->site->paths->rendered('r_0001');
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        $pages = 0;
        foreach ($it as $f) {
            if (!str_ends_with((string) $f, '.html')) {
                continue;
            }
            $pages++;
            $h = (string) file_get_contents((string) $f);
            self::assertStringContainsString('<html lang="', $h, "$f: the page states its language");
            preg_match_all('#<script\b[^>]*>#', $h, $tags);
            foreach ($tags[0] as $tag) {
                self::assertMatchesRegularExpression(
                    '#^<script (type="application/json" id="i\d+"|type="module" src="/assets/islands-[0-9a-f]{16}\.js")>$#',
                    $tag,
                    "$f: only island data and the same-origin islands bundle may be scripts",
                );
            }
        }
        self::assertGreaterThan(0, $pages, 'the install rendered pages');
    }

    /** @return array<string, mixed> */
    private function schemaArray(): array
    {
        return (static fn (): array => require self::APP . '/schema.php')();
    }
}
