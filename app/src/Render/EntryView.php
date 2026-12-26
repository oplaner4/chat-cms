<?php

declare(strict_types=1);

namespace ChatCms\Render;

use ChatCms\Schema\Kind;
use ChatCms\Schema\TypeDef;

/** An entry as templates see it: its data plus _id, _type and _url. */
final class EntryView
{
    /**
     * _url is the finished link of a page, with the preview prefix, and null for an entry without a page.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function of(TypeDef $type, string $id, array $data, string $prefix): array
    {
        $url = null;
        if ($type->kind === Kind::Page) {
            $slug = (string) $data['slug'];
            $url = Links::withPrefix($slug === '' ? '/' : "/$slug/", $prefix);
        }
        return ['_id' => $id, '_type' => $type->name, '_url' => $url] + $data;
    }
}
