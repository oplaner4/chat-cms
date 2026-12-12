<?php

declare(strict_types=1);

namespace ChatCms\Media;

/** The central directory of a ZIP archive is larger than ZipEntries is willing to hold in memory. */
final class ZipDirectoryTooLarge extends \RuntimeException
{
}
