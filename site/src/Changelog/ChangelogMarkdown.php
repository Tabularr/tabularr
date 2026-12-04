<?php

declare(strict_types=1);

namespace Site\Changelog;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\MarkdownConverter;
use Site\Markdown\Renderer\InlineCodeRenderer;
use Site\View\SiteBlocks;

/**
 * Renders the Markdown of a changelog entry, with raw HTML escaped and unsafe links dropped.
 *
 * A link to a file in the repository renders as its text, because the site does not carry
 * the file. A link to a web address stays a link.
 */
final readonly class ChangelogMarkdown
{
    private MarkdownConverter $converter;

    public function __construct()
    {
        $environment = new Environment([
            'html_input'         => 'escape',
            'allow_unsafe_links' => false,
            'max_nesting_level'  => 50,
        ]);
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addRenderer(Code::class, new InlineCodeRenderer(new SiteBlocks()), 10);
        $environment->addEventListener(DocumentParsedEvent::class, self::unlinkRepositoryFiles(...));
        $this->converter = new MarkdownConverter($environment);
    }

    public function block(string $markdown): string
    {
        return trim($this->converter->convert($markdown)->getContent());
    }

    /**
     * Renders one line of text without its paragraph. Text that parses as more than one
     * paragraph is printed escaped instead.
     */
    public function inline(string $markdown): string
    {
        $html = $this->block($markdown);
        if (preg_match('~^<p>((?:(?!</?p>).)*)</p>$~s', $html, $m) === 1) {
            return $m[1];
        }

        return htmlspecialchars($markdown, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    private static function unlinkRepositoryFiles(DocumentParsedEvent $event): void
    {
        $links = [];
        foreach ($event->getDocument()->iterator() as $node) {
            if ($node instanceof Link && preg_match('~^https?://~i', $node->getUrl()) !== 1) {
                $links[] = $node;
            }
        }

        foreach ($links as $link) {
            foreach ($link->children() as $child) {
                $link->insertBefore($child);
            }
            $link->detach();
        }
    }
}
