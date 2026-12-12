<?php

declare(strict_types=1);

namespace ChatCms\Media;

/**
 * The request headers the download routes read, parsed the strict way: a date that is not an exact HTTP-date and a
 * range that is not one `bytes=` range are ignored (the whole file is sent), never guessed at.
 */
final class HttpConditions
{
    private const string DATE = 'D, d M Y H:i:s \G\M\T';

    /** Unix time of an HTTP-date (`Fri, 01 Jan 2100 00:00:00 GMT`), null for anything else ("tomorrow", ISO dates). */
    public static function httpDate(string $value): ?int
    {
        $date = \DateTimeImmutable::createFromFormat(self::DATE, $value, new \DateTimeZone('UTC'));
        // PHP moves a day name that does not match the date to a later day; only an exact round trip is a valid date.
        return $date !== false && \DateTimeImmutable::getLastErrors() === false && $date->format(self::DATE) === $value
            ? $date->getTimestamp()
            : null;
    }

    /**
     * The first and last position of a single `bytes=a-b`, `bytes=a-` or `bytes=-n` range, as written ('' when left
     * out); null for no range, several ranges, another unit or a last position before the first.
     * @return array{string, string}|null
     */
    public static function singleRange(string $header): ?array
    {
        if ($header === '' || preg_match('/^bytes=(\d*)-(\d*)$/D', trim($header), $m) !== 1 || ($m[1] === '' && $m[2] === '')) {
            return null;
        }
        if ($m[1] !== '' && $m[2] !== '' && (int) $m[2] < (int) $m[1]) {
            return null;   // not a valid range: ignored
        }
        return [$m[1], $m[2]];
    }
}
