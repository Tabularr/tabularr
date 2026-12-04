<?php

declare(strict_types=1);

namespace Site\Markdown\Node;

use League\CommonMark\Node\Block\AbstractBlock;

/**
 * A part of a page outside the steps: the text before the first `##` heading, or a `##`
 * heading and everything up to the next one.
 */
final class Section extends AbstractBlock {}
