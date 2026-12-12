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
    private const array REDIRECT_STATUSES = [301, 302, 303, 307, 308];

    /** IPv4 blocks that are never public. */
    private const array V4_BLOCKED = [
        ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8], ['169.254.0.0', 16],
        ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24], ['192.88.99.0', 24], ['192.168.0.0', 16],
        ['198.18.0.0', 15], ['198.51.100.0', 24], ['203.0.113.0', 24], ['224.0.0.0', 4], ['240.0.0.0', 4],
        ['255.255.255.255', 32],
    ];

    /** IPv6 blocks that are never public (on top of requiring global unicast 2000::/3). */
    private const array V6_BLOCKED = [
        ['::', 128], ['::1', 128], ['100::', 64], ['64:ff9b:1::', 48], ['2001::', 23], ['2001:db8::', 32],
        ['3fff::', 20], ['5f00::', 16], ['fc00::', 7], ['fe80::', 10], ['fec0::', 10], ['ff00::', 8],
    ];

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
        $this->transport = $transport ?? self::curlTransport(...);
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
            if (!self::isRedirect($result->status, $location)) {
                return $sink !== null && $result->body !== '' ? self::toSink($result, $sink) : $result;
            }
            if ($redirects >= $maxRedirects) {
                throw new FetchRefused('too many redirects');
            }
            $url = self::resolveReference($target['url'], $location);
        }
    }

    private static function isRedirect(int $status, string $location): bool
    {
        return in_array($status, self::REDIRECT_STATUSES, true) && $location !== '';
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
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        $bin = inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        if (strlen($bin) === 4) {
            return self::isPublicV4($bin);
        }
        // IPv6 that carries an IPv4 address: judge by the embedded address.
        if (str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff")    // ::ffff:0:0/96 mapped
            || str_starts_with($bin, str_repeat("\0", 12))              // ::/96 compat (incl. :: and ::1)
            || self::inCidr($bin, '64:ff9b::', 96)) {                    // NAT64 well-known prefix
            return self::isPublicV4(substr($bin, 12, 4));
        }
        if (self::inCidr($bin, '2002::', 16) && !self::isPublicV4(substr($bin, 2, 4))) { // 6to4
            return false;
        }
        if (!self::inCidr($bin, '2000::', 3)) {
            return false;
        }
        foreach (self::V6_BLOCKED as [$net, $bits]) {
            if (self::inCidr($bin, $net, $bits)) {
                return false;
            }
        }
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    private static function isPublicV4(string $bin): bool
    {
        foreach (self::V4_BLOCKED as [$net, $bits]) {
            if (self::inCidr($bin, $net, $bits)) {
                return false;
            }
        }
        $ip = (string) inet_ntop($bin);
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    private static function inCidr(string $bin, string $net, int $bits): bool
    {
        $netBin = (string) inet_pton($net);
        if (strlen($bin) !== strlen($netBin)) {
            return false;
        }
        $bytes = intdiv($bits, 8);
        if (substr($bin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xff << (8 - $rest)) & 0xff;
        return (ord($bin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask);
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

    /** RFC 3986 section 5.2 reference resolution against an already validated absolute URL. */
    private static function resolveReference(string $base, string $ref): string
    {
        if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $ref) === 1) {
            return $ref;
        }
        $b = parse_url($base);
        if ($b === false || !isset($b['scheme'], $b['host'])) {
            throw new FetchRefused('invalid url');
        }
        if (str_starts_with($ref, '//')) {
            return $b['scheme'] . ':' . $ref;
        }
        $origin = $b['scheme'] . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
        $ref = explode('#', $ref, 2)[0];
        [$refPath, $refQuery] = array_pad(explode('?', $ref, 2), 2, null);
        $basePath = $b['path'] ?? '/';

        if ($refPath === '') {
            $path = $basePath;
            $query = $refQuery ?? ($b['query'] ?? null);
        } else {
            $merged = str_starts_with($refPath, '/') ? $refPath : substr($basePath, 0, (int) strrpos($basePath, '/') + 1) . $refPath;
            $path = self::removeDotSegments($merged);
            $query = $refQuery;
        }
        return $origin . $path . ($query !== null ? '?' . $query : '');
    }

    private static function removeDotSegments(string $path): string
    {
        $out = [];
        $segments = explode('/', $path);
        $last = count($segments) - 1;
        foreach ($segments as $i => $seg) {
            if ($seg === '.' || $seg === '..') {
                if ($seg === '..' && count($out) > 1) {
                    array_pop($out);
                }
                if ($i === $last) {
                    $out[] = '';
                }
                continue;
            }
            $out[] = $seg;
        }
        $result = implode('/', $out);
        return str_starts_with($result, '/') ? $result : '/' . $result;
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

    /**
     * @param array{host: string, max_bytes: int, timeout_ms: int, allow_http: bool, sink: ?resource} $o
     * @throws FetchRefused
     */
    private static function curlTransport(string $url, string $pinnedIp, int $port, array $o): FetchResult
    {
        $headers = [];
        $body = '';
        $received = 0;
        $tooLarge = false;
        $sinkFailed = false;
        $sink = $o['sink'];
        $max = $o['max_bytes'];
        $protocols = CURLPROTO_HTTPS | ($o['allow_http'] ? CURLPROTO_HTTP : 0);

        $ch = curl_init();
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_HTTPGET => true,
            CURLOPT_PROTOCOLS => $protocols,
            CURLOPT_REDIR_PROTOCOLS => $protocols,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => $o['timeout_ms'],
            CURLOPT_TIMEOUT_MS => $o['timeout_ms'],
            CURLOPT_NOSIGNAL => true,
            CURLOPT_MAXFILESIZE_LARGE => $max,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_USERAGENT => 'chat-cms',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
                if (preg_match('#^HTTP/#i', $line) === 1) {
                    $headers = [];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $headers[strtolower(trim($name))] = trim($value);
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body, &$received, &$tooLarge, &$sinkFailed, &$headers, $sink, $max): int {
                if ($received + strlen($chunk) > $max) {
                    $tooLarge = true;
                    return 0; // aborts the transfer
                }
                $received += strlen($chunk);
                if ($sink === null) {
                    $body .= $chunk;
                    return strlen($chunk);
                }
                // A redirect's body is dropped; only the final response reaches the sink.
                $redirect = self::isRedirect((int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), trim($headers['location'] ?? ''));
                if ($redirect || @fwrite($sink, $chunk) === strlen($chunk)) {
                    return strlen($chunk);
                }
                $sinkFailed = true;
                return 0;
            },
        ];
        $hostIsLiteral = filter_var(trim($o['host'], '[]'), FILTER_VALIDATE_IP) !== false;
        if (!$hostIsLiteral) {
            $options[CURLOPT_RESOLVE] = [$o['host'] . ':' . $port . ':' . (str_contains($pinnedIp, ':') ? "[$pinnedIp]" : $pinnedIp)];
        }
        curl_setopt_array($ch, $options);
        curl_exec($ch);
        $errno = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $connectedTo = (string) curl_getinfo($ch, CURLINFO_PRIMARY_IP);

        self::assertTransferred($sinkFailed, $tooLarge, $errno, $connectedTo, $pinnedIp);
        return new FetchResult($status, $headers, $body);
    }

    /**
     * Turns a failed transfer into its error: a sink that could not write, a body over the limit, a timeout,
     * any other curl error, or a connection to another address than the pinned one.
     *
     * @throws FetchRefused
     */
    private static function assertTransferred(bool $sinkFailed, bool $tooLarge, int $errno, string $connectedTo, string $pinnedIp): void
    {
        if ($sinkFailed) {
            throw new \RuntimeException('Could not write the download to disk');
        }
        if ($tooLarge || $errno === CURLE_FILESIZE_EXCEEDED) {
            throw new FetchRefused(FetchRefused::TOO_LARGE);
        }
        if ($errno === CURLE_OPERATION_TIMEDOUT) {
            throw new FetchRefused('timed out');
        }
        if ($errno !== 0) {
            throw new FetchRefused('connection failed');
        }
        // Defence in depth: the pin must have been used.
        if (@inet_pton($connectedTo) !== @inet_pton($pinnedIp)) {
            throw new FetchRefused('connection failed');
        }
    }
}
