<?php

declare(strict_types=1);

namespace ChatCms\Mcp\Tools;

use ChatCms\Actor;
use ChatCms\App;
use ChatCms\Mcp\ToolArgs;
use ChatCms\Mcp\ToolDefinition;
use ChatCms\Ops\Health\HealthCheck;
use ChatCms\Role;

/** Publisher-only operations tools. */
final class OpsTools
{
    public function __construct(private readonly App $app, private readonly ?HealthCheck $health = null)
    {
    }

    /** @return list<ToolDefinition> */
    public function definitions(): array
    {
        return [
            new ToolDefinition('site_health', 'Check the site', 'Check the site\'s health: PHP and folder setup, the live release, security headers, and whether the web server serves the site correctly (the site requests itself over HTTP). Returns status (the worst of all checks: ok, warn or fail) and a list of checks, each with id, status and a message. Publisher only.',
                ['type' => 'object', 'properties' => new \stdClass(), 'required' => [], 'additionalProperties' => false],
                ['read_only' => true], Role::Publisher, fn (ToolArgs $a, Actor $u): array => $this->health()),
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
