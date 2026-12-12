<?php

declare(strict_types=1);

namespace ChatCms\Media;

use ChatCms\Auth\Http\Html;
use ChatCms\Auth\Http\SecurityHeaders;
use ChatCms\Error\MediaRejected;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The answers the upload routes share (UploadController, DirectUploadController): JSON for agents and the upload
 * page's script, the result pages for a plain form, and the ticket from the query. Messages are for people and never
 * name a path or a key.
 */
final class UploadAnswers
{
    public const string GONE = 'This upload link has expired or was already used. Ask the chat for a new one.';
    public const string INVALID_ALT = 'This file needs a description (alt text) of 1 to 500 characters, and the one given in the chat does not fit. Ask the chat for a new upload link.';
    public const string NOT_ALLOWED = 'Your account is no longer allowed to upload to this site.';

    public function __construct(private UploadTickets $t, private Html $html)
    {
    }

    public function stillProcessing(bool $html): ResponseInterface
    {
        $message = 'This file is still being checked.';
        return $html
            ? $this->html->page('upload-done.html.twig', ['ok' => true, 'title' => 'Still checking', 'message' => $message, 'attempts_left' => 0], 409)
            : $this->json(409, ['status' => 'processing', 'message' => $message]);
    }

    /**
     * Gives the claimed ticket back with one fewer attempt and answers why.
     * @param array{upload_id:string, attempts_left:int} $data what UploadTickets::claim() returned
     */
    public function rejected(string $ticket, array $data, string $reason, string $message, bool $html, int $status = 422): ResponseInterface
    {
        $this->t->giveBack($ticket, $data, $reason);
        $left = max(0, $data['attempts_left'] - 1);
        if ($html) {
            return $this->html->page('upload-done.html.twig', [
                'ok' => false, 'title' => 'Not uploaded', 'message' => $message, 'attempts_left' => $left, 'ticket' => $ticket,
            ], $status);
        }
        return $this->json($status, ['status' => 'rejected', 'reason' => $reason, 'message' => $message, 'attempts_left' => $left]);
    }

    /** The user the ticket was issued to was removed from the allow-list (the caller refuses the ticket). */
    public function notAllowed(bool $html): ResponseInterface
    {
        return $html
            ? $this->html->page('denied.html.twig', ['title' => 'Upload refused', 'message' => self::NOT_ALLOWED], 403)
            : $this->json(403, ['status' => 'refused', 'message' => self::NOT_ALLOWED]);
    }

    public function gone(bool $html): ResponseInterface
    {
        return $html
            ? $this->html->page('error.html.twig', ['title' => 'Upload link not valid', 'message' => self::GONE], 410)
            : $this->json(410, ['status' => 'expired', 'message' => self::GONE]);
    }

    public static function tooLarge(int $maxBytes): MediaRejected
    {
        return new MediaRejected('too_large', sprintf('This file is too large; the limit is %s. Please upload a smaller file.', MediaProcessor::humanBytes($maxBytes)));
    }

    public static function ticket(ServerRequestInterface $r): ?string
    {
        $t = $r->getQueryParams()['t'] ?? null;
        return is_string($t) && preg_match('/^[0-9a-f]{32}$/D', $t) === 1 ? $t : null;
    }

    /** @param array<string, mixed> $body */
    public function json(int $status, array $body): ResponseInterface
    {
        $f = new Psr17Factory();
        return SecurityHeaders::apply($f->createResponse($status)
            ->withHeader('Content-Type', 'application/json')
            ->withBody($f->createStream(json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))));
    }
}
