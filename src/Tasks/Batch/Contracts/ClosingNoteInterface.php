<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

/** A processor that adds a sentence to the run's closing line, asked after the last batch. */
interface ClosingNoteInterface
{
    /** The sentence, or '' where there is none. */
    public function closingNote(): string;
}
