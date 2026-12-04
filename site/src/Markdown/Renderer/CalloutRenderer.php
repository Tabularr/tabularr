<?php

declare(strict_types=1);

namespace Site\Markdown\Renderer;

use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use Site\Markdown\Node\Callout;
use Site\Markdown\Ports\BlockMarkup;

/**
 * Renders a note and a caution through the copy's own callout markup.
 */
final readonly class CalloutRenderer implements NodeRendererInterface
{
    public function __construct(
        private BlockMarkup $markup,
    ) {}

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        Callout::assertInstanceOf($node);
        assert($node instanceof Callout);

        return $this->markup->callout($node->kind, $childRenderer->renderNodes($node->children()));
    }
}
