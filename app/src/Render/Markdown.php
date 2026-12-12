<?php

declare(strict_types=1);

namespace ChatCms\Render;

use ChatCms\Media\MediaUrl;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\MarkdownConverter;

final class Markdown
{
    private readonly MarkdownConverter $converter;

    public function __construct(string $linkPrefix = '', MediaUrl $urls = new MediaUrl())
    {
        $env = new Environment([
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 20,
            'max_delimiters_per_line' => 200,
        ]);
        $env->addExtension(new CommonMarkCoreExtension());
        $env->addEventListener(DocumentParsedEvent::class, new MarkdownSanitizer($linkPrefix, $urls));
        $this->converter = new MarkdownConverter($env);
    }

    public function toHtml(string $markdown): string
    {
        return $this->converter->convert($markdown)->getContent();
    }
}
