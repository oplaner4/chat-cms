<?php

declare(strict_types=1);

namespace ChatCms\Media;

/**
 * The one list of file types the media library accepts (SVG never). Each needs its own handling in
 * MediaProcessor, so this is code, not configuration. Everything that names the types for people or browsers
 * (the upload page and its script, rejection messages, the agent's reasons) takes them from here.
 */
final class MediaTypes
{
    /** finfo type => [stored extension, other file name extensions, name for people] */
    private const array TYPES = [
        'image/jpeg' => ['jpg', ['jpeg'], 'JPEG'],
        'image/png' => ['png', [], 'PNG'],
        'image/webp' => ['webp', [], 'WebP'],
        'image/gif' => ['gif', [], 'GIF'],
        'application/pdf' => ['pdf', [], 'PDF'],
    ];

    /** @return list<string> */
    public static function mimes(): array
    {
        return array_keys(self::TYPES);
    }

    /** The extension a file of this type is stored with, or null when the type is not accepted. */
    public static function extension(string $mime): ?string
    {
        return self::TYPES[$mime][0] ?? null;
    }

    /**
     * Every file name extension of an accepted type, for a browser that cannot tell a file's type.
     * @return array<string, string> extension => type
     */
    public static function fileExtensions(): array
    {
        $out = [];
        foreach (self::TYPES as $mime => [$ext, $aliases]) {
            foreach ([$ext, ...$aliases] as $e) {
                $out[$e] = $mime;
            }
        }
        return $out;
    }

    /** "a JPEG, PNG, WebP or GIF image, or a PDF"; plural: "JPEG, PNG, WebP or GIF images, or a PDF". */
    public static function describe(bool $plural = false): string
    {
        $images = [];
        $others = [];
        foreach (self::TYPES as $mime => [, , $name]) {
            if (str_starts_with($mime, 'image/')) {
                $images[] = $name;
            } else {
                $others[] = 'a ' . $name;
            }
        }
        $parts = [];
        if ($images !== []) {
            $parts[] = ($plural ? '' : 'a ') . self::orList($images) . ($plural ? ' images' : ' image');
        }
        array_push($parts, ...$others);
        return count($parts) > 1 ? implode(', ', array_slice($parts, 0, -1)) . ', or ' . end($parts) : $parts[0];
    }

    /** @param non-empty-list<string> $names "A, B or C" */
    private static function orList(array $names): string
    {
        $last = array_pop($names);
        return $names === [] ? $last : implode(', ', $names) . ' or ' . $last;
    }
}
