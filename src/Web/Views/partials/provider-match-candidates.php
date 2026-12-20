<?php

declare(strict_types=1);

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\TitleYear;
use App\MetadataProvider\Matching\MatchCandidate;
use App\MetadataProvider\Matching\MatchSignal;
use App\MetadataProvider\Support\MetadataProviderTitlePage;
use App\Web\Config\Icon;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\InTabularrHeading;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ProviderMark;
use App\Web\Presenters\ReviewMatchDetails;
use App\Web\Presenters\SiteIdLink;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * A title's match candidates on one metadata provider, best first, each with its poster, its
 * summary, its score, and Confirm. Metadata Matches and the Metadata Matches dialog of a title
 * draw them alike, and so does Search Match. Every candidate is a grid of fixed columns, so the
 * score and Confirm stand in the same place in every box down the page. Each candidate's Edit on
 * TMDB or Edit on TVDB follows its name and opens the title's edit page on the provider's site, so
 * a person corrects the record there for everybody. It is a quiet button, with no border until the
 * pointer is on it, and always in view.
 *
 * On Metadata Matches and in the Metadata Matches dialog each also carries its Details, which
 * `app/review-matches-details` shows from the double chevron at the right edge of its summary,
 * and on the page also from the title's Details button or from the Details switch of the page:
 * every signal with what Tabularr knows of the title, an arrow,
 * the provider's side under its logo or name, and the score, with sides that differ brought
 * forward. The last row lists the IDs each side holds on other sites, one link on each line. Every
 * Details table has the same fixed columns, so the provider's column and the score stand at the
 * same place for every candidate of every title.
 *
 * @param int                  $titleId    The title the candidates are for.
 * @param string               $service    The provider type, such as `tmdb`.
 * @param string               $titleKind  `movie` or `series`, for the link to the provider's page.
 * @param bool                 $posters    Whether the provider serves posters.
 * @param list<MatchCandidate> $candidates The candidates.
 * @param string               $from       `review` on Metadata Matches, else `detail`.
 * @param string               $empty      The line shown when there is no candidate.
 * @param ?ReviewMatchDetails   $details    The title's Details, or null when they could not be read.
 * @param bool                 $detailsOpen Whether the page draws each candidate's Details open, as a view whose Details start on does.
 */

$titleId = Cast::toInt($titleId ?? 0);
$service = Cast::toString($service ?? '');
$titleKind = Cast::toString($titleKind ?? '');
$posters = (bool) ($posters ?? false);
/** @var list<MatchCandidate> $candidates */
$candidates = is_array($candidates ?? null) ? $candidates : [];
$from = Cast::toString($from ?? 'detail');
$empty = Cast::toString($empty ?? 'No candidates.');
$details = ($details ?? null) instanceof ReviewMatchDetails ? $details : null;
$detailsOpen = $details !== null && ($detailsOpen ?? false) === true;
$percent = static fn(?float $value): string => $value === null ? 'unknown' : (int) round($value * 100) . '%';
$providerLabel = ConnectionTypes::find($service)->label ?? $service;
// A movie has no seasons, so its candidates leave out the Seasons signal, which could only read unknown.
$signals = array_values(array_filter(
    MatchSignal::cases(),
    static fn(MatchSignal $signal): bool => $signal !== MatchSignal::Seasons || $titleKind !== MediaKind::Movie->value,
));
?>
<?php if ($candidates === []): ?>
    <?= EmptyState::line($empty, Icon::SearchMatch) ?>
<?php else: ?>
    <ol class="pm-candidates" data-candidates-from="<?= ViewEscape::escape($service) ?>">
        <?php foreach ($candidates as $candidate): ?>
            <?php
            $providerPage = MetadataProviderTitlePage::url($service, $titleKind, $candidate->providerId);
            $fixPage = MetadataProviderTitlePage::editUrl($service, $titleKind, $candidate->providerId, $candidate->facts->slug ?? '');
            $original = $candidate->originalTitle !== '' && $candidate->originalTitle !== $candidate->title ? $candidate->originalTitle : '';
            $vals = Json::encodeValue(['service' => $service, 'provider_id' => $candidate->providerId, 'from' => $from]) ?? '{}';
            $name = TitleYear::name($candidate->title, $candidate->year);
            ?>
            <li class="pm-candidate<?= $detailsOpen ? ' is-details' : '' ?>">
                <?php if ($posters && $candidate->posterPath !== ''): ?>
                    <span class="media-panel-poster pm-poster" data-empty-icon="<?= ViewEscape::escape(Icon::ReviewMatches->value) ?>"><img src="/ui/provider-match/poster?<?= ViewEscape::escape(http_build_query(['service' => $service, 'path' => $candidate->posterPath])) ?>" alt="" loading="lazy" width="60" height="90" data-action-error="detail-panel.poster-fallback"></span>
                <?php else: ?>
                    <span class="media-panel-poster media-panel-poster--empty pm-poster" aria-hidden="true"><?= Icon::ReviewMatches->html() ?></span>
                <?php endif; ?>
                <div class="pm-candidate-body">
                    <p class="pm-candidate-head">
                        <span class="pm-candidate-title"><?= ViewEscape::name($name) ?></span>
                        <?php if ($fixPage !== ''): ?>
                            <a class="btn btn--xs btn--quiet btn--faint pm-site-edit" href="<?= ViewEscape::escape($fixPage) ?>" target="_blank" rel="noreferrer noopener" data-tooltip="<?= ViewEscape::escape('Correct this record on ' . $providerLabel . ' for everybody') ?>"><?= Icon::ProviderSiteEdit->html() ?> <?= ViewEscape::escape('Edit on ' . $providerLabel) ?></a>
                        <?php endif; ?>
                    </p>
                    <p class="pm-candidate-meta">
                        <?php if ($original !== ''): ?><span><?= ViewEscape::escape($original) ?></span><?php endif; ?>
                        <?php if ($candidate->originalLanguageCode !== ''): ?><span><?= ViewEscape::escape(strtoupper($candidate->originalLanguageCode)) ?></span><?php endif; ?>
                        <span><?= SiteIdLink::html($providerLabel, $candidate->providerId, $providerPage) ?></span>
                    </p>
                    <ul class="pm-signals" aria-label="Signals">
                        <?php foreach ($signals as $signal): ?>
                            <?php $value = $candidate->signal($signal); ?>
                            <li class="pm-signal<?= $value === null ? ' is-unknown' : '' ?>"><?= ViewEscape::escape(ucfirst($signal->value)) ?> <?= ViewEscape::escape($percent($value)) ?></li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if ($candidate->overview !== ''): ?>
                        <p class="pm-overview"<?= ValueTitle::attribute($candidate->overview) ?>><?= ViewEscape::escape($candidate->overview) ?></p>
                    <?php endif; ?>
                </div>
                <b class="pm-score" data-tooltip="The match score">Score <?= ViewEscape::escape($percent($candidate->score)) ?></b>
                <?php if ($details !== null): ?>
                    <button type="button" class="pm-candidate-toggle" aria-expanded="<?= $detailsOpen ? 'true' : 'false' ?>" aria-label="<?= ViewEscape::escape('Details of ' . $name . ', ' . $providerLabel . ' ' . $candidate->providerId) ?>" data-action="review-matches.candidate-details" data-on-mount="review-matches.candidate-details-mount"><?= Icon::CandidateDetails->html() ?></button>
                <?php endif; ?>
                <button type="button" class="btn btn--sm btn--primary pm-confirm"
                        hx-post="/ui/title/<?= $titleId ?>/provider-match" hx-vals="<?= ViewEscape::escape($vals) ?>"
                        hx-target="closest [data-match-target]" hx-swap="outerHTML">
                    <?= Icon::MatchConfirm->html() ?> Confirm
                </button>
                <?php if ($details !== null): ?>
                    <?php $rows = $details->rows($candidate); ?>
                    <?php if ($rows === null): ?>
                        <p class="pm-details pm-details-only pm-details-missing">What this candidate was scored on was not kept. <?= OptionName::html('Search Match') ?> with an empty search scores it again.</p>
                    <?php else: ?>
                        <table class="pm-details pm-details--signals pm-details-only">
                            <colgroup>
                                <col class="pm-details-col--what">
                                <col>
                                <col class="pm-details-col--mark">
                                <col>
                                <col class="pm-details-col--mark">
                                <col class="pm-details-col--match">
                            </colgroup>
                            <thead>
                                <tr>
                                    <th scope="col">Signal</th>
                                    <?php $inTabularr = $details->inTabularr(); ?><?= $inTabularr->headingHtml() ?>
                                    <th class="pm-details-gap" aria-hidden="true"></th>
                                    <th scope="col"><?= ProviderMark::html($service) ?></th>
                                    <th class="pm-details-gap" aria-hidden="true"></th>
                                    <th scope="col">Match</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($rows as $line): ?>
                                    <tr<?= $line['state'] === '' ? '' : ' class="is-' . ViewEscape::escape($line['state']) . '"' ?>><?= InTabularrHeading::rowHeading($line['signal']) ?>
                                        <?php $cut = !ReviewMatchDetails::wraps($line['signal']); ?>
                                        <td class="pm-details-side<?= $cut ? ' pm-details-cut' : '' ?>"><?php $idLinks = $line['titleLinks'] ?? []; $idText = $line['title']; $idCut = $cut; require __DIR__ . '/provider-match-id-lines.php'; ?></td>
                                        <td class="pm-details-arrow"><?= Icon::SignalSides->html() ?></td>
                                        <td class="pm-details-side<?= $cut ? ' pm-details-cut' : '' ?>"><?php $idLinks = $line['candidateLinks'] ?? []; $idText = $line['candidate']; $idCut = $cut; require __DIR__ . '/provider-match-id-lines.php'; ?><?php if (($line['candidateNote'] ?? '') !== ''): ?><span class="pm-details-note"><?= OptionName::marked($line['candidateNote'] ?? '') ?></span><?php endif; ?></td>
                                        <td class="pm-details-sign"><?= $line['match'] === '' ? '' : Icon::SignalScore->html() ?></td>
                                        <td class="pm-details-match"><?= ViewEscape::escape($line['match']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ol>
<?php endif; ?>
