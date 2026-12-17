<?php

declare(strict_types=1);

use App\Web\Presenters\ViewEscape;

/**
 * The sentence beside Apply that says the run's output waits in Staged Files.
 *
 * @var string $stagedNoun What waits, `file` or `video`, from `StagedOutputNote::noun()`.
 */
?>Each new <?= ViewEscape::escape($stagedNoun) ?> waits in <span class="option-name">Staged Files</span>, because <span class="option-name">Finished Output</span> is Always Wait.