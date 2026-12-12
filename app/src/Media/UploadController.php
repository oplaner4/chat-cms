<?php

declare(strict_types=1);

namespace ChatCms\Media;

use ChatCms\Auth\Http\Html;
use ChatCms\Error\MediaRejected;
use ChatCms\Error\NotAllowed;
use ChatCms\Error\ValidationFailed;
use ChatCms\Mcp\ActorResolver;
use ChatCms\Media\S3\StorageError;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;

/**
 * The one-time upload link /upload?t=<ticket>. GET shows a plain form; its one inline script (upload.js) adds drag
 * and drop, paste, a preview, checks and progress, and sends the file as the raw body. POST takes one file,
 * either as the `file` part of a multipart form (answered with HTML) or as the raw request body (answered
 * with JSON, for agents with a shell). No sign-in: the ticket is the credential, and the allow-list is
 * checked again for the user it was issued to. Messages are for people and never name a path.
 *
 * In `direct` mode ($direct) a file never comes through here: POST answers with the three steps of
 * DirectUploadController instead, without claiming the ticket.
 */
final class UploadController
{
    /** What a person who posted the form without its script is told in `direct` mode. */
    public const string USE_THE_PAGE = 'This site takes files only through its upload page with JavaScript turned on. Turn JavaScript on for this page and try again; nothing was kept and no attempt was used.';

    private UploadAnswers $answers;

    /**
     * @param string $baseUrl the site's base URL, for the steps a POST is told in `direct` mode
     * @param list<string> $uploadOrigins where the page's script may send the file (Config::uploadOrigins())
     */
    public function __construct(
        private UploadTickets $t,
        private ActorResolver $actors,
        private MediaLibrary $lib,
        private MediaLimits $limits,
        private Html $html,
        private bool $direct = false,
        private string $baseUrl = '',
        private array $uploadOrigins = [],
    ) {
        $this->answers = new UploadAnswers($t, $html);
    }

    /** GET /upload?t= */
    public function show(ServerRequestInterface $r): ResponseInterface
    {
        $ticket = UploadAnswers::ticket($r);
        $data = $ticket === null ? null : $this->t->peek($ticket);
        $processing = false;
        if ($ticket !== null && $data === null) {
            $data = $this->t->peekProcessing($ticket);
            $processing = $data !== null;
        }
        if ($ticket === null || $data === null) {
            return $this->answers->gone(true);
        }
        $types = $this->limits->types();
        return $this->html->page('upload.html.twig', [
            'ticket' => $ticket,
            'purpose' => $data['purpose'],
            'alt' => $data['alt'],
            'types' => $types->describe(plural: true),
            'type' => $types->describe(),
            'accept' => $types->accept(),
            'extensions' => json_encode($types->fileExtensions(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'max_size' => MediaProcessor::humanBytes($this->limits->maxBytes()),
            'max_bytes' => $this->limits->maxBytes(),
            'attempts_left' => $data['attempts_left'],
            'processing' => $processing,
            'direct' => $this->direct,
        ], 200, null, ['upload.js'], $this->uploadOrigins);
    }

    /** POST /upload?t= */
    public function receive(ServerRequestInterface $r): ResponseInterface
    {
        $html = self::isMultipart($r);
        $ticket = UploadAnswers::ticket($r);
        if ($this->direct) {
            return $this->useDirectUpload($ticket, $html);
        }
        $data = $ticket === null ? null : $this->t->claim($ticket);
        if ($data === 'processing') {
            return $this->answers->stillProcessing($html);
        }
        if ($ticket === null || $data === null) {
            return $this->answers->gone($html);
        }
        // The check may take minutes: it runs on and records its outcome even when the browser gives up waiting.
        ignore_user_abort(true);
        set_time_limit(0);
        try {
            $actor = $this->actors->resolve($data['claims']);
        } catch (NotAllowed) {
            // The user was removed from the allow-list since the link was issued: the link dies with it.
            $this->t->refuse($data, 'not_allowed', $ticket);
            return $this->answers->notAllowed($html);
        }

        try {
            [$body, $name, $declared] = $html ? $this->multipartFile($r) : $this->rawBody($r);
            $result = $this->lib->addStream($actor, $body, $name, $data['alt'], null, 'upload', null, $declared, fn () => $this->t->progress($ticket));
        } catch (MediaRejected $e) {
            return $this->answers->rejected($ticket, $data, $e->reason, $e->getMessage(), $html);
        } catch (ValidationFailed) {
            // The alt text comes from the ticket; request_upload checks it up front, so this is a fallback.
            return $this->answers->rejected($ticket, $data, 'invalid_alt', UploadAnswers::INVALID_ALT, $html);
        } catch (StorageError $e) {
            // Not the file's fault either, but the bucket's: the answer names its code (502, which upload.js still
            // reads as an answer), the log line carries only "S3: <code>".
            error_log('S3: ' . $e->s3Code);
            return $this->answers->rejected($ticket, $data, 'storage_error', $e->forPeople(), $html, 502);
        } catch (\Throwable $e) {
            // Not the file's fault: count the attempt so the link stays usable, then let the front controller log it.
            try {
                $this->t->giveBack($ticket, $data, 'server_error');
            } catch (\Throwable) {
                // the original error matters more
            }
            throw $e;
        }

        $this->t->complete($ticket, $data['upload_id'], $result->id, $result->warnings);
        return $html
            ? $this->html->page('upload-done.html.twig', ['ok' => true, 'title' => 'Uploaded', 'message' => 'Uploaded. You can go back to the chat.', 'attempts_left' => 0], 201)
            : $this->answers->json(201, ['status' => 'done', 'media_id' => $result->id]);
    }

    /** `direct` mode: the file goes straight to the bucket in three steps; the ticket is left as it is. */
    private function useDirectUpload(?string $ticket, bool $html): ResponseInterface
    {
        if ($ticket === null || $this->t->uploadIdOf($ticket) === null) {
            return $this->answers->gone($html);
        }
        if ($html) {
            // The upload page, opened again with its script, takes the file the direct way; this POST used no attempt.
            $left = $this->t->peek($ticket)['attempts_left'] ?? 0;
            return $this->html->page('upload-done.html.twig', ['ok' => false, 'title' => 'Not uploaded', 'message' => self::USE_THE_PAGE, 'attempts_left' => $left, 'ticket' => $ticket], 400);
        }
        $message = 'This site takes files straight into its storage: ask for an upload link with POST /upload/direct, PUT the file to it, then POST /upload/complete.';
        $query = '?t=' . $ticket;
        return $this->answers->json(400, ['status' => 'refused', 'reason' => 'use_direct_upload', 'message' => $message, 'steps' => [
            'POST ' . $this->baseUrl . '/upload/direct' . $query,
            'PUT the file to put_url',
            'POST ' . $this->baseUrl . '/upload/complete' . $query,
        ]]);
    }

    /** GET /upload/status?t=: the outcome of the upload behind a ticket, for a page or agent that lost the POST's answer. */
    public function status(ServerRequestInterface $r): ResponseInterface
    {
        $ticket = UploadAnswers::ticket($r);
        $uploadId = $ticket === null ? null : $this->t->uploadIdOf($ticket);
        $response = $uploadId === null
            ? $this->answers->json(410, ['status' => 'expired', 'message' => UploadAnswers::GONE])
            : $this->answers->json(200, $this->t->status($uploadId));
        return $response->withHeader('Cache-Control', 'no-store');
    }

    /**
     * The file's stream and the name the browser gave it; PHP's UPLOAD_ERR_PARTIAL tells a short file, so no length.
     * @return array{StreamInterface, ?string, ?int}
     * @throws MediaRejected
     */
    private function multipartFile(ServerRequestInterface $r): array
    {
        $file = $r->getUploadedFiles()['file'] ?? null;
        if (!$file instanceof UploadedFileInterface || $file->getError() === UPLOAD_ERR_NO_FILE) {
            // PHP drops the whole body when it exceeds post_max_size, so no part arrives at all.
            if (($this->declaredLength($r) ?? 0) > $this->limits->maxBytes()) {
                throw $this->tooLarge();
            }
            throw new MediaRejected('empty', 'No file arrived. Please choose a file and try again.');
        }
        switch ($file->getError()) {
            case UPLOAD_ERR_OK:
                return [$file->getStream(), $file->getClientFilename(), null];
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                throw $this->tooLarge();
            case UPLOAD_ERR_PARTIAL:
                throw new MediaRejected('empty', 'The file did not arrive completely. Please try again.');
            default:
                throw new \RuntimeException('PHP could not store the uploaded file (upload error ' . $file->getError() . ')');
        }
    }

    /**
     * The raw body and the length the sender announced (none for a chunked body: the bytes counted decide).
     * @return array{StreamInterface, ?string, ?int}
     * @throws MediaRejected
     */
    private function rawBody(ServerRequestInterface $r): array
    {
        $declared = $this->declaredLength($r);
        if ($declared !== null && $declared > $this->limits->maxBytes()) {
            throw $this->tooLarge();
        }
        return [$r->getBody(), FileNames::fromHeader($r->getHeaderLine('X-File-Name')), $declared];
    }

    private function tooLarge(): MediaRejected
    {
        return UploadAnswers::tooLarge($this->limits->maxBytes());
    }

    private function declaredLength(ServerRequestInterface $r): ?int
    {
        $v = trim($r->getHeaderLine('Content-Length'));
        return ctype_digit($v) ? (int) $v : null;
    }

    private static function isMultipart(ServerRequestInterface $r): bool
    {
        return str_starts_with(strtolower(trim($r->getHeaderLine('Content-Type'))), 'multipart/form-data');
    }
}
