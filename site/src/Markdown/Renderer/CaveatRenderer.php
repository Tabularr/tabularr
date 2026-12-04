<?php

declare(strict_types=1);

namespace Site\Markdown\Renderer;

use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use Site\Markdown\Node\Caveat;
use Site\Markdown\Ports\BlockMarkup;

/**
 * Renders a `{warning}` as the warning icon.
 */
final readonly class CaveatRenderer implements NodeRendererInterface
{
    public function __construct(
        private BlockMarkup $markup,
    ) {}

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        Caveat::assertInstanceOf($node);

        return $this->markup->caveat();
    }
}
