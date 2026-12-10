<?php

declare(strict_types=1);

use App\Core\Utils\DateFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Web\Config\Icon;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\RowMenu;
use App\Web\Presenters\SiteIdLink;
use App\Web\Presenters\ViewEscape;
use App\Web\Presenters\YourMatchRow;

/**
 * The rows of Set by You: each title match a person decided, newest first, with the provider,
 * the record confirmed or that the provider does not hold the title, and when it was decided.
 * Clear Decision gives the title back to automatic matching, and the page is drawn again in place
 * once it answers, so the row leaves and the later rows move up.
 *
 * @var list<YourMatchRow> $yours
 * @var string $searchText
 * @var DateFormatter|null $dateFormatter
 */
$dates = isset($dateFormatter) && $dateFormatter instanceof DateFormatter ? $dateFormatter : new DateFormatter();
?>
<?php if ($yours === [] && $searchText !== ''): ?>
    <?= EmptyState::html('No title in this view matches “' . $searchText . '”.', 'The search looks in each series or movie title, year, and folder name. Clear the search field to list every title in this view.', icon: Icon::Search) ?>
<?php elseif ($yours === []): ?>
    <?= EmptyState::html('You have decided no title match yet.', 'A match you confirm, or a Mark as Not on you choose, in Title: Potential Match or Title: No Match or in the Metadata Matches dialog of a title is listed here.', icon: Icon::ReviewMatches) ?>
<?php else: ?>
    <div class="pm-list">
        <?php foreach ($yours as $row): ?>
            <?php
            $decision = $row->decision;
            $vals = Json::encodeValue(['service' => $decision->service, 'from' => 'review', 'refill' => '1']) ?? '{}';
            $record = $row->record();
            ?>
            <article class="card card--sm pm-row pm-row--matched" data-match-target data-match-title="<?= (int) $decision->titleId ?>" data-morph-key="title-<?= (int) $decision->titleId ?>">
                <p class="pm-row-bar"><?= $decision->notOn ? Icon::MatchNotOnProvider->html('pm-row-bar__icon') : Icon::MatchesMatched->html('pm-row-bar__icon') ?> <?= ViewEscape::escape($row->stateLabel()) ?></p>
                <header class="pm-row-head"<?= RowMenu::row('review-title', $row->name()) ?><?= RowMenu::paths([['path' => $decision->titlePath, 'folder' => true]]) ?>>
                    <span class="media-panel-poster pm-poster">
                        <?php if ($row->poster !== ''): ?>
                            <img src="<?= ViewEscape::escape($row->poster) ?>" alt="" loading="lazy" width="60" height="90" data-action-error="detail-panel.poster-fallback">
                        <?php else: ?>
                            <?= Icon::Title->html() ?>
                        <?php endif; ?>
                    </span>
                    <div class="pm-row-id">
                        <h2 class="pm-row-title"><?= ViewEscape::name($row->name()) ?></h2>
                        <p class="pm-row-folder"><span><?= ViewEscape::escape($row->kindLabel()) ?></span><span><?= ViewEscape::escape($row->label) ?></span><span data-tooltip="The title's folder"><?= ViewEscape::name(PathNormalizer::baseName($decision->titlePath)) ?></span></p>
                        <p class="pm-row-facts pm-decision">
                            <?php if ($record !== null): ?>
                                <span>You confirmed <?= SiteIdLink::withCopy($record['label'], $record['id'], $record['url']) ?><?php if ($decision->recordName !== ''): ?> <span class="pm-decision__record"><?= ViewEscape::name($decision->recordName) ?></span><?php endif; ?></span>
                            <?php else: ?>
                                <span><?= ViewEscape::escape('You chose that ' . $row->label . ' does not hold this title') ?></span>
                            <?php endif; ?>
                            <span>Decided <?= $dates->eventHtml($decision->decidedAt) ?></span>
                        </p>
                    </div>
                    <div class="pm-row-actions">
                        <button type="button" class="btn btn--sm" data-row-action="clear-decision" hx-post="/ui/title/<?= (int) $decision->titleId ?>/provider-match/clear" hx-vals="<?= ViewEscape::escape($vals) ?>"
                                hx-target="closest [data-match-target]" hx-swap="outerHTML"
                                data-tooltip="<?= ViewEscape::escape('Gives this title back to automatic matching on ' . $row->label) ?>">Clear Decision</button>
                    </div>
                </header>
            </article>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
