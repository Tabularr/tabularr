<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

use App\Core\ScriptTaskApi;

/** A processor that adds a sentence to the run's closing line, asked after the last batch. */
#[ScriptTaskApi('A task ends its run\'s closing line with a sentence of its own, such as what it could not check.')]
interface ClosingNoteInterface
{
    /** The sentence, or '' where there is none. */
    public function closingNote(): string;
}
