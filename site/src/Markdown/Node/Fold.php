<?php

declare(strict_types=1);

namespace Site\Markdown\Node;

use League\CommonMark\Node\Block\AbstractBlock;

/**
 * An explanation a reader opens by clicking its label, such as "What is a service?".
 *
 * A page writes `<!-- fold What is a service? -->`, the blocks, then `<!-- /fold -->`. GitHub's
 * preview hides the comments, so it shows the blocks without their label.
 */
final class Fold extends AbstractBlock
{
    /**
     * @param string $id The fold's anchor, which the website's search links to.
     * @param string $label The label as written, where backticks mark a code span.
     */
    public function __construct(
        public readonly string $id,
        public readonly string $label,
    ) {
        parent::__construct();
    }
}
