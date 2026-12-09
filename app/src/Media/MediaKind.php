<?php

declare(strict_types=1);

namespace ChatCms\Media;

/**
 * How a type is served. Inline types are shown in the site's pages, so MediaProcessor makes each one safe to show;
 * attachments are never shown: stored as they came and always served as a download (Content-Disposition).
 */
enum MediaKind: string
{
    case Inline = 'inline';
    case Attachment = 'attachment';
}
