<?php

declare(strict_types=1);

namespace App\Library\TitleTags\TagSets;

/**
 * Why {@see TagSetFileReader} refuses a file, as the sentence a person reads. A step of the reader
 * answers one in place of what it reads, and the reader answers it as a failed Result.
 */
final readonly class TagSetProblem
{
    public function __construct(public string $message) {}
}
