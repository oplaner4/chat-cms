<?php

declare(strict_types=1);

namespace ChatCms\Render;

use ChatCms\Media\MediaUrl;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;

/**
 * Rewrites a parsed Markdown tree so that only safe nodes remain. Internal to Markdown.
 *
 * @internal
 */
final class MarkdownSanitizer
{
    public function __construct(private readonly string $linkPrefix = '', private readonly MediaUrl $urls = new MediaUrl())
    {
    }

    public function __invoke(DocumentParsedEvent $event): void
    {
        $nodes = [];
        foreach ($event->getDocument()->iterator() as $node) {
            $nodes[] = $node;
        }
        foreach ($nodes as $node) {
            match (true) {
                $node instanceof Image => $node->replaceWith(new Text(self::plainText($node))),
                $node instanceof Link => $this->link($node),
                $node instanceof Heading => $node->setLevel($node->getLevel() === 1 ? 2 : min($node->getLevel(), 3)),
                $node instanceof HtmlBlock => $node->replaceWith(self::paragraph($node->getLiteral())),
                $node instanceof HtmlInline => $node->replaceWith(new Text($node->getLiteral())),
                $node instanceof FencedCode, $node instanceof IndentedCode
                    => $node->replaceWith(self::paragraph(rtrim($node->getLiteral(), "\n"))),
                $node instanceof BlockQuote => $this->unwrap($node),
                default => null,
            };
        }
    }

    private function link(Link $link): void
    {
        $url = $link->getUrl();
        if (!Links::isAllowed($url)) {
            $this->unwrap($link);
            return;
        }
        $link->setUrl(Links::forSite($url, $this->linkPrefix, $this->urls));
        $link->setTitle(null);
        $link->data->set('attributes/href', $link->getUrl()); // fixes attribute order: href before rel
        if (preg_match('#^https?:#i', $url) === 1) {
            $link->data->set('attributes/rel', 'noopener noreferrer');
        }
    }

    /** Replace a container by its children (block quote -> its paragraphs, bad link -> its text). */
    private function unwrap(Node $node): void
    {
        foreach ($node->children() as $child) {
            $node->insertBefore($child);
        }
        $node->detach();
    }

    private static function paragraph(string $text): Paragraph
    {
        $p = new Paragraph();
        $p->appendChild(new Text(rtrim($text, "\n")));
        return $p;
    }

    private static function plainText(Node $node): string
    {
        $out = '';
        foreach ($node->children() as $child) {
            if ($child instanceof Newline) {
                $out .= ' ';
            } elseif ($child instanceof Text) {
                $out .= $child->getLiteral();
            } else {
                $out .= self::plainText($child);
            }
        }
        return $out;
    }
}
