<?php

declare(strict_types=1);

namespace Site\Markdown\Node;

use League\CommonMark\Node\Block\AbstractBlock;

/**
 * The numbered steps of a page whose header sets `steps: true`. Each child is a `Step`.
 */
final class StepList extends AbstractBlock {}
