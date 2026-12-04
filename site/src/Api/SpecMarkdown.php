<?php

declare(strict_types=1);

namespace Site\Api;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\MarkdownConverter;
use Site\Markdown\NavigationPaths;
use Site\Markdown\Renderer\InlineCodeRenderer;
use Site\View\SiteBlocks;

/**
 * Renders the Markdown of the API description's texts, such as an operation's description.
 *
 * Raw HTML is escaped and unsafe links are dropped, and each Settings path is held on one line,
 * as on a page.
 */
final class SpecMarkdown
{
    private static ?MarkdownConverter $converter = null;

    public static function html(string $markdown): string
    {
        if (trim($markdown) === '') {
            return '';
        }

        return trim(self::converter()->convert($markdown)->getContent());
    }

    private static function converter(): MarkdownConverter
    {
        if (self::$converter === null) {
            $environment = new Environment([
                'html_input'         => 'escape',
                'allow_unsafe_links' => false,
            ]);
            $environment->addExtension(new CommonMarkCoreExtension());
            $environment->addExtension(new TableExtension());
            $environment->addRenderer(Code::class, new InlineCodeRenderer(new SiteBlocks()), 10);
            $environment->addEventListener(DocumentParsedEvent::class, new NavigationPaths());
            self::$converter = new MarkdownConverter($environment);
        }

        return self::$converter;
    }
}
