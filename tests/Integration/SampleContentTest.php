<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration;

use ChatCms\Tests\Support\Actors;
use ChatCms\Tests\Support\SampleContent;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

/** The sample content of the Shipped* tests must fit whatever schema a fork writes. */
final class SampleContentTest extends TestCase
{
    public function test_samples_fit_collections_that_need_each_other(): void
    {
        $site = TempSite::createDemo();
        try {
            $schema = require $site->paths->schemaFile();
            $ref = static fn (string $to): array => ['type' => 'reference', 'to' => $to];
            $schema['types'] += [
                'author' => ['kind' => 'collection', 'fields' => ['best' => $ref('book')], 'required' => ['best']],
                'book' => ['kind' => 'collection', 'fields' => [
                    'author' => $ref('author'), 'date' => ['type' => 'date'], 'news' => $ref('newsItem'),
                ], 'required' => ['author', 'date', 'news']],
                'newsItem' => $schema['types']['page'],
            ];
            $site->writeSchema($schema);
            $app = $site->boot();
            $app->installer->install();
            $site->addMedia($app->manifests, 'm_00112233aabb');
            $slugs = $site->addSamples($app, new SampleContent($schema, 'text', 'm_00112233aabb'));
            self::assertSame(['sample-page', 'sample-newsitem'], $slugs);
            $m = $app->releases->publish(Actors::publisher(), 'Samples', $app->manifests->draft()->revision);
            self::assertFileExists($site->paths->rendered($m->id) . '/sample-newsitem/index.html');
            self::assertSame(['best' => 'sample-book'], $app->draft->get('author', 'sample-author')->data);
        } finally {
            $site->destroy();
        }
    }
}
