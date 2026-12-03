<?php

declare(strict_types=1);

namespace ChatCms\Tests\Support;

use ChatCms\Draft\DraftService;
use ChatCms\Release\LiveSwitch;
use ChatCms\Release\PreviewService;
use ChatCms\Release\ReleaseService;
use ChatCms\Release\Retention;
use ChatCms\Render\FixedRoutes;
use ChatCms\Render\PageRoutes;
use ChatCms\Render\Renderer;
use ChatCms\Render\TwigFactory;
use ChatCms\Schema\ContentValidator;
use ChatCms\Schema\SchemaRegistry;
use ChatCms\Store\AuditLog;
use ChatCms\Store\EntryStore;
use ChatCms\Store\ManifestStore;
use ChatCms\Store\PublishLock;
use ChatCms\Store\WriteLock;

/**
 * Wires the real services over a TempSite the way the app does. Schema is read when this is built,
 * so build a new one after TempSite::writeSchema().
 */
final class SiteServices
{
    public readonly SchemaRegistry $schema;
    public readonly ContentValidator $validator;
    public readonly EntryStore $entries;
    public readonly ManifestStore $manifests;
    public readonly WriteLock $writeLock;
    public readonly PublishLock $publishLock;
    public readonly AuditLog $audit;
    public readonly DraftService $draft;
    public readonly Renderer $renderer;
    public readonly LiveSwitch $switch;
    public readonly Retention $retention;

    public function __construct(public readonly TempSite $site, public readonly FixedClock $clock)
    {
        $p = $site->paths;
        $this->schema = SchemaRegistry::fromFile($p->schemaFile());
        $this->validator = new ContentValidator($this->schema);
        $this->entries = new EntryStore($p);
        $this->manifests = new ManifestStore($p);
        $this->writeLock = new WriteLock($p);
        $this->publishLock = new PublishLock($p);
        $this->audit = new AuditLog($p, $clock);
        $this->draft = new DraftService($this->schema, $this->validator, $this->entries, $this->manifests, $this->writeLock, $this->audit, $clock);
        $this->renderer = new Renderer($p, $this->schema, $this->validator, $this->entries, new TwigFactory($p), [new PageRoutes(), new FixedRoutes()], 'https://example.com');
        $this->switch = new LiveSwitch($p, $this->manifests);
        $this->retention = new Retention($p, $this->manifests, $this->switch);
    }

    public function releases(int $keep = 20): ReleaseService
    {
        return new ReleaseService(
            $this->site->paths, $this->manifests, $this->draft, $this->renderer, $this->switch, $this->retention,
            $this->writeLock, $this->publishLock, $this->audit, $this->clock, $keep,
        );
    }

    public function preview(): PreviewService
    {
        return new PreviewService($this->site->paths, $this->manifests, $this->renderer, $this->writeLock);
    }
}
