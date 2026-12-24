<?php

declare(strict_types=1);

namespace Site\Markdown\Node;

use League\CommonMark\Node\Inline\AbstractInline;

/**
 * A name a heading had before, which an address can still end in.
 */
final class EarlierName extends AbstractInline
{
    public function __construct(
        public readonly string $id,
    ) {
        parent::__construct();
    }
}
