<?php

declare(strict_types=1);

namespace Site\Markdown\Renderer;

use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use Site\Markdown\Node\PageList;
use Site\Markdown\Ports\BlockMarkup;

/**
 * Renders the list of the pages under a page through the copy's own markup.
 */
final readonly class PageListRenderer implements NodeRendererInterface
{
    public function __construct(
        private BlockMarkup $markup,
    ) {}

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        if (!$node instanceof PageList) {
            return '';
        }

        $parent = $node->parent();
        $headed = $parent instanceof Node && $parent->firstChild() instanceof Heading;

        return $this->markup->pageList($node->summary, $node->groups, $headed ? 3 : 2);
    }
}
