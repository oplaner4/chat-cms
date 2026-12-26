<?php

declare(strict_types=1);

namespace ChatCms\Auth;

use ChatCms\Error\FetchRefused;

/**
 * GETs a URL an attacker may control without letting it reach anything private (SSRF guard).
 *
 * Every hop is parsed strictly, rebuilt from the checked parts, resolved once, refused when
 * any resolved address is not public, and then connected to the checked address only
 * (CURLOPT_RESOLVE pin). Redirects are followed by hand, at most three, each re-validated.
 */
final class SafeFetcher
{
    private const int MAX_REDIRECTS = 3;

    private readonly \Closure $resolver;
    private readonly \Closure $transport;

    /**
     * @param ?\Closure $resolver  (string $host): list<string> IP addresses; default DNS A + AAAA
     * @param ?\Closure $transport (string $url, string $pinnedIp, int $port, array{host: string, max_bytes: int,
     *                             timeout_ms: int, allow_http: bool, sink: ?resource} $options): FetchResult, may
     *                             throw FetchRefused; default curl. With a sink it writes the final response's body
     *                             there (never a redirect's) and returns an empty body. A seam for tests.
     */
    public function __construct(?\Closure $resolver = null, ?\Closure $transport = null)
    {
        $this->resolver = $resolver ?? static fn (string $host): array => self::dnsResolve($host);
        $this->transport = $transport ?? CurlTransport::get(...);
    }

    /**
     * @param int $maxRedirects redirects to follow (default 3); a redirect beyond that (with 0: any
     *                          3xx with a Location) is refused with FetchRefused('too many redirects')
     * @param resource|null $sink a writable stream: the final response's body goes there (counted against $maxBytes)
     *                            and the result's body is ''
     * @throws FetchRefused
     */
    public function get(string $url, int $maxBytes, int $timeoutSeconds, bool $allowHttp = false, int $maxRedirects = self::MAX_REDIRECTS, $sink = null): FetchResult
    {
        if ($maxBytes < 1 || $timeoutSeconds < 1 || $maxRedirects < 0) {
            throw new \InvalidArgumentException('maxBytes and timeoutSeconds must be positive, maxRedirects not negative');
        }
        $deadline = hrtime(true) + $timeoutSeconds * 1_000_000_000;

        for ($redirects = 0; ; $redirects++) {
            $target = $this->validate($url, $allowHttp);
            $remainingMs = intdiv($deadline - hrtime(true), 1_000_000);
            if ($remainingMs <= 0) {
                throw new FetchRefused('timed out');
            }
            $start = $sink !== null ? (int) ftell($sink) : 0;
            $result = ($this->transport)($target['url'], $target['ip'], $target['port'], [
                'host' => $target['host'],
                'max_bytes' => $maxBytes,
                'timeout_ms' => $remainingMs,
                'allow_http' => $allowHttp,
                'sink' => $sink,
            ]);
            if (strlen($result->body) > $maxBytes || ($sink !== null && (int) ftell($sink) - $start > $maxBytes)) {
                throw new FetchRefused(FetchRefused::TOO_LARGE);
            }
            $location = trim($result->headers['location'] ?? '');
            if (!CurlTransport::isRedirect($result->status, $location)) {
                return $sink !== null && $result->body !== '' ? self::toSink($result, $sink) : $result;
            }
            if ($redirects >= $maxRedirects) {
                throw new FetchRefused('too many redirects');
            }
            $url = UrlReference::resolve($target['url'], $location);
        }
    }

    /**
     * @param resource $sink
     * @throws \RuntimeException when the sink cannot be written
     */
    private static function toSink(FetchResult $r, $sink): FetchResult
    {
        if (@fwrite($sink, $r->body) !== strlen($r->body)) {
            throw new \RuntimeException('Could not write the download to disk');
        }
        return new FetchResult($r->status, $r->headers, '');
    }

    public static function isPublicAddress(string $ip): bool
    {
        return PublicAddress::isPublic($ip);
    }

    /**
     * The checks run in this order; the first one that fails gives the reason.
     *
     * @return array{url: string, host: string, port: int, ip: string}
     * @throws FetchRefused
     */
    private function validate(string $url, bool $allowHttp): array
    {
        $p = self::parse($url);
        $scheme = self::scheme($p, $allowHttp);
        if (isset($p['user']) || isset($p['pass'])) {
            throw new FetchRefused('credentials');
        }
        [$host, $port] = self::hostAndPort($p, $scheme);
        $ips = $this->addresses($host);
        $pinned = self::pin($ips);

        $path = ($p['path'] ?? '') === '' ? '/' : $p['path'];
        $rebuilt = $scheme . '://' . $host . (isset($p['port']) ? ':' . $port : '') . $path
            . (isset($p['query']) ? '?' . $p['query'] : '');

        return ['url' => $rebuilt, 'host' => $host, 'port' => $port, 'ip' => $pinned];
    }

    /**
     * @return array<string, int|string> parse_url() parts, always with a scheme
     * @throws FetchRefused
     */
    private static function parse(string $url): array
    {
        // Printable ASCII only, no backslash: keeps parse_url and curl agreeing on the host.
        if ($url === '' || preg_match('/[^\x21-\x7e]|\\\\/', $url) === 1) {
            throw new FetchRefused('invalid url');
        }
        $p = parse_url($url);
        if ($p === false || !isset($p['scheme'])) {
            throw new FetchRefused('invalid url');
        }
        return $p;
    }

    /**
     * @param array<string, int|string> $p
     * @throws FetchRefused
     */
    private static function scheme(array $p, bool $allowHttp): string
    {
        $scheme = strtolower($p['scheme']);
        if ($scheme !== 'https' && !($scheme === 'http' && $allowHttp)) {
            throw new FetchRefused('only https');
        }
        return $scheme;
    }

    /**
     * @param array<string, int|string> $p
     * @return array{0: string, 1: int}
     * @throws FetchRefused
     */
    private static function hostAndPort(array $p, string $scheme): array
    {
        $host = strtolower($p['host'] ?? '');
        $port = $p['port'] ?? ($scheme === 'https' ? 443 : 80);
        if ($host === '' || $port < 1 || $port > 65535) {
            throw new FetchRefused('invalid url');
        }
        return [$host, $port];
    }

    /**
     * The addresses $host stands for: an IP literal itself, a DNS name resolved once.
     *
     * @return list<string>
     * @throws FetchRefused
     */
    private function addresses(string $host): array
    {
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $literal = substr($host, 1, -1);
            if (filter_var($literal, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                throw new FetchRefused('invalid url');
            }
            return [$literal];
        }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return [$host];
        }
        if (preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $host) === 1) {
            // DNS name whose last label starts with a letter: rules out numeric forms
            // such as 2130706433, 0x7f.1 or 127.1 that curl would treat as an address.
            $ips = array_values(array_filter(($this->resolver)($host), 'is_string'));
            if ($ips === []) {
                throw new FetchRefused('could not resolve host');
            }
            return $ips;
        }
        throw new FetchRefused('invalid url');
    }

    /**
     * Refuses unless every address is public; the address to connect to (IPv4 preferred).
     *
     * @param non-empty-list<string> $ips
     * @throws FetchRefused
     */
    private static function pin(array $ips): string
    {
        foreach ($ips as $ip) {
            if (!self::isPublicAddress($ip)) {
                throw new FetchRefused('private address');
            }
        }
        $v4 = array_values(array_filter($ips, static fn (string $ip): bool => !str_contains($ip, ':')));
        return $v4[0] ?? $ips[0];
    }

    /**
     * DNS A + AAAA records. Hardened hosts may disable dns_get_record (PHP 8 then throws Error, which @ does not
     * silence): gethostbynamel takes over, IPv4 only. With neither, nothing resolves.
     *
     * @param ?\Closure(string): bool $exists function_exists; a seam for tests
     * @return list<string>
     */
    public static function dnsResolve(string $host, ?\Closure $exists = null): array
    {
        $exists ??= static fn (string $f): bool => function_exists($f);
        if (!$exists('dns_get_record')) {
            $v4 = $exists('gethostbynamel') ? @gethostbynamel($host) : false;
            return is_array($v4) ? array_values($v4) : [];
        }
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (!is_array($records)) {
            return [];
        }
        $ips = [];
        foreach ($records as $r) {
            if (isset($r['ip']) && is_string($r['ip'])) {
                $ips[] = $r['ip'];
            } elseif (isset($r['ipv6']) && is_string($r['ipv6'])) {
                $ips[] = $r['ipv6'];
            }
        }
        return $ips;
    }
}
