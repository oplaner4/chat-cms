<?php

declare(strict_types=1);

namespace ChatCms\Store;

use ChatCms\Actor;
use ChatCms\Clock;
use ChatCms\Paths;

final class AuditLog
{
    public function __construct(private Paths $p, private Clock $c)
    {
    }

    /** @param array<mixed> $details */
    public function append(?Actor $actor, string $action, array $details = []): void
    {
        $now = $this->c->now()->setTimezone(new \DateTimeZone('UTC'));
        $row = [
            'at' => $now->format('Y-m-d\TH:i:s\Z'),
            'userId' => $actor?->id,
            'userName' => $actor?->name,
            'role' => $actor?->role->value,
            'client' => $actor?->client,
            'action' => $action,
            'details' => $details,
        ];
        $line = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        if (!is_dir($this->p->data) && !@mkdir($this->p->data, 0775, true) && !is_dir($this->p->data)) {
            throw new \RuntimeException('Cannot create data directory');
        }
        if (file_put_contents($this->p->data . '/audit-' . $now->format('Y') . '.log', $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
            throw new \RuntimeException('Cannot write audit log');
        }
    }

    /** @return list<array{at:string,userId:?string,userName:?string,role:?string,client:?string,action:string,details:array<mixed>}> newest first */
    public function read(int $limit = 50, ?string $userId = null, ?string $action = null): array
    {
        $files = glob($this->p->data . '/audit-*.log') ?: [];
        rsort($files, SORT_STRING);
        $out = [];
        if ($limit < 1) {
            return $out;
        }
        foreach ($files as $f) {
            $lines = file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            for ($i = count($lines) - 1; $i >= 0; $i--) {
                $row = json_decode($lines[$i], true);
                if (!is_array($row)) {
                    continue;
                }
                if (($userId !== null && ($row['userId'] ?? null) !== $userId) || ($action !== null && ($row['action'] ?? null) !== $action)) {
                    continue;
                }
                $out[] = $row;
                if (count($out) >= $limit) {
                    return $out;
                }
            }
        }
        return $out;
    }
}
