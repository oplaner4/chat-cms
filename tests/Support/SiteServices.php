<?php

declare(strict_types=1);

namespace ChatCms\Tests\Support;

use ChatCms\Draft\DraftService;
use ChatCms\Media\MediaUrl;
use ChatCms\Release\LiveSwitch;
use ChatCms\Release\PreviewService;
use ChatCms\Release\ReleaseService;
use ChatCms\Release\Retention;
use ChatCms\Render\AssetRoutes;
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

    /** @param string $mediaBase the media base the renderer and the release service work with (Config::mediaBase()) */
    public function __construct(public readonly TempSite $site, public readonly FixedClock $clock, public readonly string $mediaBase = '')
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
        $this->renderer = new Renderer($p, $this->schema, $this->validator, $this->entries, new TwigFactory($p), [new PageRoutes(), new FixedRoutes(), new AssetRoutes($p)], 'https://example.com', new MediaUrl($this->mediaBase));
        $this->switch = new LiveSwitch($p, $this->manifests);
        $this->retention = new Retention($p, $this->manifests, $this->switch);
    }

    /** Optional collaborators replace the real ones (e.g. a failing pointer switch or renderer). */
    public function releases(int $keep = 20, ?LiveSwitch $switch = null, ?Retention $retention = null, ?Renderer $renderer = null): ReleaseService
    {
        $switch ??= $this->switch;
        return new ReleaseService(
            $this->site->paths, $this->manifests, $this->draft, $renderer ?? $this->renderer, $switch,
            $retention ?? new Retention($this->site->paths, $this->manifests, $switch),
            $this->writeLock, $this->publishLock, $this->audit, $this->clock, $keep, $this->mediaBase,
        );
    }

    /** A renderer with the real routes plus the given extra providers. */
    public function rendererWith(\ChatCms\Render\RouteProvider ...$extra): Renderer
    {
        return new Renderer($this->site->paths, $this->schema, $this->validator, $this->entries, new TwigFactory($this->site->paths), [new PageRoutes(), new FixedRoutes(), new AssetRoutes($this->site->paths), ...$extra], 'https://example.com', new MediaUrl($this->mediaBase));
    }

    public function preview(?Renderer $renderer = null): PreviewService
    {
        return new PreviewService($this->site->paths, $this->manifests, $renderer ?? $this->renderer, $this->writeLock);
    }

}
