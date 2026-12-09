<?php

declare(strict_types=1);

namespace ChatCms\Media;

use ChatCms\Actor;
use ChatCms\Auth\SafeFetcher;
use ChatCms\Config;
use ChatCms\Error\FetchRefused;
use ChatCms\Error\MediaRejected;

/** Imports a file from a public URL through the SSRF-safe fetcher, then adds it like an upload. */
final class MediaImporter
{
    private const int TIMEOUT_SECONDS = 15;
    private const int MAX_REDIRECTS = 3;

    public function __construct(
        private readonly SafeFetcher $fetcher,
        private readonly MediaLibrary $lib,
        private readonly MediaLimits $limits,
        private readonly Config $config,
    ) {
    }

    /** @throws FetchRefused|MediaRejected */
    public function import(Actor $a, string $url, string $alt, ?string $caption = null): AddResult
    {
        $max = $this->limits->maxBytes();
        try {
            $res = $this->fetcher->get($url, $max, self::TIMEOUT_SECONDS, $this->config->media['allow_http_import'], self::MAX_REDIRECTS);
        } catch (FetchRefused $e) {
            if ($e->reason === FetchRefused::TOO_LARGE) {
                throw new MediaRejected('too_large', sprintf('The file is larger than the limit of %s.', MediaProcessor::humanBytes($max)));
            }
            throw $e;
        }
        if ($res->status !== 200) {
            throw new FetchRefused("the server answered HTTP {$res->status}");
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        return $this->lib->add($a, $res->body, $alt, $caption, 'import', $host !== '' ? $host : null, FileNames::fromUrl($url));
    }
}
