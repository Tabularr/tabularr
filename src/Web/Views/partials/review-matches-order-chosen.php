<?php

declare(strict_types=1);

use App\Core\Utils\DateFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\TitleYear;
use App\MetadataProvider\Models\PersonOrderChoice;
use App\Web\Config\Icon;
use App\Web\Presenters\EpisodeOrderPanel;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\RowMenu;
use App\Web\Presenters\Spinner;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ViewEscape;

/**
 * The rows of Set in Tabularr under Episode Matching: each series whose episode order a person set
 * in Tabularr, the newest first, with the order and when it was set, and while Tabularr fetches
 * the series' episodes in the order, a spinner that draws the page again when a task ends, or why
 * the fetch failed. Undo hands the series back to
 * the order Tabularr chooses itself, and the page is drawn again in place once it answers, so the
 * row leaves and the later rows move up.
 *
 * @var list<array{choice: PersonOrderChoice, provider: string, poster: string}> $chosen
 * @var DateFormatter|null $dateFormatter
 */
$dates = isset($dateFormatter) && $dateFormatter instanceof DateFormatter ? $dateFormatter : new DateFormatter();
?>
<div class="pm-list">
    <?php foreach ($chosen as $line): ?>
        <?php
        $choice = $line['choice'];
        $name = TitleYear::name($choice->title, $choice->year);
        $vals = Json::encodeValue(['service' => $choice->service, 'order' => EpisodeOrderPanel::AUTOMATIC, 'from' => 'review', 'refill' => '1']) ?? '{}';
        ?>
        <article class="card card--sm pm-row pm-row--matched" data-match-target data-match-title="<?= (int) $choice->titleId ?>">
            <header class="pm-row-head"<?= RowMenu::row('review-title', $name) ?><?= RowMenu::paths([['path' => $choice->titlePath, 'folder' => true]]) ?>>
                <span class="media-panel-poster<?= $line['poster'] === '' ? ' media-panel-poster--empty' : '' ?> pm-poster">
                    <?php if ($line['poster'] !== ''): ?>
                        <img src="<?= ViewEscape::escape($line['poster']) ?>" alt="" loading="lazy" width="60" height="90" data-action-error="detail-panel.poster-fallback">
                    <?php else: ?>
                        <?= Icon::Title->html() ?>
                    <?php endif; ?>
                </span>
                <div class="pm-row-id">
                    <h2 class="pm-row-title"><?= ViewEscape::name($name) ?></h2>
                    <p class="pm-row-folder"><span data-tooltip="The title's folder"><?= ViewEscape::name(PathNormalizer::baseName($choice->titlePath)) ?></span></p>
                    <p class="pm-row-facts pm-decision">
                        <span>You set <span class="pm-chosen__order"><?= ViewEscape::name($line['provider'] . ' ' . $choice->label()) ?></span></span>
                        <span>Set <?= $dates->eventHtml($choice->chosenAt) ?></span>
                        <?php if ($choice->fetchState() === PersonOrderChoice::FETCHING): ?>
                            <span data-order-waiting><?= Spinner::html() ?> Tabularr fetches the episodes of this series in this order</span>
                        <?php elseif ($choice->fetchState() === PersonOrderChoice::FAILED): ?>
                            <?= InlineStatus::html('Tabularr could not fetch the episodes of this series in this order: ' . rtrim($choice->failure, '.') . '.', StatusTone::Error, small: true, tag: 'span') ?>
                        <?php endif; ?>
                    </p>
                </div>
                <div class="pm-row-actions">
                    <button type="button" class="btn btn--sm" data-row-action="undo-set-in-tabularr" hx-post="/ui/title/<?= (int) $choice->titleId ?>/episode-orders/undo-use" hx-vals="<?= ViewEscape::escape($vals) ?>"
                            hx-target="closest [data-match-target]" hx-swap="outerHTML"
                            data-tooltip="Hands this series back to the episode order Tabularr chooses itself">Undo</button>
                </div>
            </header>
        </article>
    <?php endforeach; ?>
</div>
