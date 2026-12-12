<?php

declare(strict_types=1);

namespace ChatCms\Media;

use ChatCms\Actor;
use ChatCms\Auth\SafeFetcher;
use ChatCms\Config;
use ChatCms\Error\FetchRefused;
use ChatCms\Error\MediaRejected;
use Nyholm\Psr7\Stream;

/** Imports a file from a public URL through the SSRF-safe fetcher, then adds it like an upload. */
final class MediaImporter
{
    private const int BASE_TIMEOUT_SECONDS = 15;
    private const int MAX_TIMEOUT_SECONDS = 600;
    private const int BYTES_PER_SECOND_BUDGET = 2_000_000;
    private const int MAX_REDIRECTS = 3;

    public function __construct(
        private readonly SafeFetcher $fetcher,
        private readonly MediaLibrary $lib,
        private readonly MediaLimits $limits,
        private readonly Config $config,
    ) {
    }

    /** 15 seconds plus 1 second per 2 MB, at most 10 minutes: a big file needs time to arrive. */
    public static function timeoutFor(int $maxBytes): int
    {
        return min(self::MAX_TIMEOUT_SECONDS, self::BASE_TIMEOUT_SECONDS + intdiv($maxBytes, self::BYTES_PER_SECOND_BUDGET));
    }

    /** @throws FetchRefused|MediaRejected */
    public function import(Actor $a, string $url, string $alt, ?string $caption = null): AddResult
    {
        $max = $this->limits->maxBytes();
        // Small bodies stay in memory, bigger ones spill to a temporary file.
        $sink = fopen('php://temp/maxmemory:1048576', 'w+');
        if ($sink === false) {
            throw new \RuntimeException('Could not open a temporary download');
        }
        try {
            return $this->fetchInto($sink, $a, $url, $alt, $caption, $max);
        } finally {
            if (is_resource($sink)) { // the stream wrapping it closes it when it is released
                fclose($sink);
            }
        }
    }

    /**
     * @param resource $sink
     * @throws FetchRefused|MediaRejected
     */
    private function fetchInto($sink, Actor $a, string $url, string $alt, ?string $caption, int $max): AddResult
    {
        try {
            $res = $this->fetcher->get($url, $max, self::timeoutFor($max), $this->config->media['allow_http_import'], self::MAX_REDIRECTS, $sink);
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
        rewind($sink);
        return $this->lib->addStream($a, Stream::create($sink), FileNames::fromUrl($url), $alt, $caption, 'import', $host !== '' ? $host : null);
    }
}
