<?php

declare(strict_types=1);

use App\MediaServer\EpisodeOrders\EpisodeOrderPlan;
use App\MediaServer\EpisodeOrders\ShownAs;
use App\Web\Presenters\Badge;
use App\Web\Presenters\OrderPreview;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The episodes of a series before and after, a table for each library that holds it. Each column
 * keeps its width from series to series and each cell one line, cut with the whole text on hover,
 * and a row lights under the pointer. A row whose file would mix or move its watch marks if an
 * account had watched it carries `data-set-order-mix`, which the Watch History Mixes filter shows,
 * because the dialog reads no account's history.
 *
 * Will Show gives the episode title of the episode the server shows for each file afterward, its
 * number where no episode title is known, and Not known for a file Tabularr cannot place in the
 * order, which {@see \App\MediaServer\EpisodeOrders\PlannedEpisode::$unlisted} marks.
 *
 * @var OrderPreview $preview
 * @var EpisodeOrderPlan|null $plan
 * @var bool $libraryInToolbar Whether the dialog's toolbar draws the switch between libraries.
 */
$plan = $preview->plan;
$libraryInToolbar = $libraryInToolbar ?? false;
$several = $plan !== null && count($plan->shows) > 1;
?>
<?php if ($several && !$libraryInToolbar): ?>
    <div class="segmented-control segmented-control--sm so-filter" role="group" aria-label="Library">
        <?php foreach ($plan->shows as $index => $show): ?>
            <button type="button" class="segmented-control__item" aria-pressed="<?= $index === 0 ? 'true' : 'false' ?>" data-action="set-episode-order.library" data-set-order-library="<?= ViewEscape::escape($show->remoteId) ?>"><?= ViewEscape::name($show->libraryName) ?> <span class="segmented-control__count"><?= count($preview->episodesOf($show)) ?></span></button>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<?php foreach ($plan->shows ?? [] as $index => $show): ?>
    <?php
    $rows = $preview->episodesOf($show);
    ?>
    <div data-set-order-of="<?= ViewEscape::escape($show->remoteId) ?>"<?= $index === 0 ? '' : ' hidden' ?>>
        <?php if ($rows === []): ?>
            <p class="data-table-caption"><?= ViewEscape::escape($preview->server) ?> lists no episode of this series in this library.</p>
        <?php else: ?>
            <table class="data-table data-table--sm data-table--hover data-table--sticky so-list so-episodes">
                <colgroup><col class="so-episodes__file"><col><col><col><col class="so-episodes__result"></colgroup>
                <thead><tr><th>File</th><th>File Holds</th><th><?= ViewEscape::escape($preview->server) ?> Shows Now</th><th><?= ViewEscape::escape($preview->server) ?> Will Show</th><th>Result</th></tr></thead>
                <tbody>
                <?php foreach ($rows as $episode): ?>
                    <tr data-set-order-change="<?= $episode->changes() ? '1' : '0' ?>" data-set-order-wrong="<?= $episode->result->notRight() ? '1' : '0' ?>" data-set-order-mix="<?= $preview->marksCanMoveOn($episode) ? '1' : '0' ?>">
                        <td class="data-table__mono data-table__fit" data-so-label="File"><?= ViewEscape::escape($episode->now->fileCode()) ?></td>
                        <?php
                        $holds = $episode->held->name ?? '';
                        $nowTitle = $episode->now->shownName();
                        // A file the provider's order lists no episode for on a server that numbers by file may still be shown right, so its episode afterward is not known rather than none.
                        $thenTitle = $episode->unlisted ? OrderPreview::shownText(ShownAs::Unknown) : $episode->then?->shownName() ?? 'Not matched';
                        ?>
                        <td<?= $holds === '' ? '' : ' data-so-label="File Holds"' . ValueTitle::attribute($holds) ?>><?= ViewEscape::escape($holds) ?></td>
                        <td data-so-label="<?= ViewEscape::escape($preview->server) ?> Shows Now"<?= ValueTitle::attribute($nowTitle) ?>><?= ViewEscape::name($nowTitle) ?></td>
                        <td data-so-label="<?= ViewEscape::escape($preview->server) ?> Will Show"<?= ValueTitle::attribute($thenTitle) ?>><?= ViewEscape::name($thenTitle) ?></td>
                        <td data-so-label="Result"><?= Badge::html(OrderPreview::resultText($episode->result), OrderPreview::resultTone($episode->result), small: true) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
<?php endforeach; ?>
