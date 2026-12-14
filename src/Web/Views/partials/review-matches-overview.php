<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\CompareSide;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\MatchesArea;
use App\Web\Presenters\MatchesCount;
use App\Web\Presenters\MatchesFigures;
use App\Web\Presenters\MatchesMenu;
use App\Web\Presenters\MatchesNote;
use App\Web\Presenters\MatchesOverviewModel;
use App\Web\Presenters\Progress;
use App\Web\Presenters\ViewEscape;

/**
 * The Metadata Matches overview's Suggested line and its cards, one for each area, stacked down the
 * page in the order the overview suggests. The Suggested line ends with a button that opens the view
 * it names.
 *
 * Every card has its numbered circle in a column of its own, and every line below its heading
 * starts where the heading starts: the notes, "Nothing waiting", the counts, and the sentence of
 * the media servers. The counts sit right-aligned in one column of one width, whatever their
 * color, so the words after them line up from card to card. The Suggested card has the accent
 * border, its mark, and the primary button, and every other card keeps its button, because every
 * area is always open.
 *
 * Compare Providers follows the three cards with a card of its own, its icon in the column of
 * the number, because it is for users who add data to TMDB or TheTVDB and nothing in it waits.
 * It counts each of its views for both sides, side by side, or says that it needs both TMDB and
 * TheTVDB turned on.
 *
 * While a Plex connection is turned on, a quiet line below the cards points to the section of the
 * guide Plex after TheTVDB that moves a Plex library from TheTVDB's order to TMDB's.
 *
 * The cards send no request of their own. The Matches list fetches itself again on the events that
 * change the top bar's Matches count, and its answer brings these cards along, so the figures are
 * counted once for both.
 *
 * @var array{figures: MatchesFigures, overview: MatchesOverviewModel, menu: MatchesMenu}|null $matches
 */

$overview = $matches['overview'] ?? null;
$suggested = $overview?->suggested();
// The Suggested line is drawn by the partial each area's heading draws it with.
$suggestionHtml = $suggested !== null && $matches !== null ? $matches['menu']->suggestionHtml($suggested->suggestion, $suggested->opens) : '';
?>
<div id="matches-overview" class="pm-over">
    <?php if ($overview === null): ?>
        <?= EmptyState::html('Tabularr could not count what waits in Metadata Matches.', 'The log on the Events page says why. Reload the page to try again.', icon: Icon::ErrorAlert) ?>
    <?php else: ?>
        <?php if ($suggested === null): ?>
            <?= Callout::html('Nothing is waiting. Tabularr checks every step again after each scan and each sync.', CalloutTone::Success, tag: 'p', bodyTag: '') ?>
        <?php else: ?>
            <?php $suggestionOfArea = false; ?>
            <?php require __DIR__ . '/review-matches-suggestion.php'; ?>
        <?php endif; ?>
        <section class="pm-steps" aria-label="Steps">
            <?php foreach ($overview->steps as $number => $step): ?>
                <?php
                $isSuggested = $suggested === $step;
                $counts = $step->shownCounts();
                ?>
                <article class="card card--lg pm-step<?= $isSuggested ? ' card--accent pm-step--suggested' : '' ?>" aria-labelledby="matches-step-<?= ViewEscape::escape($step->area->value) ?>">
                    <span class="pm-step__num" aria-hidden="true"><?= (int) $number + 1 ?></span>
                    <div class="pm-step__main">
                        <header class="pm-step__head">
                            <div class="pm-step__name">
                                <h2 id="matches-step-<?= ViewEscape::escape($step->area->value) ?>"><?= ViewEscape::escape($step->area->label()) ?></h2>
                                <p class="pm-question"><?= ViewEscape::escape($step->area->question()) ?></p>
                            </div>
                            <?php if ($isSuggested): ?>
                                <?= Badge::html('Suggested', BadgeTone::Accent, icon: Icon::MatchesSuggested) ?>
                            <?php endif; ?>
                        </header>
                        <div class="pm-step__cols">
                            <div class="pm-step__body">
                                <?php foreach ($step->notes as $note): ?>
                                    <?= Callout::html(
                                        $note->matchesNoteHtml() . ($note->linkText() === '' ? '' : ' <a href="' . ViewEscape::escape($note->linkUrl()) . '">' . ViewEscape::escape($note->linkText()) . '</a>.'),
                                        CalloutTone::Info,
                                        small: true,
                                    ) ?>
                                <?php endforeach; ?>
                                <?php if ($step->needs !== ''): ?>
                                    <p class="pm-nothing"><?= ViewEscape::escape($step->needs) ?></p>
                                <?php elseif ($step->waiting() === 0): ?>
                                    <p class="pm-nothing">Nothing waiting</p>
                                <?php endif; ?>
                                <?php if ($counts !== []): ?>
                                    <ul class="pm-counts">
                                        <?php foreach ($counts as $count): ?>
                                            <li class="<?= ViewEscape::escape($count->tone->stateClass()) ?>"><b><?= ViewEscape::escape(CountFormatter::format($count->count)) ?></b><span><?= MatchesArea::sentenceHtml($count->text()) ?></span></li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>
                                <?php if ($step->servers !== ''): ?>
                                    <p class="pm-servers"><?= ViewEscape::escape($step->servers) ?></p>
                                <?php endif; ?>
                            </div>
                            <div class="pm-step__side">
                                <div class="pm-step__progress">
                                    <?php if ($step->progress !== []): ?>
                                        <?= Progress::segments(
                                            array_map(static fn(array $segment): array => ['class' => $segment[1] === 'accent' ? 'pm-part--right' : 'pm-part--later', 'percent' => 100 * $segment[0] / max(1, $step->total)], $step->progress),
                                            attributes: ['role' => 'img', 'aria-label' => $step->progressText],
                                        ) ?>
                                    <?php endif; ?>
                                    <p><?= ViewEscape::escape($step->progressText) ?></p>
                                </div>
                                <?php if ($step->needs === ''): ?>
                                    <div class="pm-step__foot">
                                        <a class="btn btn--sm<?= $isSuggested ? ' btn--primary' : '' ?>" href="<?= ViewEscape::escape($step->area->path()) ?>">Open <?= ViewEscape::escape($step->area->label()) ?></a>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
        </section>
        <?php $compare = $matches['figures']->compare ?? null; ?>
        <article class="card card--lg pm-step pm-step--beside" aria-labelledby="matches-step-compare">
            <span class="pm-step__num pm-step__num--icon" aria-hidden="true"><?= Icon::CompareProviders->html() ?></span>
            <div class="pm-step__main">
                <header class="pm-step__head">
                    <div class="pm-step__name">
                        <h2 id="matches-step-compare"><?= ViewEscape::escape(MatchesArea::Compare->label()) ?></h2>
                        <p class="pm-question"><?= ViewEscape::escape(MatchesArea::Compare->question()) ?></p>
                    </div>
                </header>
                <p class="pm-beside-for">This is for users who add data to TMDB or TVDB. Nothing here holds up your library.</p>
                <?php if ($compare === null): ?>
                    <?php $compareNote = MatchesNote::CompareNeedsBoth; ?>
                    <?= Callout::html($compareNote->matchesNoteHtml() . ' <a href="' . ViewEscape::escape($compareNote->linkUrl()) . '">' . ViewEscape::escape($compareNote->linkText()) . '</a>.', CalloutTone::Info, small: true) ?>
                <?php else: ?>
                    <div class="pm-compare-cols">
                        <?php foreach (CompareSide::cases() as $side): ?>
                            <?php $lines = array_values(array_filter($compare->lines($side), static fn(MatchesCount $line): bool => $line->count > 0)); ?>
                            <div>
                                <h3><?= ViewEscape::escape('What ' . $side->hasLabel() . ' has and ' . $side->lacksLabel() . ' lacks') ?></h3>
                                <?php if ($lines === []): ?>
                                    <p class="pm-nothing">Nothing listed</p>
                                <?php else: ?>
                                    <ul class="pm-counts">
                                        <?php foreach ($lines as $line): ?>
                                            <li><b><?= ViewEscape::escape(CountFormatter::format($line->count)) ?></b><span><?= ViewEscape::escape($line->text()) ?></span></li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <div class="pm-step__foot">
                    <a class="btn btn--sm" href="<?= ViewEscape::escape(MatchesArea::Compare->path()) ?>">Open <?= ViewEscape::escape(MatchesArea::Compare->label()) ?></a>
                </div>
            </div>
        </article>
        <?php if ($overview->plexGuide): ?>
            <p class="pm-guide"><?= Icon::HelpGuideLine->html() ?> Moving your Plex libraries from TVDB to TMDB? <a href="/help/guides/connections/plex-after-thetvdb#move-a-library-from-tvdb-to-tmdb">The guide in the help</a> walks you through it step by step.</p>
        <?php endif; ?>
    <?php endif; ?>
</div>
