<?php

declare(strict_types=1);

namespace Site\Markdown\Renderer;

use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use Site\Markdown\Node\TabPanel;
use Site\Markdown\Node\Tabs;
use Site\Markdown\Ports\BlockMarkup;

/**
 * Renders tabs through the copy's own markup.
 */
final readonly class TabsRenderer implements NodeRendererInterface
{
    public function __construct(
        private BlockMarkup $markup,
    ) {}

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        if (!$node instanceof Tabs) {
            return '';
        }

        $tabs = [];
        foreach ($node->children() as $panel) {
            if ($panel instanceof TabPanel) {
                $tabs[] = [
                    'slug'     => $panel->slug,
                    'label'    => $panel->label,
                    'bodyHtml' => $childRenderer->renderNodes($panel->children()),
                ];
            }
        }

        return $this->markup->tabs($node->number, $tabs);
    }
}
