<?php

declare(strict_types=1);

use App\Web\Presenters\ViewEscape;

/**
 * The sentence beside Apply that says the run's output waits in Staged Files.
 *
 * @var string $stagedNoun What waits, `file` or `video`, from `StagedOutputNote::noun()`.
 * @var bool|null $stagedReplaces Whether the run replaces an output waiting in Staged Files, as
 *     one that Open in Edit Subtitles opened does.
 */
?><?php if (($stagedReplaces ?? false) === true): ?>The new <?= ViewEscape::escape($stagedNoun) ?> takes the place of the output waiting in <span class="option-name">Staged Files</span>.<?php else: ?>Each new <?= ViewEscape::escape($stagedNoun) ?> waits in <span class="option-name">Staged Files</span>, because <span class="option-name">Finished Output</span> is <span class="option-name">Always Wait</span>.<?php endif;
