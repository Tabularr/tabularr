<?php

declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\ConfirmedMatchDifferences;
use App\Web\Presenters\ProviderMark;
use App\Web\Presenters\ReviewMatchDetails;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * What a Confirm found, drawn under the line that says the match was confirmed, alike on a row of
 * Metadata Matches and in the match block of a title's Metadata Matches dialog, so the two cannot
 * drift apart.
 *
 * A table lists where the confirmed record and what Tabularr knows of the title disagree, laid out
 * as the Details table of a candidate is, with a last column whose Edit on TMDB or Edit on TVDB opens
 * the provider's edit page for that kind of data, named and drawn as each candidate's button is. An
 * ID row draws each side's ID as the Details draw it, a link to its site and a copy button, and the
 * Seasons row says under the record's side how many of the episodes on disk the record holds. A record that agrees with everything says so in one line, and a
 * record that could not be compared says why in one line that names the provider. Nothing is drawn
 * after a failed Confirm, after another action, or when the record held nothing to compare.
 *
 * @var ConfirmedMatchDifferences|null $differences What the Confirm found, or null.
 * @var bool|null $failed Whether the action failed.
 */

$differences = ($differences ?? null) instanceof ConfirmedMatchDifferences && ($failed ?? false) !== true ? $differences : null;
?>
<?php if ($differences !== null && $differences->unread !== ''): ?>
    <p class="pm-differences-none"><?= ViewEscape::escape($differences->unread) ?></p>
<?php elseif ($differences !== null && $differences->rows === []): ?>
    <p class="pm-differences-none"><?= ViewEscape::escape($differences->label) ?> agrees with everything Tabularr knows of this title.</p>
<?php elseif ($differences !== null): ?>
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
                <th scope="col">Data</th>
                <th scope="col">In Tabularr</th>
                <th class="pm-details-gap" aria-hidden="true"></th>
                <th scope="col"><?= ProviderMark::html($differences->service) ?></th>
                <th class="pm-details-gap" aria-hidden="true"></th>
                <th scope="col">Match</th>
                <th scope="col"><span class="sr-only"><?= ViewEscape::escape('Edit on ' . $differences->label) ?></span></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($differences->rows as $line): ?>
                <tr><th scope="row"><?= ViewEscape::escape($line['what']) ?></th>
                    <?php $cut = !ReviewMatchDetails::wraps($line['what']); ?>
                    <td class="pm-details-side<?= $cut ? ' pm-details-cut' : '' ?>"<?= $cut ? ValueTitle::attribute($line['title']) : '' ?>><?php $idLinks = $line['titleLinks']; $idText = $line['title']; $idCut = false; require __DIR__ . '/provider-match-id-lines.php'; ?></td>
                    <td class="pm-details-arrow"><?= Icon::SignalSides->html() ?></td>
                    <td class="pm-details-side<?= $cut ? ' pm-details-cut' : '' ?>"<?= $cut ? ValueTitle::attribute($line['candidate']) : '' ?>><?php $idLinks = $line['candidateLinks']; $idText = $line['candidate']; $idCut = false; require __DIR__ . '/provider-match-id-lines.php'; ?><?php if ($line['note'] !== ''): ?><span class="pm-details-note"><?= ViewEscape::escape($line['note']) ?></span><?php endif; ?></td>
                    <td class="pm-details-sign"><?= $line['match'] === '' ? '' : Icon::SignalScore->html() ?></td>
                    <td class="pm-details-match"><?= ViewEscape::escape($line['match']) ?></td>
                    <td class="pm-details-fix"><?php if ($line['fix'] !== ''): ?><a class="btn btn--xs btn--quiet pm-site-edit" href="<?= ViewEscape::escape($line['fix']) ?>" target="_blank" rel="noreferrer noopener" data-tooltip="<?= ViewEscape::escape('Correct this record on ' . $differences->label . ' for everybody') ?>"><?= Icon::ProviderSiteEdit->html() ?> <?= ViewEscape::escape('Edit on ' . $differences->label) ?></a><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>
