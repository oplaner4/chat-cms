<?php

declare(strict_types=1);

namespace ChatCms\Media;

use ChatCms\Auth\Http\Html;
use ChatCms\Auth\Http\SecurityHeaders;
use ChatCms\Error\MediaRejected;
use ChatCms\Error\NotAllowed;
use ChatCms\Error\ValidationFailed;
use ChatCms\Mcp\ActorResolver;
use Nyholm\Psr7\Factory\Psr17Factory;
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
 */
final class UploadController
{
    private const string GONE = 'This upload link has expired or was already used. Ask the chat for a new one.';

    public function __construct(
        private UploadTickets $t,
        private ActorResolver $actors,
        private MediaLibrary $lib,
        private MediaLimits $limits,
        private Html $html,
    ) {
    }

    /** GET /upload?t= */
    public function show(ServerRequestInterface $r): ResponseInterface
    {
        $ticket = self::ticket($r);
        $data = $ticket === null ? null : $this->t->peek($ticket);
        if ($ticket === null || $data === null) {
            return $this->gone(true);
        }
        $types = $this->limits->types();
        return $this->html->page('upload.html.twig', [
            'ticket' => $ticket,
            'purpose' => $data['purpose'],
            'alt' => $data['alt'],
            'types' => $types->describe(plural: true),
            'type' => $types->describe(),
            'accept' => implode(',', $types->mimes()),
            'extensions' => json_encode($types->fileExtensions(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'max_size' => MediaProcessor::humanBytes($this->limits->maxBytes()),
            'max_bytes' => $this->limits->maxBytes(),
            'attempts_left' => $data['attempts_left'],
        ], 200, null, ['upload.js']);
    }

    /** POST /upload?t= */
    public function receive(ServerRequestInterface $r): ResponseInterface
    {
        $html = self::isMultipart($r);
        $ticket = self::ticket($r);
        $data = $ticket === null ? null : $this->t->claim($ticket);
        if ($ticket === null || $data === null) {
            return $this->gone($html);
        }
        try {
            $actor = $this->actors->resolve($data['claims']);
        } catch (NotAllowed) {
            // The user was removed from the allow-list since the link was issued: the link dies with it.
            $this->t->refuse($data, 'not_allowed');
            $message = 'Your account is no longer allowed to upload to this site.';
            return $html
                ? $this->html->page('denied.html.twig', ['title' => 'Upload refused', 'message' => $message], 403)
                : $this->json(403, ['status' => 'refused', 'message' => $message]);
        }

        try {
            [$bytes, $name] = $html ? $this->multipartFile($r) : [$this->rawBytes($r), FileNames::fromHeader($r->getHeaderLine('X-File-Name'))];
            $result = $this->lib->add($actor, $bytes, $data['alt'], null, 'upload', null, $name);
        } catch (MediaRejected $e) {
            return $this->rejected($ticket, $data, $e->reason, $e->getMessage(), $html);
        } catch (ValidationFailed) {
            // The alt text comes from the ticket; request_upload checks it up front, so this is a fallback.
            return $this->rejected($ticket, $data, 'invalid_alt', 'This file needs a description (alt text) of 1 to 500 characters, and the one given in the chat does not fit. Ask the chat for a new upload link.', $html);
        } catch (\Throwable $e) {
            // Not the file's fault: count the attempt so the link stays usable, then let the front controller log it.
            try {
                $this->t->giveBack($ticket, $data, 'server_error');
            } catch (\Throwable) {
                // the original error matters more
            }
            throw $e;
        }

        $this->t->complete($data['upload_id'], $result->id, $result->warnings);
        return $html
            ? $this->html->page('upload-done.html.twig', ['ok' => true, 'title' => 'Uploaded', 'message' => 'Uploaded. You can go back to the chat.', 'attempts_left' => 0], 201)
            : $this->json(201, ['status' => 'done', 'media_id' => $result->id]);
    }

    /** @param array{upload_id:string, attempts_left:int} $data */
    private function rejected(string $ticket, array $data, string $reason, string $message, bool $html): ResponseInterface
    {
        $this->t->giveBack($ticket, $data, $reason);
        $left = max(0, $data['attempts_left'] - 1);
        if ($html) {
            return $this->html->page('upload-done.html.twig', [
                'ok' => false, 'title' => 'Not uploaded', 'message' => $message, 'attempts_left' => $left, 'ticket' => $ticket,
            ], 422);
        }
        return $this->json(422, ['status' => 'rejected', 'reason' => $reason, 'message' => $message, 'attempts_left' => $left]);
    }

    private function gone(bool $html): ResponseInterface
    {
        return $html
            ? $this->html->page('error.html.twig', ['title' => 'Upload link not valid', 'message' => self::GONE], 410)
            : $this->json(410, ['status' => 'expired', 'message' => self::GONE]);
    }

    /**
     * The file's bytes and the name the browser gave it.
     * @return array{string, ?string}
     * @throws MediaRejected
     */
    private function multipartFile(ServerRequestInterface $r): array
    {
        $file = $r->getUploadedFiles()['file'] ?? null;
        if (!$file instanceof UploadedFileInterface || $file->getError() === UPLOAD_ERR_NO_FILE) {
            // PHP drops the whole body when it exceeds post_max_size, so no part arrives at all.
            if ($this->declaredLength($r) > $this->limits->maxBytes()) {
                throw $this->tooLarge();
            }
            throw new MediaRejected('empty', 'No file arrived. Please choose a file and try again.');
        }
        switch ($file->getError()) {
            case UPLOAD_ERR_OK:
                return [$this->readLimited($file->getStream()), $file->getClientFilename()];
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                throw $this->tooLarge();
            case UPLOAD_ERR_PARTIAL:
                throw new MediaRejected('empty', 'The file did not arrive completely. Please try again.');
            default:
                throw new \RuntimeException('PHP could not store the uploaded file (upload error ' . $file->getError() . ')');
        }
    }

    /** @throws MediaRejected */
    private function rawBytes(ServerRequestInterface $r): string
    {
        if ($this->declaredLength($r) > $this->limits->maxBytes()) {
            throw $this->tooLarge();
        }
        return $this->readLimited($r->getBody());
    }

    /**
     * Reads at most maxBytes + 1 bytes; more than maxBytes means too large.
     * @throws MediaRejected
     */
    private function readLimited(StreamInterface $s): string
    {
        $max = $this->limits->maxBytes();
        $bytes = '';
        while (!$s->eof() && strlen($bytes) <= $max) {
            $chunk = $s->read(min(1048576, $max + 1 - strlen($bytes)));
            if ($chunk === '') {
                break;
            }
            $bytes .= $chunk;
        }
        if (strlen($bytes) > $max) {
            throw $this->tooLarge();
        }
        return $bytes;
    }

    private function tooLarge(): MediaRejected
    {
        return new MediaRejected('too_large', sprintf('This file is too large; the limit is %s. Please upload a smaller file.', MediaProcessor::humanBytes($this->limits->maxBytes())));
    }

    private function declaredLength(ServerRequestInterface $r): int
    {
        $v = trim($r->getHeaderLine('Content-Length'));
        return ctype_digit($v) ? (int) $v : 0;
    }

    private static function isMultipart(ServerRequestInterface $r): bool
    {
        return str_starts_with(strtolower(trim($r->getHeaderLine('Content-Type'))), 'multipart/form-data');
    }

    private static function ticket(ServerRequestInterface $r): ?string
    {
        $t = $r->getQueryParams()['t'] ?? null;
        return is_string($t) && preg_match('/^[0-9a-f]{32}$/D', $t) === 1 ? $t : null;
    }

    /** @param array<string, mixed> $body */
    private function json(int $status, array $body): ResponseInterface
    {
        $f = new Psr17Factory();
        return SecurityHeaders::apply($f->createResponse($status)
            ->withHeader('Content-Type', 'application/json')
            ->withBody($f->createStream(json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))));
    }
}
