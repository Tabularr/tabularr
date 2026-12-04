<?php

declare(strict_types=1);

namespace Site\Markdown\Renderer;

use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\Xml;
use Site\Markdown\CodeSpan;
use Site\Markdown\Node\Fold;
use Site\Markdown\Ports\BlockMarkup;

/**
 * Renders a fold through the copy's own markup, with its label's backticks as code spans.
 */
final readonly class FoldRenderer implements NodeRendererInterface
{
    public function __construct(
        private BlockMarkup $markup,
    ) {}

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        if (!$node instanceof Fold) {
            return '';
        }

        $label = '';
        foreach (explode('`', $node->label) as $index => $part) {
            $label .= $index % 2 === 1 ? CodeSpan::spanHtml($part, $this->markup) : Xml::escape($part);
        }

        return $this->markup->fold($node->id, $label, $childRenderer->renderNodes($node->children()));
    }
}
