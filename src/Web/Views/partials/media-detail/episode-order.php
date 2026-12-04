<?php
declare(strict_types=1);

use App\Web\Presenters\EpisodeOrderPanel;
use App\Web\Presenters\FirstSourceUndo;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ViewEscape;

/**
 * A series' episode order for each metadata provider that serves its episodes, on the Order tab,
 * fetched on the pane's first open and again once Use picks an order. Choosing an order saves it
 * at once and queues the series' refetch, and the choices come back with a note saying so.
 *
 * The first line says which orders are chosen. A narrow pane shows it over the orders, where it
 * leads to the choices, and a wide one, whose choices stand beside them, hides it. The sentence
 * on what every choice does follows the dropdowns, because it only describes them and the
 * dropdowns are what a person came for.
 *
 * @var int $titleId
 * @var list<EpisodeOrderPanel> $panels
 */

if ($panels === []) {
    return;
}
?>
<div class="media-detail__order-choices" hx-get="/partials/title/<?= (int) $titleId ?>/episode-order" hx-trigger="episodeOrderUsed from:body" hx-target="this" hx-swap="outerHTML">
    <p class="media-detail__order-now"><button type="button" class="btn btn--link" data-action="media-panel.order-choices" data-tooltip="Show the choices"><?= ViewEscape::escape(implode('. ', array_map(static fn(EpisodeOrderPanel $panel): string => $panel->now(), $panels))) ?>.</button></p>
    <div class="media-detail__order-set">
        <div class="media-detail__order-forms">
            <?php foreach ($panels as $panel): ?>
                <?php $fieldId = 'media-detail-episode-order-' . $panel->titleId . '-' . $panel->service; ?>
                <form class="media-detail__episode-order" id="<?= ViewEscape::escape($fieldId) ?>-form"
                      hx-post="/ui/title/<?= (int) $panel->titleId ?>/episode-order" hx-trigger="change"
                      hx-target="closest .media-detail__order-choices" hx-swap="outerHTML" data-episode-order="<?= ViewEscape::escape($panel->service) ?>">
                    <input type="hidden" name="service" value="<?= ViewEscape::escape($panel->service) ?>">
                    <label class="media-detail__episode-order-label" for="<?= ViewEscape::escape($fieldId) ?>-input"><?= ViewEscape::escape($panel->providerLabel) ?> Episode Order</label>
                    <?php if ($panel->automatic() !== ''): ?>
                        <p class="media-detail__episode-order-text"><?= ViewEscape::escape($panel->automatic()) ?></p>
                    <?php endif; ?>
                    <div class="media-detail__episode-order-field" id="<?= ViewEscape::escape($fieldId) ?>" data-combo="<?= ViewEscape::jsonAttribute($panel->combobox()) ?>"></div>
                    <p class="media-detail__episode-order-text" id="<?= ViewEscape::escape($fieldId) ?>-status"><?= ViewEscape::escape(implode(' ', $panel->status)) ?></p>
                    <?php if ($panel->notice !== ''): ?>
                        <?= InlineStatus::html($panel->notice, $panel->noticeIsError ? StatusTone::Error : StatusTone::Success, small: true, attributes: ['role' => 'status']) ?>
                        <?= FirstSourceUndo::html($panel->titleId, $panel->undo) ?>
                    <?php endif; ?>
                </form>
            <?php endforeach; ?>
        </div>
        <p class="media-detail__episode-order-text"><?= ViewEscape::escape(EpisodeOrderPanel::DESCRIPTION) ?></p>
    </div>
</div>
