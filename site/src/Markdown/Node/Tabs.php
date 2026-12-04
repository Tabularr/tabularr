<?php

declare(strict_types=1);

namespace Site\Markdown\Node;

use League\CommonMark\Node\Block\AbstractBlock;

/**
 * Tabs that show one of several versions of the same step, such as one for each system.
 *
 * A page writes `<!-- tabs -->`, then `<!-- tab Linux -->` before each version's blocks, then
 * `<!-- /tabs -->`. GitHub's preview hides the comments, so it shows every version.
 */
final class Tabs extends AbstractBlock
{
    /**
     * @param int $number The block's place on its page, which keeps its ids apart from another's.
     */
    public function __construct(
        public readonly int $number,
    ) {
        parent::__construct();
    }
}
