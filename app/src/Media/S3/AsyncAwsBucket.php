<?php

declare(strict_types=1);

namespace ChatCms\Media\S3;

use AsyncAws\Core\Exception\Exception as AwsException;
use AsyncAws\Core\Exception\Http\HttpException;
use AsyncAws\S3\Exception\NoSuchKeyException;
use AsyncAws\S3\Input\GetObjectRequest;
use AsyncAws\S3\S3Client;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * `Bucket` on AsyncAws S3 and Symfony HttpClient: the only class that names either library. Requests fail after 60
 * seconds without any byte (no limit on the whole transfer); a put's progress hook is paced by `$clock`. Errors
 * become `StorageError` with the S3 code only: the library's own message, and anything chained to it, is dropped.
 * An answer the library cannot read (not S3's XML, such as a proxy's HTML page) is `invalid_response`.
 * The signed GET link is the library's; the signed PUT link is `SignedUrl`'s, which also pins the size and the type.
 */
final class AsyncAwsBucket implements Bucket
{
    private const int PROGRESS_EVERY = 30;

    private readonly HttpClientInterface $http;
    private readonly S3Client $s3;
    private readonly StorageConfig $config;
    private readonly string $bucket;
    private readonly \Closure $clock;
    private ?\Closure $onProgress = null;
    private int $lastProgress = 0;
    private int $uploadedAtProgress = 0;
    private ?\Throwable $progressError = null;

    /** @param ?string $bucket the bucket to use in place of `$c->bucket` (the private bucket) */
    public function __construct(StorageConfig $c, ?HttpClientInterface $http = null, ?\Closure $clock = null, ?string $bucket = null)
    {
        $this->clock = $clock ?? time(...);
        $this->config = $c;
        $this->bucket = $bucket ?? $c->bucket;
        $this->http = ($http ?? HttpClient::create())->withOptions([
            'timeout' => 60,
            'on_progress' => $this->progress(...),
        ]);
        $this->s3 = $this->client($this->http);
    }

    public function name(): string
    {
        return $this->bucket;
    }

    public function put(string $key, mixed $body, string $contentType, ?string $disposition = null, ?\Closure $onProgress = null): void
    {
        $input = [
            'Bucket' => $this->bucket,
            'Key' => $key,
            'Body' => $body,
            'ContentType' => $contentType,
            'CacheControl' => self::CACHE_CONTROL,
        ];
        if ($disposition !== null) {
            $input['ContentDisposition'] = $disposition;
        }
        $this->onProgress = $onProgress;
        $this->lastProgress = ($this->clock)();
        $this->uploadedAtProgress = 0;
        $this->progressError = null;
        $failed = null;
        try {
            self::guard(fn () => $this->s3->putObject($input)->resolve());
        } catch (\Throwable $e) {
            $failed = $e;
        } finally {
            $this->onProgress = null;
        }
        // An error of the caller's own hook wins over whatever the request it aborted became.
        $error = $this->progressError ?? $failed;
        $this->progressError = null;
        if ($error !== null) {
            throw $error;
        }
    }

    public function head(string $key): ?ObjectInfo
    {
        return self::guard(function () use ($key): ?ObjectInfo {
            try {
                $out = $this->s3->headObject(['Bucket' => $this->bucket, 'Key' => $key]);
                $out->resolve();
            } catch (NoSuchKeyException) {
                return null;
            }
            return new ObjectInfo(
                $key,
                (int) $out->getContentLength(),
                (int) $out->getLastModified()?->getTimestamp(),
                (string) $out->getEtag(),
            );
        });
    }

    public function get(string $key, ?string $range = null, ?string $ifNoneMatch = null, ?int $ifModifiedSince = null, ?string $ifMatch = null): Fetched
    {
        $input = array_filter([
            'Bucket' => $this->bucket,
            'Key' => $key,
            'Range' => $range,
            'IfNoneMatch' => $ifNoneMatch,
            'IfMatch' => $ifMatch,
            'IfModifiedSince' => $ifModifiedSince === null ? null : (new \DateTimeImmutable())->setTimestamp($ifModifiedSince),
        ], static fn ($v) => $v !== null);
        return self::guard(function () use ($input): Fetched {
            try {
                $out = $this->s3->getObject($input);
                $out->resolve();
            } catch (NoSuchKeyException) {
                return new Fetched(404);
            } catch (HttpException $e) {
                return self::notFetched($e);
            }
            // The body is streamed from the HTTP response itself: the library's own stream copies every byte into a
            // temporary file as well.
            $response = $out->info()['response'];
            $headers = $response->getHeaders(false);
            return new Fetched(
                $response->getStatusCode(),
                isset($headers['content-length'][0]) ? (int) $headers['content-length'][0] : null,
                $headers['content-range'][0] ?? null,
                $headers['etag'][0] ?? null,
                self::time($headers['last-modified'][0] ?? null),
                $this->chunks($response, $out),
            );
        });
    }

    public function list(string $prefix): iterable
    {
        // Each page is fetched and parsed while the library's generator advances: every step runs inside guard(), the
        // caller's own work between the items does not.
        $objects = self::guard(fn (): \Generator => (static fn (iterable $all): \Generator => yield from $all)(
            $this->s3->listObjectsV2(['Bucket' => $this->bucket, 'Prefix' => $prefix])->getContents(),
        ));
        while (self::guard(static fn (): bool => $objects->valid())) {
            $o = $objects->current();
            yield new ObjectInfo(
                (string) $o->getKey(),
                (int) $o->getSize(),
                (int) $o->getLastModified()?->getTimestamp(),
                (string) $o->getEtag(),
            );
            self::guard(static fn () => $objects->next());
        }
    }

    public function delete(array $keys): void
    {
        foreach (array_chunk($keys, 1000) as $batch) {
            $objects = array_map(static fn (string $key): array => ['Key' => $key], $batch);
            $errors = self::guard(fn () => $this->s3->deleteObjects([
                'Bucket' => $this->bucket,
                'Delete' => ['Objects' => $objects, 'Quiet' => true],
            ])->getErrors());
            foreach ($errors as $error) {
                if ($error->getCode() !== 'NoSuchKey') {
                    throw new StorageError(self::code($error->getCode(), 200));
                }
            }
        }
    }

    public function copy(string $fromBucket, string $fromKey, string $key, int $size, string $contentType, ?string $disposition = null, ?string $ifMatch = null): void
    {
        $input = [
            'Bucket' => $this->bucket,
            'Key' => $key,
            // The library sends the source as it is given: the key is encoded here, its slashes kept.
            'CopySource' => '/' . $fromBucket . '/' . str_replace('%2F', '/', rawurlencode($fromKey)),
            'MetadataDirective' => 'REPLACE',
            'ContentType' => $contentType,
            'CacheControl' => self::CACHE_CONTROL,
        ];
        if ($disposition !== null) {
            $input['ContentDisposition'] = $disposition;
        }
        if ($ifMatch !== null) {
            $input['CopySourceIfMatch'] = $ifMatch;
        }
        // S3 sends nothing until the copy is done: a large one needs a longer wait for its first byte.
        $s3 = $this->client($this->http->withOptions(['timeout' => 60 + intdiv($size, 8_000_000)]));
        self::guard(static function () use ($s3, $input): void {
            try {
                $s3->copyObject($input)->resolve();
            } catch (HttpException $e) {
                if ($e->getResponse()->getStatusCode() === 412) {
                    throw new StorageError('changed', 'The source object changed before it was copied');
                }
                throw $e;
            }
        });
        // CopyObject can answer 200 with an error in its body: only the copy itself tells.
        if ($this->head($key)?->size !== $size) {
            throw new StorageError('copy_failed');
        }
    }

    public function signedGet(string $key, int $ttl): string
    {
        return self::guard(fn (): string => $this->s3->presign(
            new GetObjectRequest(['Bucket' => $this->bucket, 'Key' => $key]),
            new \DateTimeImmutable("+$ttl seconds"),
        ));
    }

    public function signedPut(string $key, int $size, int $ttl): string
    {
        $c = $this->config;
        return SignedUrl::presign(
            'PUT',
            $c->objectUrl($this->bucket, $key),
            ['content-length' => (string) $size, 'content-type' => 'application/octet-stream'],
            $c->region,
            $c->accessKey,
            $c->secretKey,
            $ttl,
            time(),
        );
    }

    private function client(HttpClientInterface $http): S3Client
    {
        $c = $this->config;
        return new S3Client([
            'endpoint' => $c->endpoint,
            'region' => $c->region,
            'accessKeyId' => $c->accessKey,
            'accessKeySecret' => $c->secretKey,
            'pathStyleEndpoint' => $c->pathStyle,
        ], null, $http);
    }

    /**
     * The `on_progress` hook of every request: calls the running put's callback at most once per PROGRESS_EVERY
     * seconds, and only when more bytes went out since its last call (a stalled upload is not progress).
     *
     * @param array<string, mixed> $info
     */
    private function progress(int $dlNow, int $dlSize, array $info): void
    {
        if ($this->onProgress === null) {
            return;
        }
        $uploaded = (int) ($info['size_upload'] ?? 0);
        $now = ($this->clock)();
        if ($uploaded > $this->uploadedAtProgress && $now - $this->lastProgress >= self::PROGRESS_EVERY) {
            $this->lastProgress = $now;
            $this->uploadedAtProgress = $uploaded;
            try {
                ($this->onProgress)();
            } catch (\Throwable $e) {
                // Kept for put() to throw as it is; thrown here too, so the HTTP client aborts the upload.
                $this->progressError ??= $e;
                throw $e;
            }
        }
    }

    /**
     * @param object $owner the library's result: an argument of the generator, so it lives as long as the body is read
     * @return \Generator<string>
     */
    private function chunks(ResponseInterface $response, object $owner): \Generator
    {
        try {
            foreach ($this->http->stream($response) as $chunk) {
                $content = $chunk->getContent();
                if ($content !== '') {
                    yield $content;
                }
            }
        } catch (TransportExceptionInterface) {
            throw new StorageError('network');
        }
    }

    /** A get answered with 304, 412 or 416 is an answer, not an error. */
    private static function notFetched(HttpException $e): Fetched
    {
        $status = $e->getResponse()->getStatusCode();
        if ($status === 304) {
            $headers = $e->getResponse()->getHeaders(false);
            return new Fetched(304, etag: $headers['etag'][0] ?? null, modified: self::time($headers['last-modified'][0] ?? null));
        }
        if ($status === 412 || $status === 416) {
            return new Fetched($status);
        }
        throw self::storageError($e);
    }

    /**
     * @template T
     * @param \Closure(): T $call
     * @return T
     */
    private static function guard(\Closure $call): mixed
    {
        // SimpleXML reports an unreadable answer as warnings (which would echo the answer) before it throws.
        $internal = libxml_use_internal_errors(true);
        try {
            return $call();
        } catch (StorageError $e) {
            throw $e;
        } catch (HttpException | TransportExceptionInterface $e) {
            throw self::storageError($e);
        } catch (AwsException | \Exception) {
            // The library's other errors (UnparsableResponse, InvalidArgument, ...) and SimpleXML's plain \Exception
            throw new StorageError('invalid_response');
        } finally {
            if (!$internal) {
                libxml_clear_errors();   // the caller collected none: ours are dropped
            }
            libxml_use_internal_errors($internal);
        }
    }

    private static function storageError(HttpException|TransportExceptionInterface $e): StorageError
    {
        if (!$e instanceof HttpException) {
            return new StorageError('network');
        }
        return new StorageError(self::code($e->getAwsCode(), $e->getResponse()->getStatusCode()));
    }

    /** The S3 code when it is a plain word, otherwise `http_<status>`: nothing else of the answer reaches a message. */
    private static function code(?string $awsCode, int $status): string
    {
        return $awsCode !== null && preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $awsCode) === 1 ? $awsCode : "http_$status";
    }

    private static function time(?string $httpDate): ?int
    {
        if ($httpDate === null) {
            return null;
        }
        $t = strtotime($httpDate);
        return $t === false ? null : $t;
    }
}
