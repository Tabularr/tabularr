<?php

declare(strict_types=1);

use App\MediaServer\EpisodeOrders\EpisodeOrderPlan;
use App\MediaServer\EpisodeOrders\OrderResult;
use App\MediaServer\EpisodeOrders\PlannedEpisode;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\OrderPreview;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The episodes of a series before and after, a table for each library that holds it. Each column
 * keeps its width from series to series and each cell one line, cut with the whole text on hover,
 * and a row lights under the pointer. Watch History puts a mix first and the accounts after it.
 *
 * @var OrderPreview $preview
 * @var EpisodeOrderPlan|null $plan
 * @var bool $changesOnly Whether the files that stay as they are, with their marks, are left out.
 * @var bool $libraryInToolbar Whether the dialog's toolbar draws the switch between libraries.
 */
$plan = $preview->plan;
$changesOnly = $changesOnly ?? false;
$libraryInToolbar = $libraryInToolbar ?? false;
$several = $plan !== null && count($plan->shows) > 1;
?>
<?php if ($several && !$libraryInToolbar): ?>
    <div class="segmented-control segmented-control--sm so-filter" role="group" aria-label="Library">
        <?php foreach ($plan->shows as $index => $show): ?>
            <button type="button" class="segmented-control__item" aria-pressed="<?= $index === 0 ? 'true' : 'false' ?>" data-action="set-episode-order.library" data-set-order-library="<?= ViewEscape::escape($show->remoteId) ?>"><?= ViewEscape::escape($show->libraryName) ?> <span class="segmented-control__count"><?= count($preview->episodesOf($show)) ?></span></button>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<?php foreach ($plan->shows ?? [] as $index => $show): ?>
    <?php
    $rows = array_values(array_filter($preview->episodesOf($show), static fn(PlannedEpisode $episode): bool => !$changesOnly
        || $episode->result !== OrderResult::StaysRight || $preview->markNote($episode) !== ''));
    ?>
    <div data-set-order-of="<?= ViewEscape::escape($show->remoteId) ?>"<?= $index === 0 ? '' : ' hidden' ?>>
        <?php if ($rows === []): ?>
            <p class="data-table-caption">Every episode stays right.</p>
        <?php else: ?>
            <table class="data-table data-table--sm data-table--hover data-table--sticky so-list so-episodes">
                <colgroup><col class="so-episodes__file"><col><col><col><col class="so-episodes__result"><col class="so-episodes__watch"></colgroup>
                <thead><tr><th>File</th><th>File Holds</th><th>Plex Shows Now</th><th>Plex Will Show</th><th>Result</th><th>Watch History</th></tr></thead>
                <tbody>
                <?php foreach ($rows as $episode): ?>
                    <?php $notes = $preview->markNotes($episode); ?>
                    <?php $note = implode('. ', $notes); ?>
                    <?php $accounts = $preview->accountsOn($episode); ?>
                    <tr<?= $note !== '' ? ' class="is-warning"' : '' ?> data-set-order-change="<?= $episode->changes() ? '1' : '0' ?>" data-set-order-wrong="<?= $episode->result->notRight() ? '1' : '0' ?>" data-set-order-mix="<?= $note !== '' ? '1' : '0' ?>">
                        <td class="data-table__mono data-table__fit" data-so-label="File"><?= ViewEscape::escape($episode->now->code()) ?></td>
                        <?php
                        $holds = $episode->held->name ?? '';
                        $nowTitle = $episode->now->matched() ? $episode->now->title : 'Not matched';
                        $thenTitle = $episode->then?->matched() === true ? $episode->then->title : 'Not matched';
                        ?>
                        <td<?= $holds === '' ? '' : ' data-so-label="File Holds"' . ValueTitle::attribute($holds) ?>><?= ViewEscape::escape($holds) ?></td>
                        <td data-so-label="Plex Shows Now"<?= ValueTitle::attribute($nowTitle) ?>><?= ViewEscape::escape($nowTitle) ?></td>
                        <td data-so-label="Plex Will Show"<?= ValueTitle::attribute($thenTitle) ?>><?= ViewEscape::escape($thenTitle) ?></td>
                        <td data-so-label="Result"><?= Badge::html(OrderPreview::resultText($episode->result), OrderPreview::resultTone($episode->result), small: true) ?></td>
                        <?php $watchTitle = implode('. ', array_filter([$note, $accounts], static fn(string $part): bool => $part !== '')); ?>
                        <td class="so-watch"<?= $watchTitle === '' ? '' : ' data-so-label="Watch History"' . ValueTitle::attribute($watchTitle) ?>><?php if ($accounts . $note !== ''): ?><div class="so-watch__line"><?php foreach ($notes as $mark): ?><?= Badge::html($mark, BadgeTone::Warning, small: true) ?><?php endforeach; ?><?php if ($accounts !== ''): ?><span class="so-watch__names"><?= ViewEscape::escape($accounts) ?></span><?php endif; ?></div><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
<?php endforeach; ?>
