<?php

declare(strict_types=1);

namespace Site\Markdown\Renderer;

use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use Site\Markdown\Node\EarlierName;
use Site\View\Html;

/**
 * Renders an earlier name of a heading as an empty element inside the heading, so a browser that
 * opens an address with that name goes to the heading, on the website and in the app's help alike.
 */
final readonly class EarlierNameRenderer implements NodeRendererInterface
{
    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        EarlierName::assertInstanceOf($node);
        \assert($node instanceof EarlierName);

        return '<span id="' . Html::e($node->id) . '"></span>';
    }
}
