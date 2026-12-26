<?php

declare(strict_types=1);

namespace ChatCms\Schema;

enum Kind: string
{
    case Page = 'page';
    case Singleton = 'singleton';
    case Collection = 'collection';
    case Media = 'media';
}
