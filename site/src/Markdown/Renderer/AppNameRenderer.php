<?php

declare(strict_types=1);

namespace Site\Markdown\Renderer;

use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use Site\Markdown\Node\AppName;
use Site\Markdown\Ports\BlockMarkup;

/**
 * Renders a reference as the UI name it resolves to, in the same semibold as `*Run Task*`,
 * with the icon `PageProcessor` gave it.
 */
final readonly class AppNameRenderer implements NodeRendererInterface
{
    public function __construct(
        private BlockMarkup $markup,
    ) {}

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        AppName::assertInstanceOf($node);
        assert($node instanceof AppName);

        $glyph = $node->data->get(AppName::GLYPH, null);

        return $this->markup->reference($node->getLiteral(), $node->href, is_string($glyph) ? $glyph : null);
    }
}
