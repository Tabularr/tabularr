<?php

declare(strict_types=1);

namespace Site\Markdown\Renderer;

use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use Site\Markdown\Node\Shot;
use Site\Markdown\Ports\ShotFrames;

/**
 * Renders a screenshot as the copy's own figure.
 */
final readonly class ShotRenderer implements NodeRendererInterface
{
    public function __construct(
        private ShotFrames $shots,
    ) {}

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        Shot::assertInstanceOf($node);
        assert($node instanceof Shot);

        return $this->shots->html($node->name, $node->alt, $node->caption, $node->narrow);
    }
}
