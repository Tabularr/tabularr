<?php

declare(strict_types=1);

namespace Site\Markdown\Node;

use League\CommonMark\Node\Block\AbstractBlock;

/**
 * One numbered step: a `##` heading and everything up to the next one.
 */
final class Step extends AbstractBlock
{
    /**
     * @param int $number The step's place in its list, counted from 1.
     */
    public function __construct(
        public readonly int $number,
    ) {
        parent::__construct();
    }
}
