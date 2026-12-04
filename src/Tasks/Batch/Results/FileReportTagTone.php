<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

use App\Core\ScriptTaskApi;

/**
 * What a row of report tags says about the things it names, which sets how they are drawn.
 *
 * `Removed` and `Added` are tracks, tags or files the run took out or put in. `Changed` is
 * one it rewrote, renamed, converted or cleaned. `Kept` is one it looked at and left, under
 * the reason the row's label gives. `Found` is a problem a Check task flagged or the value a
 * Find task matched on. `Fact` is context that is none of these, such as the languages a file
 * holds, and is what a stored row without a tone reads as.
 */
#[ScriptTaskApi('A report tag\'s tone.')]
enum FileReportTagTone: string
{
    case Removed = 'removed';
    case Added = 'added';
    case Changed = 'changed';
    case Kept = 'kept';
    case Found = 'found';
    case Fact = 'fact';
}
