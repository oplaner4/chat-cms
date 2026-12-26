<?php

declare(strict_types=1);

namespace ChatCms\Mcp;

use ChatCms\Clock;
use ChatCms\Draft\Change;
use ChatCms\Error\Conflict;
use ChatCms\Error\ContentInvalid;
use ChatCms\Error\DomainError;
use ChatCms\Error\DraftHasChanges;
use ChatCms\Error\EntryInUse;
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
        foreach (self::detailReaders() as $class => $read) {
            if ($e instanceof $class) {
                return $read($e);
            }
        }
        return [];
    }

    /**
     * The details of each error class, in the order they are tried: the first class the error is an instance of wins.
     *
     * @return array<class-string<DomainError>, \Closure(DomainError): array<string,mixed>>
     */
    private static function detailReaders(): array
    {
        return [
            ValidationFailed::class => static fn (ValidationFailed $e): array => ['errors' => self::fieldErrors($e->errors)],
            Conflict::class => static fn (Conflict $e): array => ['current_version' => $e->currentVersion, 'by' => $e->by, 'at' => $e->at],
            StaleDraft::class => static fn (StaleDraft $e): array => ['current_revision' => $e->currentRevision, 'changes_since' => self::changes($e->changesSince)],
            DraftHasChanges::class => static fn (DraftHasChanges $e): array => ['draft_revision' => $e->revision, 'changes' => self::changes($e->changes)],
            ContentInvalid::class => static fn (ContentInvalid $e): array => ['entries' => array_map(self::fieldErrors(...), $e->byEntry)],
            RenderFailed::class => static fn (RenderFailed $e): array => ['problems' => $e->problems],
            SlugTaken::class => static fn (SlugTaken $e): array => ['slug' => $e->slug, 'by_entry' => $e->byEntry],
            Forbidden::class => static fn (Forbidden $e): array => ['required_role' => $e->required->value],
            NotRollbackable::class => static fn (NotRollbackable $e): array => ['release' => $e->releaseId, 'status' => $e->status],
            InvalidId::class => static fn (InvalidId $e): array => ['kind' => $e->kind, 'value' => $e->value],
            UnknownType::class => static fn (UnknownType $e): array => ['type' => $e->type],
            MediaRejected::class => static fn (MediaRejected $e): array => ['reason' => $e->reason],
            EntryInUse::class => static fn (EntryInUse $e): array => ['entry' => $e->key, 'used_by' => $e->usedBy],
            MediaInUse::class => static fn (MediaInUse $e): array => ['media_id' => $e->mediaId, 'used_by' => $e->usedBy],
        ];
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
