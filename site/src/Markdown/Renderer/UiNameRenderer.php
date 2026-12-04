<?php

declare(strict_types=1);

namespace Site\Markdown\Renderer;

use League\CommonMark\Extension\CommonMark\Node\Inline\Emphasis;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use Site\Content\UiNameKind;
use Site\Markdown\Ports\BlockMarkup;

/**
 * Renders `*Run Task*` as a UI name in semibold, drawn as the kind of control `PageProcessor`
 * found it names. Emphasis written with `_` stays `<em>`.
 */
final readonly class UiNameRenderer implements NodeRendererInterface
{
    /** The data key of the kind of control a `*UI Name*` names, set by `PageProcessor`. */
    public const string KIND = 'site_ui_kind';

    /** The data key of the glyph of a button the app draws as an icon alone, set by `PageProcessor`. */
    public const string GLYPH = 'site_ui_glyph';

    public function __construct(
        private BlockMarkup $markup,
    ) {}

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        Emphasis::assertInstanceOf($node);
        assert($node instanceof Emphasis);

        $children = $childRenderer->renderNodes($node->children());

        if ($node->getOpeningDelimiter() !== '*') {
            return '<em>' . $children . '</em>';
        }
        $kind  = $node->data->get(self::KIND, null);
        $glyph = $node->data->get(self::GLYPH, null);

        return $this->markup->uiName($children, $kind instanceof UiNameKind ? $kind : UiNameKind::Plain, is_string($glyph) ? $glyph : null);
    }
}
