<?php

declare(strict_types=1);

namespace ChatCms\Media;

/**
 * The entry names of a ZIP archive, read from its central directory, without the zip extension (optional on
 * hosts). Only what TypeSniffer needs to tell Office files from other ZIPs; nothing is extracted. Bytes are read through a ByteSource, only
 * the tail and the directory. Every read is checked against the size, so a damaged or hostile archive gives null, never a warning.
 */
final class ZipEntries
{
    private const string EOCD = "PK\x05\x06";
    private const int EOCD_SIZE = 22;
    private const int MAX_COMMENT = 65535;
    private const int MAX_ENTRIES = 1_048_560;
    private const int MAX_TRAILING = 65536;
    private const int MAX_CANDIDATES = 16;
    /** A directory above this is refused: it is read into memory once (about 700 000 entries fit). */
    public const int MAX_DIRECTORY_BYTES = 33_554_432;

    /**
     * Every entry name. For tests and small archives only: a directory of MAX_DIRECTORY_BYTES can hold about
     * 700 000 entries, whose array would take hundreds of MB. Use readable() or contains() otherwise.
     * @return list<string>|null
     * @throws ZipDirectoryTooLarge
     */
    public static function names(ByteSource $s): ?array
    {
        foreach (self::candidates($s) as [$dir, $count]) {
            $names = [];
            $walk = self::walk($dir, $count);
            foreach ($walk as $e) {
                $names[] = $e['name'];
            }
            if ($walk->getReturn()) {
                return $names;
            }
        }
        return null;
    }

    /**
     * Whether the central directory can be walked to its end, without building the list of names.
     * @throws ZipDirectoryTooLarge
     */
    public static function readable(ByteSource $s): bool
    {
        foreach (self::candidates($s) as [$dir, $count]) {
            $walk = self::walk($dir, $count);
            foreach ($walk as $_) {
            }
            if ($walk->getReturn()) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether an entry of that name exists; null when the directory cannot be walked. Builds no list of names.
     * @throws ZipDirectoryTooLarge
     */
    public static function contains(ByteSource $s, string $name): ?bool
    {
        foreach (self::candidates($s) as [$dir, $count]) {
            $found = false;
            $walk = self::walk($dir, $count);
            foreach ($walk as $e) {
                $found = $found || $e['name'] === $name;
            }
            if ($walk->getReturn()) {
                return $found;
            }
        }
        return null;
    }

    /**
     * One entry's contents, when it is stored or deflated and at most $max bytes; null otherwise. For small
     * metadata parts such as [Content_Types].xml only.
     * @throws ZipDirectoryTooLarge
     */
    public static function read(ByteSource $s, string $name, int $max): ?string
    {
        foreach (self::candidates($s) as [$dir, $count]) {
            $match = null;
            $walk = self::walk($dir, $count);
            foreach ($walk as $e) {
                $match ??= $e['name'] === $name ? $e : null;
            }
            if ($walk->getReturn()) {
                return $match === null ? null : self::extract($s, $match, $max);
            }
        }
        return null;
    }

    /** @param array{name:string, method:int, csize:int, size:int, local:int} $e */
    private static function extract(ByteSource $s, array $e, int $max): ?string
    {
        if ($e['size'] > $max || $e['csize'] > $max || !in_array($e['method'], [0, 8], true)) {
            return null;
        }
        $local = $e['local'];
        $header = $local + 30 > $s->size() ? '' : $s->read($local, 30);
        if (strlen($header) !== 30 || !str_starts_with($header, "PK\x03\x04")) {
            return null;
        }
        /** @var array{n:int, e:int} $h */
        $h = unpack('vn/ve', $header, 26);
        $start = $local + 30 + $h['n'] + $h['e'];
        if ($start + $e['csize'] > $s->size()) {
            return null;
        }
        $data = $s->read($start, $e['csize']);
        $out = $e['method'] === 0 ? $data : @gzinflate($data, $max);
        return is_string($out) && strlen($out) === $e['size'] ? $out : null;
    }

    /**
     * The directory of each plausible end record, last first, read into a string one at a time.
     * @return \Generator<int, array{string, int}>
     * @throws ZipDirectoryTooLarge
     */
    private static function candidates(ByteSource $s): \Generator
    {
        foreach (self::endRecords($s) as $eocd) {
            $dir = self::directory($s, $eocd);
            if ($dir !== null) {
                yield [$s->read($dir['offset'], $dir['size']), $dir['count']];
            }
        }
    }

    /**
     * @return array{count:int, size:int, offset:int}|null where the central directory of the end record at $eocd is
     * @throws ZipDirectoryTooLarge
     */
    private static function directory(ByteSource $s, int $eocd): ?array
    {
        /** @var array{count:int, size:int, offset:int} $end */
        $end = unpack('x10/vcount/Vsize/Voffset', $s->read($eocd, self::EOCD_SIZE));
        if ($end['count'] === 0xFFFF || $end['size'] === 0xFFFFFFFF || $end['offset'] === 0xFFFFFFFF) {
            $end = self::zip64End($s, $eocd);
        }
        if ($end === null || $end['count'] > self::MAX_ENTRIES || $end['offset'] + $end['size'] > $eocd) {
            return null;
        }
        if ($end['size'] > self::MAX_DIRECTORY_BYTES) {
            throw new ZipDirectoryTooLarge('The ZIP directory is larger than ' . self::MAX_DIRECTORY_BYTES . ' bytes');
        }
        return $end;
    }

    /**
     * Where an end record may be, last first: its comment must fit in the file, and up to MAX_TRAILING bytes may
     * follow it (some tools append data; archivers still open such files). A comment may itself contain PK\5\6, so
     * a few candidates are tried, never more than MAX_CANDIDATES: each costs a walk of the directory. The tail is
     * read once and searched in memory; the offsets yielded are file offsets.
     * @return \Generator<int>
     */
    private static function endRecords(ByteSource $s): \Generator
    {
        $len = $s->size();
        $floor = max(0, $len - self::EOCD_SIZE - self::MAX_COMMENT - self::MAX_TRAILING);
        $tail = $s->read($floor, $len - $floor);
        $tries = 0;
        for ($pos = $len - self::EOCD_SIZE; $pos >= $floor && $tries < self::MAX_CANDIDATES; $pos--) {
            $pos = strrpos(substr($tail, 0, $pos - $floor + 4), self::EOCD);
            if ($pos === false) {
                return;
            }
            $pos += $floor;
            if ($pos + self::EOCD_SIZE + unpack('v', $tail, $pos - $floor + 20)[1] <= $len) {
                $tries++;
                yield $pos;
            }
        }
    }

    /** @return array{count:int, size:int, offset:int}|null from the ZIP64 locator right before the end record */
    private static function zip64End(ByteSource $s, int $eocd): ?array
    {
        $locator = $eocd - 20;
        $loc = $locator < 0 ? '' : $s->read($locator, 20);
        if (strlen($loc) !== 20 || !str_starts_with($loc, "PK\x06\x07")) {
            return null;
        }
        $record = unpack('P', $loc, 8)[1];
        if ($record < 0 || $record + 56 > $locator) {
            return null;
        }
        $rec = $s->read($record, 56);
        if (strlen($rec) !== 56 || !str_starts_with($rec, "PK\x06\x06")) {
            return null;
        }
        /** @var array{count:int, size:int, offset:int} $end */
        $end = unpack('Pcount/Psize/Poffset', $rec, 32);
        return $end['count'] < 0 || $end['size'] < 0 || $end['offset'] < 0 ? null : $end;
    }

    /**
     * The entries of a directory held in $dir, one at a time. The return value says whether all $count entries
     * were there: false for a damaged directory (entries yielded before that are not to be trusted).
     * @return \Generator<int, array{name:string, method:int, csize:int, size:int, local:int}, mixed, bool>
     */
    private static function walk(string $dir, int $count): \Generator
    {
        $pos = 0;
        $limit = strlen($dir);
        for ($i = 0; $i < $count; $i++) {
            if ($pos + 46 > $limit || substr($dir, $pos, 4) !== "PK\x01\x02") {
                return false;
            }
            /** @var array{method:int, csize:int, size:int, n:int, e:int, c:int, local:int} $h */
            $h = unpack('x10/vmethod/x8/Vcsize/Vsize/vn/ve/vc/x8/Vlocal', $dir, $pos);
            $next = $pos + 46 + $h['n'] + $h['e'] + $h['c'];
            if ($next > $limit) {
                return false;
            }
            // ZIP64 sizes and offsets (0xFFFFFFFF here) are only listed: read() refuses them.
            yield ['name' => substr($dir, $pos + 46, $h['n']), 'method' => $h['method'], 'csize' => $h['csize'], 'size' => $h['size'], 'local' => $h['local']];
            $pos = $next;
        }
        return true;
    }
}
