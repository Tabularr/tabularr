<?php

declare(strict_types=1);

namespace Site\Markdown\Node;

use League\CommonMark\Node\Block\AbstractBlock;

/**
 * A screenshot written as `![alt](shot:name "Caption")`, shown in the reader's theme.
 */
final class Shot extends AbstractBlock
{
    public function __construct(
        public readonly string $name,
        public readonly string $alt,
        public readonly string $caption,
        public readonly bool $narrow,
    ) {
        parent::__construct();
    }
}
