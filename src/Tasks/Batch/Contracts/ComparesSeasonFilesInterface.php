<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

use App\Core\ScriptTaskApi;

/**
 * A processor whose work compares the files of one season with each other, so the run gives it
 * batches of one season whatever batch mode it asks for.
 *
 * Such a task takes its batch as the season, as Find Mixed Release Groups takes the release groups
 * of the batch's files as the season's, so a batch of a title or of every file would compare a
 * file with the files of other seasons, and a batch of one file would compare it with none.
 */
#[ScriptTaskApi('A task that compares the files of each season gets batches of one season, whatever batch mode a run asks for.')]
interface ComparesSeasonFilesInterface extends ProcessorInterface {}
