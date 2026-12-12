<?php

declare(strict_types=1);

namespace ChatCms\Media;

/** Where a media folder is kept: reachable by URL (public) or only through the app (private, listed downloads). */
enum MediaTier: string
{
    case Public = 'public';
    case Private = 'private';
}
