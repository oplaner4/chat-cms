<?php

declare(strict_types=1);

namespace ChatCms\Mcp\Tools;

use ChatCms\App;
use ChatCms\Auth\AuthStore;
use ChatCms\Mcp\ToolDefinition;
use ChatCms\Media\MediaLimits;
use ChatCms\Media\UploadTickets;
use ChatCms\Ops\Export\SiteExporter;
use ChatCms\Ops\Health\HealthCheck;

/** Builds every MCP tool group from the app's services: the one place that knows what each group needs. */
final class ToolCatalog
{
    /** @return list<ToolDefinition> */
    public static function definitions(App $app, HealthCheck $health, SiteExporter $exporter): array
    {
        $limits = new MediaLimits($app->config);
        $tickets = new UploadTickets(new AuthStore($app->paths, $app->clock), $app->clock);
        return [
            ...(new SiteTools($app->schema, $app->draft, $app->manifests, $app->releases, $app->config, $exporter, $limits))->definitions(),
            ...(new EntryTools($app->schema, $app->draft, $app->manifests))->definitions(),
            ...(new DraftTools($app->draft, $app->preview, $app->config))->definitions(),
            ...(new MediaTools($app->media, $app->mediaImporter, $app->manifests, $app->config, $tickets, $limits))->definitions(),
            ...(new ReleaseTools($app->releases, $app->manifests, $app->config))->definitions(),
            ...(new AdminTools($app->audit))->definitions(),
            ...(new UserTools($app->users, $app->config, $app->audit, $app->clock, $app->revokeUser(...)))->definitions(),
            ...(new OpsTools($app->config, $app->clock, $health, $exporter))->definitions(),
        ];
    }
}
