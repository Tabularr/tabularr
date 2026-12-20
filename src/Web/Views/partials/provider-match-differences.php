<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\ConfirmedMatchDifferences;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\InTabularrHeading;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ProviderMark;
use App\Web\Presenters\ReviewMatchDetails;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ViewEscape;

/**
 * The line that says what an action on a match did, alike on a row of Metadata Matches and in the
 * match block of a title's Metadata Matches dialog, so the two cannot drift apart.
 *
 * After a Confirm whose record was read, the line stands in a box in the success tone laid out as
 * the candidate it confirmed was: the record's poster on the left, its name and year where the
 * candidate's stood, the line under them in the success color, and then the candidate's table of
 * signals with only the rows where the record and what Tabularr knows of the title disagree. Its
 * last column's Edit on TMDB or Edit on TVDB opens the provider's edit page for that kind of
 * data, named and drawn as each candidate's button is. An ID row draws each side's ID as the
 * Details draw it, a link to its site and a copy button, and the Seasons row says under the
 * record's side how many of the episodes on disk the record holds. A record that agrees with
 * everything says so in one line in place of the table.
 *
 * Every other action, a failed one, and a Confirm whose record could not be read draw the line
 * alone in its tone, and the last adds the line that names the provider and says why the record
 * could not be compared.
 *
 * @var string|null $notice What the action did.
 * @var ConfirmedMatchDifferences|null $differences What the Confirm found, or null.
 * @var bool|null $failed Whether the action failed.
 */

$noticeText = Cast::toString($notice ?? '');
$failed = ($failed ?? false) === true;
$differences = ($differences ?? null) instanceof ConfirmedMatchDifferences && !$failed ? $differences : null;
$headed = $differences?->headsBox() ?? false;
?>
<?php if ($differences !== null && $headed): ?>
    <?= Callout::open(CalloutTone::Success, attributes: ['role' => 'status'], extra: 'pm-confirmed') ?>
        <?php if ($differences->posterPath !== ''): ?>
            <span class="media-panel-poster pm-poster" data-empty-icon="<?= ViewEscape::escape(Icon::ReviewMatches->value) ?>"><img src="/ui/provider-match/poster?<?= ViewEscape::escape(http_build_query(['service' => $differences->service, 'path' => $differences->posterPath])) ?>" alt="" loading="lazy" width="60" height="90" data-action-error="detail-panel.poster-fallback"></span>
        <?php else: ?>
            <span class="media-panel-poster media-panel-poster--empty pm-poster" aria-hidden="true"><?= Icon::ReviewMatches->html() ?></span>
        <?php endif; ?>
        <div class="pm-candidate-body">
            <p class="pm-candidate-head"><span class="pm-candidate-title"><?= ViewEscape::name($differences->record) ?></span></p>
            <?= InlineStatus::html($noticeText, StatusTone::Success) ?>
            <?php if ($differences->rows === []): ?>
                <p class="pm-differences-none"><?= ViewEscape::escape($differences->label) ?> agrees with everything Tabularr knows of this title.</p>
            <?php else: ?>
                <p class="pm-differences-lead">Where <?= ViewEscape::escape($differences->label) ?> and what Tabularr knows of this title disagree:</p>
                <table class="pm-details pm-differences">
                    <colgroup>
                        <col class="pm-details-col--what">
                        <col>
                        <col class="pm-details-col--mark">
                        <col>
                        <col class="pm-details-col--mark">
                        <col class="pm-details-col--match">
                        <col class="pm-details-col--fix">
                    </colgroup>
                    <thead>
                        <tr>
                            <th scope="col">Signal</th>
                            <?php $inTabularr = $differences->inTabularr(); ?><?= $inTabularr->headingHtml() ?>
                            <th class="pm-details-gap" aria-hidden="true"></th>
                            <th scope="col"><?= ProviderMark::html($differences->service) ?></th>
                            <th class="pm-details-gap" aria-hidden="true"></th>
                            <th scope="col">Match</th>
                            <th scope="col"><span class="sr-only"><?= ViewEscape::escape('Edit on ' . $differences->label) ?></span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($differences->rows as $line): ?>
                            <tr><?= InTabularrHeading::rowHeading($line['what']) ?>
                                <?php $cut = !ReviewMatchDetails::wraps($line['what']); ?>
                                <td class="pm-details-side<?= $cut ? ' pm-details-cut' : '' ?>"><?php $idLinks = $line['titleLinks']; $idText = $line['title']; $idCut = $cut; require __DIR__ . '/provider-match-id-lines.php'; ?></td>
                                <td class="pm-details-arrow"><?= Icon::SignalSides->html() ?></td>
                                <td class="pm-details-side<?= $cut ? ' pm-details-cut' : '' ?>"><?php $idLinks = $line['candidateLinks']; $idText = $line['candidate']; $idCut = $cut; require __DIR__ . '/provider-match-id-lines.php'; ?><?php if ($line['note'] !== ''): ?><span class="pm-details-note"><?= OptionName::marked($line['note']) ?></span><?php endif; ?></td>
                                <td class="pm-details-sign"><?= $line['match'] === '' ? '' : Icon::SignalScore->html() ?></td>
                                <td class="pm-details-match"><?= ViewEscape::escape($line['match']) ?></td>
                                <td class="pm-details-fix"><?php if ($line['fix'] !== ''): ?><a class="btn btn--xs btn--quiet btn--faint pm-site-edit" href="<?= ViewEscape::escape($line['fix']) ?>" target="_blank" rel="noreferrer noopener" data-tooltip="<?= ViewEscape::escape('Correct this record on ' . $differences->label . ' for everybody') ?>"><?= Icon::ProviderSiteEdit->html() ?> <?= ViewEscape::escape('Edit on ' . $differences->label) ?></a><?php endif; ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    <?= Callout::close() ?>
<?php else: ?>
    <?php if ($noticeText !== ''): ?>
        <?= InlineStatus::html($noticeText, $failed ? StatusTone::Error : StatusTone::Success, small: true, attributes: ['role' => 'status']) ?>
    <?php endif; ?>
    <?php if ($differences !== null && $differences->unread !== ''): ?>
        <p class="pm-differences-none"><?= ViewEscape::escape($differences->unread) ?></p>
    <?php endif; ?>
<?php endif; ?>
