<?php

declare(strict_types=1);

namespace Site\Markdown\Renderer;

use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\Table\TableCell;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use Site\Markdown\CodeSpan;
use Site\Markdown\Ports\BlockMarkup;

/**
 * Renders a code span through the copy's own markup.
 */
final readonly class InlineCodeRenderer implements NodeRendererInterface
{
    public function __construct(
        private BlockMarkup $markup,
    ) {}

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        return CodeSpan::spanHtml($node instanceof Code ? $node->getLiteral() : '', $this->markup, self::isInTable($node));
    }

    private static function isInTable(Node $node): bool
    {
        for ($parent = $node->parent(); $parent !== null; $parent = $parent->parent()) {
            if ($parent instanceof TableCell) {
                return true;
            }
        }

        return false;
    }
}
