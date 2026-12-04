<?php

declare(strict_types=1);

namespace Site\Markdown\Renderer;

use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use Site\Markdown\Ports\BlockMarkup;

/**
 * Renders a table through the copy's own markup. Its rows and cells keep CommonMark's own, and
 * each head cell says that it heads its column, which a screen reader reads with the cells.
 */
final readonly class TableRenderer implements NodeRendererInterface
{
    public function __construct(
        private BlockMarkup $markup,
    ) {}

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        $separator = $childRenderer->getInnerSeparator();
        $sections  = preg_replace('/<th(?=[\s>])/', '<th scope="col"', trim($childRenderer->renderNodes($node->children())));

        return $this->markup->table($separator . $sections . $separator);
    }
}
