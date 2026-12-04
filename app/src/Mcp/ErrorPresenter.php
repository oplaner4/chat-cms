<?php

declare(strict_types=1);

namespace ChatCms\Mcp;

use ChatCms\Clock;
use ChatCms\Draft\Change;
use ChatCms\Error\Conflict;
use ChatCms\Error\ContentInvalid;
use ChatCms\Error\DomainError;
use ChatCms\Error\DraftHasChanges;
use ChatCms\Error\Forbidden;
use ChatCms\Error\InvalidId;
use ChatCms\Error\MediaInUse;
use ChatCms\Error\MediaRejected;
use ChatCms\Error\NotRollbackable;
use ChatCms\Error\RenderFailed;
use ChatCms\Error\SlugTaken;
use ChatCms\Error\StaleDraft;
use ChatCms\Error\UnknownType;
use ChatCms\Error\ValidationFailed;
use ChatCms\Paths;
use ChatCms\Schema\FieldError;

final class ErrorPresenter
{
    public function __construct(private readonly Paths $paths, private readonly Clock $clock)
    {
    }

    /** @return array{error:string, message:string, details:array<string,mixed>} */
    public function present(\Throwable $e): array
    {
        if ($e instanceof DomainError) {
            return [
                'error' => (new \ReflectionClass($e))->getShortName(),
                'message' => $e->getMessage(),
                'details' => $this->details($e),
            ];
        }
        $incident = bin2hex(random_bytes(6));
        $this->log($e, $incident);
        return [
            'error' => 'InternalError',
            'message' => "Something went wrong on the server (incident $incident).",
            'details' => ['incident' => $incident],
        ];
    }

    /** @return array<string,mixed> */
    private function details(DomainError $e): array
    {
        return match (true) {
            $e instanceof ValidationFailed => ['errors' => self::fieldErrors($e->errors)],
            $e instanceof Conflict => ['current_version' => $e->currentVersion, 'by' => $e->by, 'at' => $e->at],
            $e instanceof StaleDraft => ['current_revision' => $e->currentRevision, 'changes_since' => self::changes($e->changesSince)],
            $e instanceof DraftHasChanges => ['draft_revision' => $e->revision, 'changes' => self::changes($e->changes)],
            $e instanceof ContentInvalid => ['entries' => array_map(self::fieldErrors(...), $e->byEntry)],
            $e instanceof RenderFailed => ['problems' => $e->problems],
            $e instanceof SlugTaken => ['slug' => $e->slug, 'by_entry' => $e->byEntry],
            $e instanceof Forbidden => ['required_role' => $e->required->value],
            $e instanceof NotRollbackable => ['release' => $e->releaseId, 'status' => $e->status],
            $e instanceof InvalidId => ['kind' => $e->kind, 'value' => $e->value],
            $e instanceof UnknownType => ['type' => $e->type],
            $e instanceof MediaRejected => ['reason' => $e->reason],
            $e instanceof MediaInUse => ['media_id' => $e->mediaId, 'used_by' => $e->usedBy],
            default => [],
        };
    }

    /**
     * @param list<FieldError> $errors
     * @return list<array{path:string, message:string}>
     */
    private static function fieldErrors(array $errors): array
    {
        return array_map(static fn (FieldError $f): array => ['path' => $f->path, 'message' => $f->message], array_values($errors));
    }

    /**
     * @param list<Change> $changes
     * @return list<array{key:string, kind:string, by:?string, at:?string}>
     */
    private static function changes(array $changes): array
    {
        return array_map(static fn (Change $c): array => ['key' => $c->key, 'kind' => $c->kind, 'by' => $c->byName, 'at' => $c->at], array_values($changes));
    }

    private function log(\Throwable $e, string $incident): void
    {
        try {
            $dir = $this->paths->data . '/logs';
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                return;
            }
            $line = json_encode([
                'at' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
                'incident' => $incident,
                'class' => $e::class,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($line !== false) {
                @file_put_contents($dir . '/mcp-errors.log', $line . "\n", FILE_APPEND | LOCK_EX);
            }
        } catch (\Throwable) {
            // Logging must never break error reporting.
        }
    }
}
