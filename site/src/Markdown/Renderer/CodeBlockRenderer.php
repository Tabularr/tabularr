<?php

declare(strict_types=1);

namespace Site\Markdown\Renderer;

use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use Site\Markdown\Highlighter;
use Site\Markdown\Ports\BlockMarkup;

/**
 * Renders a code block, highlighted. A fence with `title="…"` passes its title to the markup.
 */
final readonly class CodeBlockRenderer implements NodeRendererInterface
{
    public function __construct(
        private BlockMarkup $markup,
    ) {}

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        $info     = $node instanceof FencedCode ? (string) $node->getInfo() : '';
        $literal  = $node instanceof FencedCode || $node instanceof IndentedCode ? $node->getLiteral() : '';
        $language = strtolower(preg_split('/\s+/', trim($info))[0] ?? '');
        $title    = preg_match('/\btitle="([^"]*)"/', $info, $m) === 1 ? $m[1] : '';

        return $this->markup->code($language, $title, Highlighter::highlight($language, rtrim($literal, "\n")));
    }
}
