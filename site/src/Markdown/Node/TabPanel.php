<?php

declare(strict_types=1);

namespace Site\Markdown\Node;

use League\CommonMark\Node\Block\AbstractBlock;

/**
 * One version inside `Tabs`, holding the blocks written after its `<!-- tab Label -->`.
 */
final class TabPanel extends AbstractBlock
{
    /**
     * @param string $slug The label as an id, which every block on a page with the same labels shares.
     */
    public function __construct(
        public readonly string $label,
        public readonly string $slug,
    ) {
        parent::__construct();
    }
}
