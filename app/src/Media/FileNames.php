<?php

declare(strict_types=1);

namespace ChatCms\Media;

/**
 * The name an attachment is stored under, from the name the file came with. The name is never trusted: only
 * a-z, 0-9 and '-' survive, and the extension always comes from the type the content was found to be.
 */
final class FileNames
{
    private const int MAX_SLUG = 60;
    private const int MAX_HEADER = 1000;

    /** "C:\x\Price List 2026.xlsx" => "price-list-2026"; "file" when nothing is left. */
    public static function slug(?string $name): string
    {
        $base = (string) preg_replace('#^.*[/\\\\]#s', '', (string) $name);
        $base = (string) preg_replace('/\.[^.]*$/D', '', $base);
        if (class_exists(\Normalizer::class)) {
            $nfd = \Normalizer::normalize($base, \Normalizer::FORM_D);
            $base = is_string($nfd) ? (string) preg_replace('/\p{Mn}+/u', '', $nfd) : $base;
        }
        $slug = (string) preg_replace('/[^a-z0-9]+/', '-', strtolower($base));
        $slug = trim(substr(trim($slug, '-'), 0, self::MAX_SLUG), '-');
        return $slug === '' ? 'file' : $slug;
    }

    /** The X-File-Name header: the name, percent-encoded. Null when it is missing, too long or not UTF-8. */
    public static function fromHeader(string $value): ?string
    {
        if ($value === '' || strlen($value) > self::MAX_HEADER) {
            return null;
        }
        $name = rawurldecode($value);
        return mb_check_encoding($name, 'UTF-8') ? $name : null;
    }

    /** The last segment of a URL's path, decoded; null when the path has none. */
    public static function fromUrl(string $url): ?string
    {
        $segments = array_values(array_filter(explode('/', (string) parse_url($url, PHP_URL_PATH)), static fn (string $s): bool => $s !== ''));
        return $segments === [] ? null : rawurldecode(end($segments));
    }
}
