<?php

declare(strict_types=1);

namespace ChatCms\Ops\Health;

use ChatCms\Config;
use ChatCms\Media\FileDownloadController;
use ChatCms\Media\MediaController;
use ChatCms\Render\FixedRoutes;

/**
 * The health checks that need the site to answer over HTTP: it requests itself at base_url (or CHATCMS_PROBE_BASE,
 * for a container that reaches itself on another address; the Host header then stays base_url's). Messages name
 * logical locations (app/, data/), never filesystem paths. With media.storage.driver 's3' the /media/ route is checked
 * instead of the media folder, and with a public media base the newest public media file is fetched from it. With
 * access 'direct' the bucket's privacy (a probe under incoming/, a listed download under files/) and its CORS rules
 * for the upload page are checked too.
 */
final class HttpProbes
{
    private const string SKIPPED = 'skipped: the site does not answer';
    private const string NOT_SERVED = 'the live site is not served from the release; see README';

    private \Closure $http;
    private string $probeBase;
    private ?\Closure $liveId;
    private ?\Closure $privateFile;
    private ?\Closure $publicMedia;
    private ?\Closure $incomingProbe;
    private ?\Closure $listedDownload;

    /**
     * @param ?\Closure(string $method, string $url, array<string,string> $headers): array{status:int, headers:array<string,string>, body:string} $http default curl, 5 s timeout, no redirects, TLS verified
     * @param ?string $probeBase default CHATCMS_PROBE_BASE, else the config's base_url
     * @param ?\Closure(): ?string $liveId the live release id, null when none; without it the answer alone decides
     * @param ?\Closure(): ?string $privateFile the site-relative URL path of one stored private file when data/ is inside the web root, else null
     * @param ?\Closure(): ?array{url: string, mime: string} $publicMedia the absolute URL and content type of the newest public media file, null when none
     * @param ?\Closure(\Closure(string $path): ?int): (?int|string) $incomingProbe writes a probe object under incoming/, calls the check with its path below media.storage.public_url, deletes it; answers the check's result, or the S3 error code when the probe cannot be written
     * @param ?\Closure(): ?string $listedDownload the path of one stored listed download below media.storage.public_url (files/<id>/<name>), null when none
     */
    public function __construct(private Config $c, ?\Closure $http = null, ?string $probeBase = null, ?\Closure $liveId = null, ?\Closure $privateFile = null, ?\Closure $publicMedia = null, ?\Closure $incomingProbe = null, ?\Closure $listedDownload = null)
    {
        $this->liveId = $liveId;
        $this->privateFile = $privateFile;
        $this->publicMedia = $publicMedia;
        $this->incomingProbe = $incomingProbe;
        $this->listedDownload = $listedDownload;
        $this->http = $http ?? self::curl(...);
        $env = getenv('CHATCMS_PROBE_BASE');
        $this->probeBase = rtrim($probeBase ?? (is_string($env) && $env !== '' ? $env : $c->baseUrl), '/');
    }

    /** @return list<CheckResult> */
    public function run(): array
    {
        $ids = $this->ids();
        $reachable = $this->reachable();
        if ($reachable->status === 'fail') {
            return [$reachable, ...array_map(static fn (string $id): CheckResult => new CheckResult($id, 'warn', self::SKIPPED), $ids)];
        }
        $home = $this->fetch('GET', '/');
        $live = $this->livePage($home);
        $checks = [
            'live_page' => static fn (): CheckResult => $live,
            'https' => $this->https(...),
            'private_dirs' => $this->privateDirs(...),
            'media_route' => $this->mediaRoute(...),
            'media_folder' => $this->mediaFolder(...),
            'files_route' => $this->filesRoute(...),
            's3_public' => $this->s3Public(...),
            's3_private' => $this->s3Private(...),
            's3_cors' => $this->s3Cors(...),
            'live_headers' => fn (): CheckResult => $this->liveHeaders($home, $live),
            'authorization_header' => $this->authorizationHeader(...),
            'upstream' => $this->upstream(...),
        ];
        return [$reachable, ...array_map(static fn (string $id): CheckResult => $checks[$id](), $ids)];
    }

    /** @return list<string> the ids after reachable, in the order they run */
    private function ids(): array
    {
        $files = $this->c->media['download_extensions'] !== [];
        $s3 = $this->c->storage?->isS3() === true;
        $public = $this->c->mediaBase() !== '';
        $direct = $this->c->storage?->isDirect() === true;
        return ['live_page', 'https', 'private_dirs', $s3 ? 'media_route' : 'media_folder', ...($files ? ['files_route'] : []), ...($public ? ['s3_public'] : []),
            ...($direct ? ['s3_private', 's3_cors'] : []), 'live_headers', 'authorization_header', 'upstream'];
    }

    private function reachable(): CheckResult
    {
        $fail = new CheckResult('reachable', 'fail', 'the site does not answer at base_url');
        $r = $this->fetch('GET', '/.well-known/oauth-protected-resource');
        if ($r === null || $r['status'] !== 200) {
            return $fail;
        }
        $json = json_decode($r['body'], true);
        if (!is_array($json) || ($json['resource'] ?? null) !== rtrim($this->c->baseUrl, '/') . '/mcp') {
            return $fail;
        }
        return new CheckResult('reachable', 'ok', 'The site answers at base_url');
    }

    /** @param ?array{status:int, headers:array<string,string>, body:string} $home */
    private function livePage(?array $home): CheckResult
    {
        if ($this->liveId !== null && ($this->liveId)() === null) {
            return new CheckResult('live_page', 'warn', 'No release is live yet, so the live site was not checked');
        }
        // The release's own policy: PHP's pages (setup, sign-in, errors) send a different one.
        if ($home === null || $home['status'] !== 200
            || !str_starts_with(strtolower($home['headers']['content-type'] ?? ''), 'text/html')
            || ($home['headers']['content-security-policy'] ?? '') !== FixedRoutes::csp($this->c->siteCspOrigins())) {
            return new CheckResult('live_page', 'fail', self::NOT_SERVED);
        }
        return new CheckResult('live_page', 'ok', 'The home page is served from the live release');
    }

    private function https(): CheckResult
    {
        $parts = parse_url($this->c->baseUrl);
        $host = strtolower($parts['host'] ?? '');
        $local = $host === 'localhost' || str_ends_with($host, '.localhost') || $host === '127.0.0.1' || $host === '[::1]';
        return ($parts['scheme'] ?? '') === 'https' || $local
            ? new CheckResult('https', 'ok', ($parts['scheme'] ?? '') === 'https' ? 'The site uses HTTPS' : 'Plain http on localhost is fine for development')
            : new CheckResult('https', 'warn', 'base_url is plain http; use https for a public site');
    }

    private function privateDirs(): CheckResult
    {
        $open = [];
        $odd = false;
        $paths = ['/app/config.php' => 'app/', '/data/installed' => 'data/', '/data/audit-' . gmdate('Y') . '.log' => 'data/', '/releases/' => 'releases/'];
        $stored = $this->privateFile === null ? null : ($this->privateFile)();
        if ($stored !== null) {
            $paths[$stored] = 'data/';
        }
        foreach ($paths as $path => $dir) {
            // HEAD for the stored download: a served answer must not cost the whole file.
            $r = $this->fetch($path === $stored ? 'HEAD' : 'GET', $path);
            if ($r !== null && $r['status'] >= 200 && $r['status'] < 300) {
                $open[$dir] = true;
            } elseif ($r === null || !in_array($r['status'], [403, 404], true)) {
                $odd = true;
            }
        }
        if ($open !== []) {
            return new CheckResult('private_dirs', 'fail', 'Private folders are served over HTTP (' . implode(', ', array_keys($open)) . '); deny them in the web server, see README');
        }
        return $odd
            ? new CheckResult('private_dirs', 'warn', 'A private folder answered with an unexpected status instead of 403 or 404')
            : new CheckResult('private_dirs', 'ok', 'app/, data/ and releases/ are not served');
    }

    private function mediaFolder(): CheckResult
    {
        $r = $this->fetch('GET', '/media/m_000000000000/probe.txt');
        if ($r === null || $r['status'] >= 500) {
            return new CheckResult('media_folder', 'fail', 'The media folder causes a server error; check its .htaccess, see README');
        }
        return in_array($r['status'], [403, 404], true)
            ? new CheckResult('media_folder', 'ok', 'The media folder answers as expected')
            : new CheckResult('media_folder', 'warn', 'The media folder answered an unknown file with an unexpected status');
    }

    /** With the S3 driver PHP serves /media/: an unknown file is its 404, which carries the route header. */
    private function mediaRoute(): CheckResult
    {
        $r = $this->fetch('GET', '/media/m_000000000000/probe.txt');
        return $r !== null && $r['status'] === 404 && ($r['headers'][strtolower(FileDownloadController::ROUTE_HEADER)] ?? '') === MediaController::ROUTE
            ? new CheckResult('media_route', 'ok', 'The /media/ route reaches PHP')
            : new CheckResult('media_route', 'fail', 'The /media/ route does not reach PHP; add the media rule from the shipped public_html/.htaccess');
    }

    /**
     * The newest public media file at the public base: 200 and its own content type, plus nosniff behind the CDN of
     * access 'server' (a bucket cannot send it). HEAD: the body is not needed.
     */
    private function s3Public(): CheckResult
    {
        $newest = $this->publicMedia === null ? null : ($this->publicMedia)();
        if ($newest === null) {
            return new CheckResult('s3_public', 'ok', 'No public media to check yet');
        }
        $direct = $this->c->storage?->isDirect() === true;
        $url = $newest['url'];
        $wrong = self::wrongPublic($this->fetchUrl('HEAD', $url), $newest['mime'], !$direct);
        $hint = $direct
            ? "check that media.storage.public_url is the bucket's public address, including the prefix, and that media/* is publicly readable"
            : 'check that the CDN at media.storage.public_url uses this site as its origin and passes the response headers on';
        return $wrong === null
            ? new CheckResult('s3_public', 'ok', 'Public media are served from the public media address')
            : new CheckResult('s3_public', 'fail', "The public media file $url $wrong; $hint");
    }

    /**
     * What is wrong with the answer for a public media file, null when nothing.
     *
     * @param ?array{status:int, headers:array<string,string>, body:string} $r
     */
    private static function wrongPublic(?array $r, string $mime, bool $nosniff): ?string
    {
        $type = $r === null ? '' : strtolower(trim(explode(';', $r['headers']['content-type'] ?? '')[0]));
        return match (true) {
            $r === null => 'did not answer',
            $r['status'] !== 200 => "answered {$r['status']} instead of 200",
            $type !== strtolower($mime) => 'sent Content-Type ' . ($type === '' ? 'none' : $type) . " instead of $mime",
            $nosniff && strtolower($r['headers']['x-content-type-options'] ?? '') !== 'nosniff' => 'did not send X-Content-Type-Options: nosniff',
            default => null,
        };
    }

    /**
     * Access 'direct': an upload not checked yet (a probe under incoming/) must not be readable at the public address,
     * and a listed download (under files/) should not be. With a private bucket neither is in the public one, and a
     * probe there, fetched at public_url, would prove nothing. A public address that does not answer proves nothing
     * either.
     */
    private function s3Private(): CheckResult
    {
        if ($this->c->storage?->privateBucket !== null) {
            return new CheckResult('s3_private', 'ok', 'Uploads not checked yet and listed downloads are kept in the private bucket, not at public_url.');
        }
        $base = $this->c->mediaBase();
        try {
            $status = $this->incomingProbe === null ? 'error' : ($this->incomingProbe)(fn (string $path): ?int => $this->fetchUrl('GET', "$base/$path")['status'] ?? null);
        } catch (\Throwable) {
            $status = 'error';
        }
        if (is_string($status) || $status === null) {
            return new CheckResult('s3_private', 'warn', 'Not checked (' . ($status ?? 'the public address did not answer') . ')');
        }
        if ($status === 200) {
            return new CheckResult('s3_private', 'fail', 'Uploads that are not checked yet are publicly readable; set media.storage.private_bucket or limit the public policy to media/*');
        }
        $download = $this->listedDownload === null ? null : ($this->listedDownload)();
        if ($download === null) {
            return new CheckResult('s3_private', 'ok', 'Uploads not checked yet are not publicly readable');
        }
        return ($this->fetchUrl('HEAD', "$base/$download")['status'] ?? null) === 200
            ? new CheckResult('s3_private', 'warn', 'Listed downloads are publicly readable in the bucket; set media.storage.private_bucket or limit the public policy to media/*')
            : new CheckResult('s3_private', 'ok', 'Uploads not checked yet and listed downloads are not publicly readable');
    }

    /** Access 'direct': the bucket's CORS rules let the upload page PUT a file from the site's origin. */
    private function s3Cors(): CheckResult
    {
        $s = $this->c->storage;
        $base = parse_url($this->c->baseUrl);
        $origin = ($base['scheme'] ?? '') . '://' . ($base['host'] ?? '') . (isset($base['port']) ? ':' . $base['port'] : '');
        $r = $s === null ? null : $this->fetchUrl('OPTIONS', $s->objectUrl($s->incomingBucket(), $s->prefix . 'incoming/.cors-probe'), [
            'Origin' => $origin,
            'Access-Control-Request-Method' => 'PUT',
            'Access-Control-Request-Headers' => 'content-type',
        ]);
        $allowed = trim($r['headers']['access-control-allow-origin'] ?? '');
        $methods = array_map(static fn (string $m): string => strtoupper(trim($m)), explode(',', $r['headers']['access-control-allow-methods'] ?? ''));
        return $r !== null && $r['status'] >= 200 && $r['status'] < 300 && in_array($allowed, [$origin, '*'], true) && in_array('PUT', $methods, true)
            ? new CheckResult('s3_cors', 'ok', "The bucket's CORS rules let the upload page send files")
            : new CheckResult('s3_cors', 'fail', "The upload page cannot send files to the bucket: its CORS rules do not allow PUT from $origin; see \"CORS\" in docs/media.md");
    }

    private function filesRoute(): CheckResult
    {
        $r = $this->fetch('GET', '/_files/m_000000000000/probe.bin');
        return $r !== null && $r['status'] === 404 && ($r['headers'][strtolower(FileDownloadController::ROUTE_HEADER)] ?? '') === 'files'
            ? new CheckResult('files_route', 'ok', 'The /_files/ route reaches PHP')
            : new CheckResult('files_route', 'fail', 'The /_files/ route does not reach PHP; add the _files rule from the shipped public_html/.htaccess');
    }

    /** @param ?array{status:int, headers:array<string,string>, body:string} $home */
    private function liveHeaders(?array $home, CheckResult $live): CheckResult
    {
        if ($live->status !== 'ok') {
            return new CheckResult('live_headers', 'warn', 'not checked: the live site is not served');
        }
        $need = ['content-security-policy' => 'Content-Security-Policy', 'x-content-type-options' => 'X-Content-Type-Options', 'x-frame-options' => 'X-Frame-Options'];
        if (str_starts_with($this->probeBase, 'https://')) {
            $need['strict-transport-security'] = 'Strict-Transport-Security';
        }
        $missing = [];
        foreach ($need as $key => $name) {
            if (($home['headers'][$key] ?? '') === '') {
                $missing[] = $name;
            }
        }
        return $missing === []
            ? new CheckResult('live_headers', 'ok', 'The live site sends its security headers')
            : new CheckResult('live_headers', 'warn', 'The live site is missing headers: ' . implode(', ', $missing));
    }

    private function authorizationHeader(): CheckResult
    {
        $r = $this->fetch('GET', '/_health/auth', ['Authorization' => 'Bearer probe']);
        $json = $r !== null && $r['status'] === 200 ? json_decode($r['body'], true) : null;
        return is_array($json) && ($json['authorization_seen'] ?? false) === true
            ? new CheckResult('authorization_header', 'ok', 'The Authorization header reaches PHP')
            : new CheckResult('authorization_header', 'fail', 'the host strips the Authorization header; see README');
    }

    private function upstream(): CheckResult
    {
        $signin = $this->c->signin;
        if ($signin === null) {
            return new CheckResult('upstream', 'ok', 'No sign-in is configured');
        }
        $url = $signin['provider'] === 'oidc' ? ($signin['discovery_url'] ?? '') : 'https://github.com/login/oauth/authorize';
        try {
            $r = ($this->http)('GET', $url, []);
        } catch (\Throwable) {
            $r = null;
        }
        return $r !== null && $r['status'] < 500
            ? new CheckResult('upstream', 'ok', 'The sign-in provider answers')
            : new CheckResult('upstream', 'warn', 'The sign-in provider does not answer from this server');
    }

    /**
     * @param array<string,string> $headers
     * @return ?array{status:int, headers:array<string,string>, body:string} null when the request failed; header names lowercased
     */
    private function fetch(string $method, string $path, array $headers = []): ?array
    {
        // Routes answer 421 unless Host is base_url's: when probing another address, say who we are.
        $base = parse_url($this->c->baseUrl);
        $authority = ($base['host'] ?? '') . (isset($base['port']) ? ':' . $base['port'] : '');
        if (rtrim($this->c->baseUrl, '/') !== $this->probeBase && $authority !== '') {
            $headers['Host'] = $authority;
        }
        return $this->fetchUrl($method, $this->probeBase . $path, $headers);
    }

    /**
     * @param array<string,string> $headers
     * @return ?array{status:int, headers:array<string,string>, body:string} an absolute URL; null when the request failed; header names lowercased
     */
    private function fetchUrl(string $method, string $url, array $headers = []): ?array
    {
        try {
            $r = ($this->http)($method, $url, $headers);
        } catch (\Throwable) {
            return null;
        }
        $r['headers'] = array_change_key_case($r['headers'], CASE_LOWER);
        return $r;
    }

    /** @param array<string,string> $headers @return array{status:int, headers:array<string,string>, body:string} */
    private static function curl(string $method, string $url, array $headers): array
    {
        $out = [];
        $ch = curl_init($url);
        if ($ch === false) {
            throw new \RuntimeException('curl');
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            // A HEAD answer announces a body it never sends: without NOBODY curl waits for it.
            CURLOPT_NOBODY => $method === 'HEAD',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => array_map(static fn (string $k, string $v): string => "$k: $v", array_keys($headers), $headers),
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$out): int {
                if (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $out[strtolower(trim($k))] = trim($v);
                }
                return strlen($line);
            },
        ]);
        $body = curl_exec($ch);
        if ($body === false) {
            $e = curl_error($ch);
            throw new \RuntimeException($e);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return ['status' => $status, 'headers' => $out, 'body' => (string) $body];
    }
}
