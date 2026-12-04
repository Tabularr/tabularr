<?php

declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\ReviewMatchRow;
use App\Web\Presenters\ViewEscape;

/**
 * Mark as Not on a provider, for one title of Title Matching: a decision that the title does not
 * exist on the provider, so Tabularr stops matching it there, which is not Hide, because Hide only
 * takes a title off the list. Its confirmation says what the decision clears and how to undo it,
 * and the state badge of a title so marked keeps the short name, such as Not on TVDB. A Matched
 * view draws it inside Rematch, and every other view beside the title's other buttons.
 *
 * @var ReviewMatchRow $row
 * @var string $vals The row's hx-vals.
 */

$notOnLabel = 'Mark as Not on ' . $row->label;
?>
<button type="button" class="btn btn--sm" data-row-action="not-on-provider" hx-post="/ui/title/<?= (int) $row->titleId ?>/not-on-provider" hx-vals="<?= ViewEscape::escape($vals) ?>"
        hx-target="closest [data-match-target]" hx-swap="outerHTML"
        hx-confirm="<?= ViewEscape::escape('The title\'s ' . $row->label . ' fields and credits are cleared, and ' . $row->label . ' is not searched for it until its folder name changes or you choose Clear Decision.') ?>"
        data-confirm-title="<?= ViewEscape::escape($notOnLabel) ?>" data-confirm-ok="<?= ViewEscape::escape($notOnLabel) ?>" data-confirm-variant="warning">
    <?= Icon::MatchNotOnProvider->html() ?> <?= ViewEscape::escape($notOnLabel) ?>
</button>
