<?php

declare(strict_types=1);

namespace Site\Markdown;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\Emphasis;
use League\CommonMark\MarkdownConverter;
use Site\Markdown\Ports\BlockMarkup;
use Site\Markdown\Renderer\CodeBlockRenderer;
use Site\Markdown\Renderer\InlineCodeRenderer;
use Site\Markdown\Renderer\UiNameRenderer;
use Site\View\SiteBlocks;

/**
 * Renders a short piece of Markdown held in data rather than in a page, such as an install
 * step in `releases.yaml`, with the page format's UI names and code blocks.
 *
 * Raw HTML is escaped and unsafe links are dropped, as in a page.
 */
final readonly class SnippetRenderer
{
    private MarkdownConverter $converter;

    public function __construct(BlockMarkup $markup = new SiteBlocks())
    {
        $environment = new Environment([
            'html_input'         => 'escape',
            'allow_unsafe_links' => false,
            'max_nesting_level'  => 20,
        ]);
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addRenderer(Emphasis::class, new UiNameRenderer($markup), 10);
        $environment->addRenderer(FencedCode::class, new CodeBlockRenderer($markup), 10);
        $environment->addRenderer(IndentedCode::class, new CodeBlockRenderer($markup), 10);
        $environment->addRenderer(Code::class, new InlineCodeRenderer($markup), 10);

        $this->converter = new MarkdownConverter($environment);
    }

    public function block(string $markdown): string
    {
        return trim($this->converter->convert($markdown)->getContent());
    }

    /**
     * One paragraph without its `<p>`, for text that sits inside an element of its own.
     */
    public function inline(string $markdown): string
    {
        $html = $this->block($markdown);

        return preg_match('~^<p>((?:(?!</?p>).)*)</p>$~s', $html, $m) === 1 ? $m[1] : $html;
    }
}
