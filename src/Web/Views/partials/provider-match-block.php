<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\MetadataProvider\Matching\MatchCandidate;
use App\Web\Config\AppDestination;
use App\Web\Config\Icon;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\ReviewMatchDetails;
use App\Web\Presenters\ViewEscape;

/**
 * The match block of the Metadata Matches dialog: each metadata provider's match state for the
 * title, its candidates while it waits for review, each with its Details behind its double
 * chevron, Search Match, and Not on Provider or Clear Decision. A provider that matched the title
 * by searching its name offers Confirm, which posts that ID as the candidate of the same ID does,
 * because a title whose only match is a search match writes no file until a person confirms it. An action draws the block again
 * with the line of `provider-match-differences.php` saying what it did, which after a Confirm
 * stands in a box headed by the record confirmed. The rows of Metadata Matches draw the same
 * candidates, Search Match, and confirmation from the partials beside this one.
 *
 * @param int    $titleId The title.
 * @param list<array{service: string, label: string, titleKind: string, state: string, text: string, decided: bool, posters: bool, candidates: list<MatchCandidate>, searchMatchId: string}> $states
 * @param string $notice  What the last action did, or ''.
 * @param bool   $failed  Whether the last action failed.
 * @param list<string> $names The other names Tabularr has for the title, which Search Match offers.
 * @var \App\Web\Presenters\ConfirmedMatchDifferences|null $differences What the last Confirm found, or null.
 * @var array<string, ReviewMatchDetails>|null $detailsByService Each provider's Details for its candidates, by provider type.
 */

$titleId = Cast::toInt($titleId ?? 0);
/** @var list<array{service: string, label: string, titleKind: string, state: string, text: string, decided: bool, posters: bool, candidates: list<MatchCandidate>, searchMatchId: string}> $states */
$states = is_array($states ?? null) ? $states : [];
$notice = Cast::toString($notice ?? '');
/** @var list<string> $otherNames */
$otherNames = is_array($names ?? null) ? $names : [];
/** @var array<string, ReviewMatchDetails> $detailsByService */
$detailsByService = is_array($detailsByService ?? null) ? $detailsByService : [];
$stateBadge = static fn(string $state): string => match ($state) {
    'matched'         => Badge::html('Matched', BadgeTone::Success, small: true),
    'record_gone'     => Badge::html('Record Gone', BadgeTone::Warning, small: true),
    'review'          => Badge::html('Review', BadgeTone::Warning, small: true),
    'not_found'       => Badge::html('No Match', BadgeTone::Muted, small: true),
    'not_on_provider' => Badge::html('Not on Provider', BadgeTone::Muted, small: true),
    default           => Badge::html('Not Matched', BadgeTone::Muted, small: true),
};
?>
<div class="pm-block" data-match-target data-candidates-scope>
    <?php if ($notice !== ''): ?>
        <?php require __DIR__ . '/provider-match-differences.php'; ?>
    <?php endif; ?>
    <?php if ($states === []): ?>
        <?= EmptyState::line('No metadata provider matches this title.', Icon::ReviewMatches) ?>
    <?php endif; ?>
    <?php foreach ($states as $entry): ?>
        <?php $vals = Json::encodeValue(['service' => $entry['service'], 'from' => 'detail']) ?? '{}'; ?>
        <section class="pm-service" aria-label="<?= ViewEscape::escape($entry['label']) ?>">
            <div class="pm-service-head">
                <b class="pm-service-name"><?= ViewEscape::escape($entry['label']) ?></b>
                <?= $stateBadge($entry['state']) ?>
                <span class="pm-service-actions">
                    <?php if ($entry['searchMatchId'] !== ''): ?>
                        <?php $confirmVals = Json::encodeValue(['service' => $entry['service'], 'provider_id' => $entry['searchMatchId'], 'from' => 'detail']) ?? '{}'; ?>
                        <button type="button" class="btn btn--sm btn--primary pm-confirm"
                                hx-post="/ui/title/<?= $titleId ?>/provider-match" hx-vals="<?= ViewEscape::escape($confirmVals) ?>"
                                hx-target="closest [data-match-target]" hx-swap="outerHTML"
                                data-tooltip="<?= ViewEscape::escape('Confirms ' . $entry['label'] . ' ID ' . $entry['searchMatchId'] . ' as this title\'s match') ?>"><?= Icon::MatchConfirm->html() ?> Confirm</button>
                    <?php endif; ?>
                    <?php if ($entry['decided']): ?>
                        <button type="button" class="btn btn--sm" hx-post="/ui/title/<?= $titleId ?>/provider-match/clear" hx-vals="<?= ViewEscape::escape($vals) ?>"
                                hx-target="closest [data-match-target]" hx-swap="outerHTML">Clear Decision</button>
                    <?php else: ?>
                        <button type="button" class="btn btn--sm" hx-post="/ui/title/<?= $titleId ?>/not-on-provider" hx-vals="<?= ViewEscape::escape($vals) ?>"
                                hx-target="closest [data-match-target]" hx-swap="outerHTML"
                                hx-confirm="<?= ViewEscape::escape('The title\'s ' . $entry['label'] . ' fields and credits are cleared, and ' . $entry['label'] . ' is not searched for it until its folder name changes or you choose Clear Decision.') ?>"
                                data-confirm-title="<?= ViewEscape::escape('Not on ' . $entry['label']) ?>" data-confirm-ok="<?= ViewEscape::escape('Not on ' . $entry['label']) ?>" data-confirm-variant="warning">
                            <?= Icon::MatchNotOnProvider->html() ?> Not on <?= ViewEscape::escape($entry['label']) ?>
                        </button>
                    <?php endif; ?>
                </span>
            </div>
            <p class="pm-state-text"><?= ViewEscape::escape($entry['text']) ?></p>
            <?php if ($entry['state'] === 'review'): ?>
                <?php
                $service = $entry['service'];
                $titleKind = $entry['titleKind'];
                $posters = $entry['posters'];
                $candidates = $entry['candidates'];
                $from = 'detail';
                $empty = 'No candidates.';
                $details = $detailsByService[$service] ?? null;
                require __DIR__ . '/provider-match-candidates.php';
                $details = null;
                ?>
            <?php endif; ?>
            <?php
            $service = $entry['service'];
            $label = $entry['label'];
            $titleKind = $entry['titleKind'];
            $from = 'detail';
            $names = $otherNames;
            require __DIR__ . '/provider-match-rematch.php';
            ?>
        </section>
    <?php endforeach; ?>
    <?php
    $listedTypes = array_values(array_unique(array_column(array_filter($states, static fn(array $entry): bool => $entry['state'] === 'review' && $entry['candidates'] !== []), 'service')));
    require __DIR__ . '/provider-match-credits.php';
    ?>
    <?php if ($states !== []): ?>
        <p class="pm-state-text"><?= AppLink::html(AppDestination::ReviewMatches) ?> lists every title waiting for a decision, every title a provider lacks, and every title a provider has matched.</p>
    <?php endif; ?>
</div>
