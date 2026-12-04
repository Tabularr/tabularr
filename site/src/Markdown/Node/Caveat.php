<?php

declare(strict_types=1);

namespace Site\Markdown\Node;

use League\CommonMark\Node\Inline\AbstractInline;

/**
 * A `{warning}`, the icon before the caveat it marks.
 */
final class Caveat extends AbstractInline {}
