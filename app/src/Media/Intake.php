<?php

declare(strict_types=1);

namespace ChatCms\Media;

use ChatCms\Error\MediaRejected;
use Psr\Http\Message\StreamInterface;

/** Copies an upload to disk chunk by chunk while hashing it; the bytes counted while writing decide the size. */
final class Intake
{
    private const int CHUNK = 1048576;
    private const int PROGRESS_SECONDS = 30;

    private readonly \Closure $clock;

    /** @param ?\Closure(): int $clock time() by default; the pace of $onProgress is taken from it */
    public function __construct(?\Closure $clock = null)
    {
        $this->clock = $clock ?? time(...);
    }

    /**
     * @param ?int $declaredBytes the length the sender announced; a body of another length did not arrive completely
     * @param ?\Closure(): void $onProgress called at most once every 30 seconds while bytes arrive
     * @return array{size:int, sha256:string, md5:string}
     * @throws MediaRejected
     * @throws \RuntimeException when the file cannot be written
     */
    public function write(StreamInterface $body, string $path, int $maxBytes, ?int $declaredBytes = null, ?\Closure $onProgress = null): array
    {
        $out = @fopen($path, 'wb');
        if ($out === false) {
            throw new \RuntimeException('Could not write the upload to disk');
        }
        $sha = hash_init('sha256');
        $md5 = hash_init('md5');
        $size = 0;
        $last = ($this->clock)();
        try {
            while (!$body->eof()) {
                $chunk = self::chunk($body);
                if ($chunk === '') {
                    break;
                }
                $size += strlen($chunk);
                if ($size > $maxBytes) {
                    throw new MediaRejected('too_large', MediaProcessor::tooLargeMessage(max($size, $declaredBytes ?? 0), $maxBytes));
                }
                if (@fwrite($out, $chunk) !== strlen($chunk)) {
                    throw new \RuntimeException('Could not write the upload to disk');
                }
                hash_update($sha, $chunk);
                hash_update($md5, $chunk);
                $last = $this->report($onProgress, $last);
            }
            if ($declaredBytes !== null && $size !== $declaredBytes) {
                throw new MediaRejected('empty', 'The file did not arrive completely. Please try again.');
            }
            if (!fclose($out)) {
                $out = null;
                throw new \RuntimeException('Could not write the upload to disk');
            }
            $out = null;
        } catch (\Throwable $e) {
            if (is_resource($out)) {
                fclose($out);
            }
            @unlink($path);
            throw $e;
        }
        return ['size' => $size, 'sha256' => hash_final($sha), 'md5' => hash_final($md5)];
    }

    /** Up to 1 MiB: a stream may hand out its bytes in small pieces. */
    private static function chunk(StreamInterface $body): string
    {
        $chunk = '';
        while (strlen($chunk) < self::CHUNK && !$body->eof()) {
            $piece = $body->read(self::CHUNK - strlen($chunk));
            if ($piece === '') {
                break;
            }
            $chunk .= $piece;
        }
        return $chunk;
    }

    private function report(?\Closure $onProgress, int $last): int
    {
        $now = ($this->clock)();
        if ($onProgress !== null && $now - $last >= self::PROGRESS_SECONDS) {
            $onProgress();
            return $now;
        }
        return $last;
    }
}
