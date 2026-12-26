<?php

declare(strict_types=1);

namespace ChatCms\Auth;

use ChatCms\Error\FetchRefused;

/** The default transport of SafeFetcher: one GET with curl, connected to the pinned address only, no redirect followed. */
final class CurlTransport
{
    private const array REDIRECT_STATUSES = [301, 302, 303, 307, 308];

    public static function isRedirect(int $status, string $location): bool
    {
        return in_array($status, self::REDIRECT_STATUSES, true) && $location !== '';
    }

    /**
     * @param array{host: string, max_bytes: int, timeout_ms: int, allow_http: bool, sink: ?resource} $o
     * @throws FetchRefused
     */
    public static function get(string $url, string $pinnedIp, int $port, array $o): FetchResult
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
