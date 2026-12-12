<?php

declare(strict_types=1);

namespace ChatCms\Media\S3;

/**
 * A presigned S3 link (Signature V4 in the query, payload unsigned) that signs the headers it is given besides `host`.
 * The library's own presigned links sign only `host`, so a signed PUT would take a body of any size or type; this one
 * pins both. The secret key only feeds the HMAC: it is never part of the link.
 */
final class SignedUrl
{
    private const string ALGORITHM = 'AWS4-HMAC-SHA256';

    /**
     * @param string $url the object's address without a query; its path unencoded (each segment is encoded here)
     * @param array<string, string> $headers the headers the request must carry, lower-case name => value
     * @return string the link: `$url` with the `X-Amz-*` query, `X-Amz-Signature` last
     */
    public static function presign(
        string $method,
        string $url,
        array $headers,
        string $region,
        #[\SensitiveParameter] string $accessKey,
        #[\SensitiveParameter] string $secretKey,
        int $ttl,
        int $now,
    ): string {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            throw new \InvalidArgumentException('SignedUrl: the URL needs a scheme and a host');
        }
        $path = implode('/', array_map(rawurlencode(...), explode('/', $parts['path'] ?? '/')));
        $headers['host'] = self::host($parts['scheme'], $parts['host'], $parts['port'] ?? null);
        ksort($headers, SORT_STRING);
        $signedHeaders = implode(';', array_keys($headers));

        $date = gmdate('Ymd', $now);
        $scope = "$date/$region/s3/aws4_request";
        $query = http_build_query([
            'X-Amz-Algorithm' => self::ALGORITHM,
            'X-Amz-Credential' => "$accessKey/$scope",
            'X-Amz-Date' => gmdate('Ymd\THis\Z', $now),
            'X-Amz-Expires' => (string) $ttl,
            'X-Amz-SignedHeaders' => $signedHeaders,
        ], '', '&', PHP_QUERY_RFC3986);

        $canonicalHeaders = '';
        foreach ($headers as $name => $value) {
            $canonicalHeaders .= $name . ':' . trim($value) . "\n";
        }
        $canonicalRequest = implode("\n", [$method, $path, $query, $canonicalHeaders, $signedHeaders, 'UNSIGNED-PAYLOAD']);
        $stringToSign = implode("\n", [self::ALGORITHM, gmdate('Ymd\THis\Z', $now), $scope, hash('sha256', $canonicalRequest)]);

        $key = hash_hmac('sha256', $date, 'AWS4' . $secretKey, true);
        foreach ([$region, 's3', 'aws4_request'] as $step) {
            $key = hash_hmac('sha256', $step, $key, true);
        }
        $signature = hash_hmac('sha256', $stringToSign, $key);

        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        return "{$parts['scheme']}://{$parts['host']}$port$path?$query&X-Amz-Signature=$signature";
    }

    /** The `host` header as the client sends it: with the port unless it is the scheme's default. */
    private static function host(string $scheme, string $host, ?int $port): string
    {
        $default = strtolower($scheme) === 'https' ? 443 : 80;
        return $port === null || $port === $default ? $host : "$host:$port";
    }
}
