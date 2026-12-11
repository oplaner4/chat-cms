<?php

declare(strict_types=1);

namespace ChatCms\Mcp\Tools;

use ChatCms\Actor;
use ChatCms\App;
use ChatCms\Mcp\ToolArgs;
use ChatCms\Mcp\ToolDefinition;
use ChatCms\Ops\Export\SiteExporter;
use ChatCms\Ops\Health\HealthCheck;
use ChatCms\Role;

/** Publisher-only operations tools. */
final class OpsTools
{
    public const string NO_ZIP = 'The zip extension is not installed; copy data/ (with data/files/) and public_html/media/ by FTP instead.';

    public function __construct(private readonly App $app, private readonly ?HealthCheck $health = null, private readonly ?SiteExporter $exporter = null)
    {
    }

    /** @return list<ToolDefinition> */
    public function definitions(): array
    {
        return [
            new ToolDefinition('site_health', 'Check the site', 'Check the site\'s health: PHP and folder setup, the live release, security headers, and whether the web server serves the site correctly (the site requests itself over HTTP). Returns status (the worst of all checks: ok, warn or fail) and a list of checks, each with id, status and a message. Publisher only.',
                ['type' => 'object', 'properties' => new \stdClass(), 'required' => [], 'additionalProperties' => false],
                ['read_only' => true], Role::Publisher, fn (ToolArgs $a, Actor $u): array => $this->health()),
            new ToolDefinition('export_site', 'Back up the site', 'Make a backup of the site: a zip of the content, the release history and the uploaded media and listed downloads (they are left out above the size limit; the message then says to copy them by FTP). Returns url, a one-time download link for you, the publisher who asked: it works for 15 minutes, once, and only in your browser signed in to this site. Give the user the url. Also returns expires_at, bytes, media_included and a message. Without the zip extension, returns available false and how to back up by FTP. Publisher only.',
                ['type' => 'object', 'properties' => new \stdClass(), 'required' => [], 'additionalProperties' => false],
                [], Role::Publisher, fn (ToolArgs $a, Actor $u): array => $this->export($u)),
        ];
    }

    /** @return array<string,mixed> */
    private function export(Actor $u): array
    {
        $exporter = $this->exporter ?? $this->app->exporter();
        if (!$exporter->available()) {
            return ['available' => false, 'message' => self::NO_ZIP];
        }
        $built = $exporter->build();
        $mb = static fn (int $bytes): string => number_format($bytes / 1_000_000, 1) . ' MB';
        $media = $built['media_included']
            ? 'The uploaded media and listed downloads are included.'
            : 'The uploaded media and listed downloads (' . $mb($built['media_bytes']) . ') are above the ' . $mb($this->app->config->exportMaxMediaBytes) . ' limit and were left out: copy public_html/media/ and data/files/ by FTP as well.';
        $result = ['bytes' => $built['bytes'], 'media_included' => $built['media_included']];
        if ($this->app->config->signin === null) {
            // No browser sign-in on this site, so nobody can be checked at /export: the zip stays on the server.
            return ['url' => null, 'expires_at' => null] + $result + [
                'message' => 'The backup was made, but downloading it needs browser sign-in, which this site does not have. '
                    . 'Download it by FTP from data/exports/ (it is deleted after 24 hours), or run `cms backup` on the server. ' . $media,
            ];
        }
        $link = $exporter->issueDownload($u, $built['file']);
        return ['url' => $this->app->config->baseUrl . '/export?t=' . $link['url_token'], 'expires_at' => $link['expires_at']] + $result + [
            'message' => 'Open the link in a browser signed in to this site as the user who asked; it works once, for 15 minutes. ' . $media,
        ];
    }

    /** @return array<string,mixed> */
    private function health(): array
    {
        $results = ($this->health ?? $this->app->healthCheck())->run();
        $worst = 'ok';
        $checks = [];
        foreach ($results as $r) {
            $checks[] = ['id' => $r->id, 'status' => $r->status, 'message' => $r->message];
            if ($r->status === 'fail' || ($r->status === 'warn' && $worst === 'ok')) {
                $worst = $r->status;
            }
        }
        return ['status' => $worst, 'checks' => $checks, 'checked_at' => $this->app->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z')];
    }
}
