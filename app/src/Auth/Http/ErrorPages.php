<?php

declare(strict_types=1);

namespace ChatCms\Auth\Http;

use ChatCms\Clock;
use ChatCms\Error\UpstreamFailed;
use ChatCms\Paths;
use Psr\Http\Message\ResponseInterface;

/**
 * Error pages for people: a short message and an incident id; the details go to
 * {data}/logs/auth-errors.log as one JSON line {at, incident, class, message}. Never a stack trace,
 * and callers never put codes, tokens, states or secrets into the detail.
 */
final class ErrorPages
{
    public function __construct(private Html $html, private Paths $p, private Clock $clock)
    {
    }

    public function page(int $status, string $title, string $message, string $detail, ?\Throwable $e = null): ResponseInterface
    {
        $incident = $this->log($e === null ? 'request' : get_class($e), $detail);
        return $this->html->page('error.html.twig', ['title' => $title, 'message' => $message, 'incident_id' => $incident], $status);
    }

    /** A request that cannot be honoured (bad link, expired or foreign flow). */
    public function badRequest(string $message, string $detail): ResponseInterface
    {
        return $this->page(400, 'This sign-in link cannot be used', $message, $detail);
    }

    public function unexpected(\Throwable $e): ResponseInterface
    {
        $detail = $e instanceof UpstreamFailed && $e->detail !== null ? $e->detail : $e->getMessage();
        return $this->page(500, 'Something went wrong', 'The sign-in could not be completed. Please try again.', $detail, $e);
    }

    /** @return string the incident id */
    public function log(string $class, string $message): string
    {
        $incident = bin2hex(random_bytes(6));
        try {
            $dir = $this->p->data . '/logs';
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            $line = json_encode([
                'at' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
                'incident' => $incident,
                'class' => $class,
                'message' => $message,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            @file_put_contents($dir . '/auth-errors.log', $line . "\n", FILE_APPEND | LOCK_EX);
        } catch (\Throwable) {
            // logging must never break the error page
        }
        return $incident;
    }
}
