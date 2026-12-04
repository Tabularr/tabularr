<?php

declare(strict_types=1);

namespace Site\Markdown\Node;

use League\CommonMark\Node\Block\AbstractBlock;

/**
 * A `> [!NOTE]` or `> [!CAUTION]` quote, rendered as a teal note or a gold caution.
 */
final class Callout extends AbstractBlock
{
    /** The alert kinds a page may use, as GitHub spells them. */
    public const array KINDS = ['NOTE', 'CAUTION'];

    public function __construct(
        public readonly string $kind,
    ) {
        parent::__construct();
    }
}
