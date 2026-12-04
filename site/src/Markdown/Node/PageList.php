<?php

declare(strict_types=1);

namespace Site\Markdown\Node;

use League\CommonMark\Node\Block\AbstractBlock;

/**
 * The pages under a page or a group, each with its description and facts.
 *
 * A page places it with the comment `<!-- pages:children -->`, and a page with no comment shows
 * it at its end. GitHub's preview hides the comment. A task's item carries its icon and the
 * labels Run Task shows on its tile, each with its tone and its tooltip.
 *
 * @phpstan-type PageListLabel array{text: string, tone: string, title: string}
 * @phpstan-type PageListItem array{title: string, href: ?string, description: string, icon: string, labels: list<PageListLabel>, facts: list<array{label: string, value: string}>}
 * @phpstan-type PageListGroup array{title: string, note: string, items: list<PageListItem>}
 */
final class PageList extends AbstractBlock
{
    public const string MARKER = '<!-- pages:children -->';

    /**
     * @param string $summary One sentence that counts the pages, or empty.
     * @param list<PageListGroup> $groups Each run of pages under its heading, which may be empty.
     */
    public function __construct(
        public readonly string $summary,
        public readonly array $groups,
    ) {
        parent::__construct();
    }
}
