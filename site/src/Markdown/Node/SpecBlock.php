<?php

declare(strict_types=1);

namespace Site\Markdown\Node;

use League\CommonMark\Node\Block\AbstractBlock;

/**
 * A list the API description holds, placed on a page by the comment `<!-- api:NAME -->`.
 *
 * GitHub's preview hides the comment, so the page reads as its written text there.
 */
final class SpecBlock extends AbstractBlock
{
    /** The lists a page may place, each with what it shows. */
    public const array NAMES = [
        'description'    => 'The overview of the API description',
        'errors'         => 'Every error code with its status and meaning',
        'error-examples' => 'An example of every shared refusal',
        'scopes'         => 'Every scope with the operations that need it',
        'envelope'       => 'The fields every notification carries',
        'notifications'  => 'Every notification type with its data fields and example',
    ];

    public function __construct(
        public readonly string $name,
    ) {
        parent::__construct();
    }
}
