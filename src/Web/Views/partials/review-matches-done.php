<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Presenters\ConfirmedMatchDifferences;
use App\Web\Presenters\FirstSourceUndo;
use App\Web\Presenters\ViewEscape;

/**
 * A row of Metadata Matches after an action, which says what the action did. A failed action
 * keeps the line in its error tone, and a reload of the page lists the title again.
 *
 * `provider-match-differences.php` draws the line, which the match block of a title's Metadata
 * Matches dialog draws too. After a Confirm it stands in a box headed by the record confirmed,
 * with where the record and what Tabularr knows of the title disagree.
 *
 * @param string $notice What the action did.
 * @param bool   $failed Whether it failed.
 * @var int|null $titleId The title the action was about.
 * @var string|null $undo The first source an episode order moved, '' for the default, or null where none moved.
 * @var ConfirmedMatchDifferences|null $differences What the Confirm found, or null after another action.
 * @var string|null $cardId The id of the Episode Matching card the line takes the place of. That card is patched
 *     in place, and an answer without its id would be put inside it, as a card in a card.
 */
?>
<article<?php if (isset($cardId)): ?> id="<?= ViewEscape::escape(Cast::toString($cardId)) ?>"<?php endif; ?> class="card card--sm pm-row" data-match-target>
    <?php require __DIR__ . '/provider-match-differences.php'; ?>
    <?= FirstSourceUndo::html(Cast::toInt($titleId ?? 0), isset($undo) ? Cast::toString($undo) : null) ?>
</article>
