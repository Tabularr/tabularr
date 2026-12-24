<?php

declare(strict_types=1);

use App\Web\Presenters\OptionName;
use App\Web\Services\StagedOutputNote;

/**
 * The note beside Apply that says what the run leaves in Staged Files and what it writes at once.
 *
 * @var string $stagedNoun What waits, `file` or `video`, from `StagedOutputNote::noun()`, or an
 *     empty string when the run only writes edits at once.
 * @var bool|null $stagedReplaces Whether the run replaces an output waiting in Staged Files, as
 *     one that Open in Edit Subtitles opened does.
 * @var int|null $stagedWaits How many files wait, for a run that also writes some at once.
 * @var int|null $stagedAtOnce How many MKVs are edited where they stand.
 */
?><?= OptionName::marked(StagedOutputNote::text($stagedNoun, $stagedWaits ?? 0, $stagedAtOnce ?? 0, ($stagedReplaces ?? false) === true)) ?>