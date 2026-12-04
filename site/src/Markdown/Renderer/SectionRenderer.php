<?php

declare(strict_types=1);

namespace Site\Markdown\Renderer;

use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use Site\Markdown\Node\Section;
use Site\Markdown\Node\Step;
use Site\Markdown\Node\StepList;
use Site\Markdown\Ports\BlockMarkup;
use Site\Markdown\Ports\SectionHeading;

/**
 * Renders a page's sections, its step list and each step through the copy's own markup.
 *
 * A section or a step whose first child is its `##` heading hands the heading over apart from
 * the rest, so the markup can draw it as a header of its own.
 */
final readonly class SectionRenderer implements NodeRendererInterface
{
    public function __construct(
        private BlockMarkup $markup,
    ) {}

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        if ($node instanceof StepList) {
            return $this->markup->steps($childRenderer->renderNodes($node->children()));
        }

        $first   = $node->firstChild();
        $heading = $first instanceof Heading && $first->getLevel() === 2 ? $first : null;
        $body    = $childRenderer->renderNodes(array_values(array_filter(
            iterator_to_array($node->children(), false),
            static fn(Node $child): bool => $child !== $heading,
        )));
        $id    = $heading?->data->get('attributes/id', '');
        $parts = $heading === null ? null : new SectionHeading(
            is_string($id) ? $id : '',
            $childRenderer->renderNodes($heading->children()),
            $childRenderer->renderNodes([$heading]),
        );

        if ($node instanceof Step && $parts !== null) {
            return $this->markup->step($node->number, $parts, $body);
        }

        return $this->markup->section($node instanceof Section ? $parts : null, $body);
    }
}
