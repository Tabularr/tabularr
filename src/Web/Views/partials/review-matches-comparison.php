<?php

declare(strict_types=1);

use App\Connections\Registry\ConnectionTypes;
use App\Core\Utils\ListWords;
use App\Web\Presenters\InTabularrHeading;
use App\Web\Presenters\ProviderMark;
use App\Web\Presenters\ReviewMatchDetails;
use App\Web\Presenters\ReviewMatchRow;
use App\Web\Presenters\ViewEscape;

/**
 * The comparison of a title on a Matched view of Title Matching: what Tabularr knows of the title,
 * from its name, its year, and its files, beside what TheTVDB's and TMDB's records say, one row
 * for each kind of data and one column for each side. It is closed until the title's Details
 * button or the page's Details switch opens it, as a candidate's Details are. A value that is not
 * Tabularr's stands out, so a person sees where a record is wrong, and the last row lists each
 * side's IDs on other sites as links, one on each line.
 *
 * The table shares the fixed column widths of every Details table on the page, with a gap as wide
 * as the arrow's column between each two sides, so each record's column stands under the provider's
 * column of a possible match's table and at the same place for every title. A title or an ID wraps,
 * and any other value is cut with its whole text in the tooltip.
 *
 * A provider whose record of the title Tabularr does not hold gets no column, because a column that
 * says Not matched in every cell only pushes the other record aside, and a line under the table
 * names it instead. The line says that Tabularr holds no record rather than that the provider has
 * none, because the provider may list the title under an ID that Tabularr has not matched yet.
 *
 * @var ReviewMatchRow $row
 * @var list<array{what: string, cells: list<array{text: string, links: list<array{label: string, id: string, url: string}>, state: string}>}> $comparison
 */

$services = $row->recordedServices();
$unrecorded = array_map(static fn(string $service): string => ConnectionTypes::find($service)->label ?? $service, $row->unrecordedServices());
?>
<table class="pm-details pm-comparison <?= ViewEscape::escape(['pm-comparison--one', 'pm-comparison--two'][count($services)] ?? 'pm-comparison--three') ?> pm-details-only">
    <colgroup>
        <col class="pm-details-col--what">
        <col>
        <?php foreach ($services as $recordService): ?>
            <col class="pm-details-col--mark">
            <col>
        <?php endforeach; ?>
    </colgroup>
    <thead>
        <tr>
            <th scope="col">Data</th>
            <?php $inTabularr = $row->details()->inTabularr(); ?><?= $inTabularr->headingHtml() ?>
            <?php foreach ($services as $recordService): ?>
                <th class="pm-details-gap" aria-hidden="true"></th>
                <th scope="col"><?= ProviderMark::html($recordService) ?></th>
            <?php endforeach; ?>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($comparison as $line): ?>
            <?php $cut = !ReviewMatchDetails::wraps($line['what']); ?>
            <tr><?= InTabularrHeading::rowHeading($line['what']) ?>
                <?php foreach ($line['cells'] as $index => $cell): ?>
                    <?php if ($index > 0): ?><td class="pm-details-gap" aria-hidden="true"></td><?php endif; ?>
                    <td class="pm-details-side<?= $cell['state'] === '' ? '' : ' is-' . ViewEscape::escape($cell['state']) ?><?= $cut ? ' pm-details-cut' : '' ?>">
                        <?php $idLinks = $cell['links']; $idText = $cell['text']; $idCut = $cut; require __DIR__ . '/provider-match-id-lines.php'; ?>
                    </td>
                <?php endforeach; ?>
            </tr>
        <?php endforeach; ?>
    </tbody>
    <?php if ($unrecorded !== []): ?>
        <tfoot>
            <tr><td class="pm-comparison-note" colspan="<?= 2 + 2 * count($services) ?>"><?= ViewEscape::escape('Tabularr holds no ' . ListWords::joined($unrecorded, 'or') . ' record of this title.') ?></td></tr>
        </tfoot>
    <?php endif; ?>
</table>
