<?php

declare(strict_types=1);

namespace ChatCms\Media;

/**
 * The entry names of a ZIP archive, read from its central directory, without the zip extension (optional on
 * hosts). Only what TypeSniffer needs to tell Office files from other ZIPs; nothing is extracted. Every read is
 * checked against the bytes, so a damaged or hostile archive gives null, never a warning.
 */
final class ZipEntries
{
    private const string EOCD = "PK\x05\x06";
    private const int EOCD_SIZE = 22;
    private const int MAX_COMMENT = 65535;
    private const int MAX_ENTRIES = 1_048_560;
    private const int MAX_TRAILING = 65536;
    private const int MAX_CANDIDATES = 16;

    /** @return list<string>|null */
    public static function names(string $bytes): ?array
    {
        $entries = self::entries($bytes);
        return $entries === null ? null : array_column($entries, 'name');
    }

    /**
     * One entry's contents, when it is stored or deflated and at most $max bytes; null otherwise. For small
     * metadata parts such as [Content_Types].xml only.
     */
    public static function read(string $bytes, string $name, int $max): ?string
    {
        foreach (self::entries($bytes) ?? [] as $e) {
            if ($e['name'] !== $name) {
                continue;
            }
            if ($e['size'] > $max || $e['csize'] > $max || !in_array($e['method'], [0, 8], true)) {
                return null;
            }
            $local = $e['local'];
            if ($local + 30 > strlen($bytes) || substr($bytes, $local, 4) !== "PK\x03\x04") {
                return null;
            }
            /** @var array{n:int, e:int} $h */
            $h = unpack('vn/ve', $bytes, $local + 26);
            $start = $local + 30 + $h['n'] + $h['e'];
            if ($start + $e['csize'] > strlen($bytes)) {
                return null;
            }
            $data = substr($bytes, $start, $e['csize']);
            $out = $e['method'] === 0 ? $data : @gzinflate($data, $max);
            return is_string($out) && strlen($out) === $e['size'] ? $out : null;
        }
        return null;
    }

    /** @return list<array{name:string, method:int, csize:int, size:int, local:int}>|null */
    private static function entries(string $bytes): ?array
    {
        foreach (self::endRecords($bytes) as $eocd) {
            $entries = self::fromEnd($bytes, $eocd);
            if ($entries !== null) {
                return $entries;
            }
        }
        return null;
    }

    /** @return list<array{name:string, method:int, csize:int, size:int, local:int}>|null */
    private static function fromEnd(string $bytes, int $eocd): ?array
    {
        /** @var array{count:int, size:int, offset:int} $end */
        $end = unpack('x10/vcount/Vsize/Voffset', $bytes, $eocd);
        if ($end['count'] === 0xFFFF || $end['size'] === 0xFFFFFFFF || $end['offset'] === 0xFFFFFFFF) {
            $end = self::zip64End($bytes, $eocd);
            if ($end === null) {
                return null;
            }
        }
        if ($end['count'] > self::MAX_ENTRIES || $end['offset'] + $end['size'] > $eocd) {
            return null;
        }
        return self::walk($bytes, $end['offset'], $end['offset'] + $end['size'], $end['count']);
    }

    /**
     * Where an end record may be, last first: its comment must fit in the file, and up to MAX_TRAILING bytes may
     * follow it (some tools append data; archivers still open such files). A comment may itself contain PK\5\6, so
     * a few candidates are tried, never more than MAX_CANDIDATES: each costs a walk of the directory.
     * @return \Generator<int>
     */
    private static function endRecords(string $bytes): \Generator
    {
        $len = strlen($bytes);
        $floor = max(0, $len - self::EOCD_SIZE - self::MAX_COMMENT - self::MAX_TRAILING);
        $tries = 0;
        for ($pos = $len - self::EOCD_SIZE; $pos >= $floor && $tries < self::MAX_CANDIDATES; $pos--) {
            $pos = strrpos(substr($bytes, $floor, $pos - $floor + 4), self::EOCD);
            if ($pos === false) {
                return;
            }
            $pos += $floor;
            if ($pos + self::EOCD_SIZE + unpack('v', $bytes, $pos + 20)[1] <= $len) {
                $tries++;
                yield $pos;
            }
        }
    }

    /** @return array{count:int, size:int, offset:int}|null from the ZIP64 locator right before the end record */
    private static function zip64End(string $bytes, int $eocd): ?array
    {
        $locator = $eocd - 20;
        if ($locator < 0 || substr($bytes, $locator, 4) !== "PK\x06\x07") {
            return null;
        }
        $record = unpack('P', $bytes, $locator + 8)[1];
        if ($record < 0 || $record + 56 > $locator || substr($bytes, $record, 4) !== "PK\x06\x06") {
            return null;
        }
        /** @var array{count:int, size:int, offset:int} $end */
        $end = unpack('Pcount/Psize/Poffset', $bytes, $record + 32);
        return $end['count'] < 0 || $end['size'] < 0 || $end['offset'] < 0 ? null : $end;
    }

    /** @return list<array{name:string, method:int, csize:int, size:int, local:int}>|null */
    private static function walk(string $bytes, int $pos, int $limit, int $count): ?array
    {
        $names = [];
        for ($i = 0; $i < $count; $i++) {
            if ($pos + 46 > $limit || substr($bytes, $pos, 4) !== "PK\x01\x02") {
                return null;
            }
            /** @var array{method:int, csize:int, size:int, n:int, e:int, c:int, local:int} $h */
            $h = unpack('x10/vmethod/x8/Vcsize/Vsize/vn/ve/vc/x8/Vlocal', $bytes, $pos);
            $next = $pos + 46 + $h['n'] + $h['e'] + $h['c'];
            if ($next > $limit) {
                return null;
            }
            // ZIP64 sizes and offsets (0xFFFFFFFF here) are only listed: read() refuses them.
            $names[] = ['name' => substr($bytes, $pos + 46, $h['n']), 'method' => $h['method'], 'csize' => $h['csize'], 'size' => $h['size'], 'local' => $h['local']];
            $pos = $next;
        }
        return $names;
    }
}
