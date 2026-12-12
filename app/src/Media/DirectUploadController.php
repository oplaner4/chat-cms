<?php

declare(strict_types=1);

namespace ChatCms\Media;

use ChatCms\Actor;
use ChatCms\Clock;
use ChatCms\Error\MediaRejected;
use ChatCms\Error\NotAllowed;
use ChatCms\Error\ValidationFailed;
use ChatCms\Mcp\ActorResolver;
use ChatCms\Media\S3\S3Store;
use ChatCms\Media\S3\StorageError;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The upload link's two routes in `direct` mode; the file itself goes from the client straight to the bucket.
 *
 * 1. `POST /upload/direct?t=…` with `X-File-Size` (and `X-File-Name`): records the ticket's one pending upload (a
 *    new request replaces the last one and deletes its object) and answers a signed PUT link for exactly that size,
 *    under `incoming/`. Uses no attempt.
 * 2. The client PUTs the file to that link.
 * 3. `POST /upload/complete?t=…`: claims the ticket (one attempt) and turns the pending upload into media after the
 *    same content check a PHP upload gets; the outcomes are those of `POST /upload`. The work runs on when the client
 *    disconnects, and the outcome is on `/upload/status`.
 *
 * In every other mode ($direct null) both routes answer 404 and no link is signed. Answers never name an object key.
 */
final class DirectUploadController
{
    /** The signed PUT lives about 1 MB/s of the file's size, at least 15 minutes, at most 12 hours. */
    private const int MIN_TTL = 900;
    private const int MAX_TTL = 43200;
    private const string NOT_UPLOADED = 'No file has arrived for this upload link yet. Upload the file first, then complete the upload.';

    public function __construct(
        private UploadTickets $t,
        private ActorResolver $actors,
        private MediaLibrary $lib,
        private MediaLimits $limits,
        private ?S3Store $direct,
        private UploadAnswers $answers,
        private Clock $clock,
    ) {
    }

    /** POST /upload/direct?t= */
    public function request(ServerRequestInterface $r): ResponseInterface
    {
        $direct = $this->direct;
        if ($direct === null) {
            return $this->notDirect();
        }
        $ticket = UploadAnswers::ticket($r);
        $uploadId = $ticket === null ? null : $this->t->uploadIdOf($ticket);
        if ($ticket === null || $uploadId === null) {
            return $this->answers->gone(false);
        }
        $size = $this->size($r->getHeaderLine('X-File-Size'));
        if ($size instanceof ResponseInterface) {
            return $size;
        }
        $ttl = max(self::MIN_TTL, min(self::MAX_TTL, (int) ceil($size / 1_000_000)));
        $until = $this->clock->now()->getTimestamp() + $ttl;
        $key = $direct->incomingKey($uploadId);
        $name = FileNames::fromHeader($r->getHeaderLine('X-File-Name'));
        $replaced = $this->t->pend($ticket, ['key' => $key, 'name' => $name, 'size' => $size], $until);
        if ($replaced === false) {
            return $this->t->peekProcessing($ticket) !== null ? $this->answers->stillProcessing(false) : $this->answers->gone(false);
        }
        $this->drop($replaced);
        return $this->answers->json(200, [
            'status' => 'ready',
            'put_url' => $direct->signedPut($key, $size, $ttl),
            'headers' => ['Content-Type' => 'application/octet-stream'],
            'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $until),
        ]);
    }

    /** POST /upload/complete?t= */
    public function complete(ServerRequestInterface $r): ResponseInterface
    {
        $direct = $this->direct;
        if ($direct === null) {
            return $this->notDirect();
        }
        $ticket = UploadAnswers::ticket($r);
        $data = $ticket === null ? null : $this->t->claim($ticket);
        if ($data === 'processing') {
            return $this->answers->stillProcessing(false);
        }
        if ($ticket === null || $data === null) {
            return $this->answers->gone(false);
        }
        // Copying a large object inside S3 may outlast the gateway: it runs on and records its outcome.
        ignore_user_abort(true);
        set_time_limit(0);
        try {
            $actor = $this->actors->resolve($data['claims']);
        } catch (NotAllowed) {
            // The user was removed from the allow-list since the link was issued: the link dies with it.
            $this->t->refuse($data, 'not_allowed', $ticket);
            $this->drop($data['pending']);
            return $this->answers->notAllowed(false);
        }
        if ($data['pending'] === null) {
            return $this->answers->rejected($ticket, $data, 'not_uploaded', self::NOT_UPLOADED, false);
        }
        return $this->store($direct, $ticket, $data, $actor);
    }

    /**
     * Checks and stores the claimed ticket's pending upload, and answers the outcome; addObject deletes the incoming
     * object once it is called, so it is deleted here only when that call is never reached.
     * @param array{upload_id:string, alt:string, attempts_left:int, pending:array{key:string, name:?string, size:int}} $data
     */
    private function store(S3Store $direct, string $ticket, array $data, Actor $actor): ResponseInterface
    {
        $pending = $data['pending'];
        $handedOver = false;
        try {
            $in = $direct->incoming($pending['key'], $pending['name'], $pending['size']);
            $handedOver = true;
            $result = $this->lib->addObject($actor, $in, $data['alt'], null, fn () => $this->t->progress($ticket));
        } catch (MediaRejected $e) {
            return $this->answers->rejected($ticket, $data, $e->reason, $e->getMessage(), false);
        } catch (ValidationFailed) {
            return $this->answers->rejected($ticket, $data, 'invalid_alt', UploadAnswers::INVALID_ALT, false);
        } catch (StorageError $e) {
            // The bucket's fault: the answer names its code, the log line carries only "S3: <code>".
            error_log('S3: ' . $e->s3Code);
            return $this->answers->rejected($ticket, $data, 'storage_error', $e->forPeople(), false, 502);
        } catch (\Throwable $e) {
            // Not the file's fault: count the attempt so the link stays usable, then let the front controller log it.
            try {
                $this->t->giveBack($ticket, $data, 'server_error');
            } catch (\Throwable) {
                // the original error matters more
            }
            throw $e;
        } finally {
            if (!$handedOver) {
                $this->drop($pending);
            }
        }
        $this->t->complete($ticket, $data['upload_id'], $result->id, $result->warnings);
        return $this->answers->json(201, ['status' => 'done', 'media_id' => $result->id]);
    }

    /** The announced size, or the answer refusing it; none of these touches the ticket. */
    private function size(string $header): int|ResponseInterface
    {
        if (!ctype_digit($header)) {
            return $this->answers->json(400, ['status' => 'refused', 'reason' => 'bad_request', 'message' => 'Send the size of the file in bytes in the X-File-Size header.']);
        }
        $size = (int) $header;
        if ($size === 0) {
            return $this->answers->json(422, ['status' => 'refused', 'reason' => 'empty', 'message' => 'This file is empty. Please choose another file.']);
        }
        if ($size > $this->limits->maxBytes()) {
            return $this->answers->json(422, ['status' => 'refused', 'reason' => 'too_large', 'message' => UploadAnswers::tooLarge($this->limits->maxBytes())->getMessage()]);
        }
        return $size;
    }

    /**
     * Deletes the object of a pending upload that will not be completed; one the bucket fails to delete goes with the
     * daily sweep of `incoming/`.
     * @param ?array{key:string, name:?string, size:int} $pending
     */
    private function drop(?array $pending): void
    {
        if ($pending === null || $this->direct === null) {
            return;
        }
        try {
            $this->direct->dropIncoming($pending['key']);
        } catch (StorageError $e) {
            error_log('S3: ' . $e->s3Code);
        }
    }

    private function notDirect(): ResponseInterface
    {
        return $this->answers->json(404, ['status' => 'refused', 'reason' => 'not_direct']);
    }
}
