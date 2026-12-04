<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Presenters\ConfirmedMatchDifferences;
use App\Web\Presenters\FirstSourceUndo;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\StatusTone;

/**
 * A row of Metadata Matches after an action, which says what the action did. A failed action
 * keeps the line in its error tone, and a reload of the page lists the title again.
 *
 * After a Confirm, `provider-match-differences.php` lists under the line where the confirmed
 * record and what Tabularr knows of the title disagree, which the match block of a title's
 * Metadata Matches dialog draws too.
 *
 * @param string $notice What the action did.
 * @param bool   $failed Whether it failed.
 * @var int|null $titleId The title the action was about.
 * @var string|null $undo The first source an episode order moved, '' for the default, or null where none moved.
 * @var ConfirmedMatchDifferences|null $differences What the Confirm found, or null after another action.
 */
?>
<article class="card card--sm pm-row" data-match-target>
    <?= InlineStatus::html(Cast::toString($notice ?? ''), ($failed ?? false) === true ? StatusTone::Error : StatusTone::Success, small: true, attributes: ['role' => 'status']) ?>
    <?= FirstSourceUndo::html(Cast::toInt($titleId ?? 0), isset($undo) ? Cast::toString($undo) : null) ?>
    <?php require __DIR__ . '/provider-match-differences.php'; ?>
</article>
