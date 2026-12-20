<?php

declare(strict_types=1);

use App\Core\Logging\LogText;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\MetadataProvider\EpisodeMap\EpisodeMatchState;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderFit;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\EpisodeCompareRow;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\LineParts;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\PreviewableMedia;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The side by side list of Compare Episodes and of Choose Episodes: the order, the filter by how a
 * file fits, and every file with its episode there. Compare Episodes compares only, so each file's
 * episode is plain text and nothing on the list chooses, and it can save the list as a CSV file.
 * Choose Episodes, `$choosing`, is the same list with what chooses: each file has a list of what it
 * may be, Tabularr's own combo box, which `app/episode-compare` fills with the order's episodes from
 * `#eo-free` when it is first pressed or reached by the keyboard, because every list would hold the
 * same hundreds. The list of a sure match waits in a template until Change is chosen. A file a
 * person answered has a list for each further episode it holds, and Add an Episode gives it one
 * more, so a file that holds two episodes is answered with both. Each list sends the file's whole
 * answer. Choose Episodes opens on the files a dialog of the files a media server shows wrong named,
 * or the card's Choose Episodes button, `$entries`, and lists only those, and never a file Sonarr
 * manages, because such a file is on the episode Sonarr has it on. A file's name and its proofs each stay on one line that ends in
 * an ellipsis, with the whole text in the cell's tooltip, because a person needs to see that a file
 * has proofs, and reads them only when they ask.
 *
 * Each further copy of an episode's file, such as a 720p version beside a 1080p one, has a row of its
 * own right under the episode's row, with a Copy tag and the title its file name gives, its whole file
 * name in the cell's tooltip, and the episode's match,
 * so the list may hold more rows than the series has episodes, and each filter counts the rows it
 * shows. A copy's episode is text in Choose Episodes too, because the episode's own row chooses.
 *
 * A file whose own name gives another episode title than Sonarr gives the episode is under Named
 * Otherwise, beside the filters by fit: a file Sonarr manages whose name is out of date, a file
 * Sonarr does not manage that is named for another episode than the one Sonarr has at its number,
 * which no person chose yet, and a copy named for another episode than the episode's own file, until a
 * person answers for the episode. The filter pressed stays through `$fit` when an answer draws the list
 * again. In Choose Episodes the list of such a file Sonarr does not manage offers first the episode
 * its name gives and Sonarr's, each under its heading, and a Play button before its number opens
 * the file in the player.
 *
 * The order's box is Tabularr's own combo box, which lists each order of the series by its name
 * alone, because the card's table shows the counts, the closest order, and who uses each one.
 * Compare Episodes opens blank: the box is empty and waits for the person to choose an order, and
 * until then no file, no filter, and no export shows, so nothing chooses an order for the person.
 * Choose Episodes opens on the order the dialog that opened it lists, and blank where that order has
 * no row on the card. Choosing an order asks for the body again with that order, and it changes
 * only the dialog.
 *
 * @var int $titleId
 * @var string|null $fit The filter the list opens on after an answer drew it again, a fit's value or `named`, or null or '' for All.
 * @var bool|null $choosing Whether the list is Choose Episodes, which chooses, rather than Compare Episodes, which only compares.
 * @var list<int>|null $entries The files Choose Episodes lists, by media entry, or null or none for every file.
 * @var array{title: string, service: string, provider: string, value: string, lines: list<EpisodeOrderLine>, rows: list<EpisodeCompareRow>, free: list<array{value: string, label: string}>, held: list<array{value: string, label: string}>, answered: bool} $compared
 */

$isChoosing = isset($choosing) && $choosing === true;
$entries = isset($entries) && is_array($entries) ? array_values(array_filter($entries, is_int(...))) : [];
if ($entries !== []) {
    $compared['rows'] = array_values(array_filter($compared['rows'], static fn(EpisodeCompareRow $row): bool => in_array($row->entryId, $entries, true)));
}
if ($isChoosing) {
    $compared['rows'] = array_values(array_filter($compared['rows'], static fn(EpisodeCompareRow $row): bool => !$row->managed));
}
$entryList = implode(',', $entries);
$bodyUrl = '/partials/title/' . (int) $titleId . ($isChoosing ? '/choose-episodes?' . http_build_query(['body' => '1', 'entries' => $entryList], '', '&', PHP_QUERY_RFC3986) : '/episode-compare?body=1');
$counts = array_count_values(array_map(static fn(EpisodeCompareRow $row): string => $row->filter()->value ?? '', $compared['rows']));
$filters = [['', 'All', count($compared['rows'])]];
foreach ([EpisodeOrderFit::Other, EpisodeOrderFit::Review, EpisodeOrderFit::Missing] as $filterFit) {
    $filters[] = [$filterFit->value, $filterFit->label(), $counts[$filterFit->value] ?? 0];
}
$namedCount = count(array_filter($compared['rows'], static fn(EpisodeCompareRow $row): bool => $row->namedOtherwise));
if ($namedCount > 0) {
    $filters[] = ['named', 'Named Otherwise', $namedCount];
}
$fitNow = isset($fit) && is_string($fit) && in_array($fit, array_column($filters, 0), true) ? $fit : '';
// Whether a row is under the filter pressed: its fit, or Named Otherwise for a file whose own name gives another title than Sonarr's.
$inFilter = static fn(EpisodeCompareRow $row): bool => $fitNow === '' || ($fitNow === 'named' ? $row->namedOtherwise : ($row->filter()->value ?? '') === $fitNow);
// A column no row fills gives its room to the rest.
$shown = [
    'date'      => array_any($compared['rows'], static fn(EpisodeCompareRow $row): bool => $row->date !== ''),
    'orderDate' => array_any($compared['rows'], static fn(EpisodeCompareRow $row): bool => $row->orderDate !== ''),
    'proofs'    => array_any($compared['rows'], static fn(EpisodeCompareRow $row): bool => $row->proofs !== []),
];
// Nothing is chosen until the person chooses an order in the box.
$chosen = $compared['value'] !== '';
$orderCombo = [
    'name'        => 'pick',
    'value'       => $chosen ? $compared['service'] . '|' . $compared['value'] : '',
    'className'   => 'combobox--sm',
    'ariaLabel'   => 'Episode Order',
    'placeholder' => 'Choose an Order',
    'options'     => array_map(static fn(EpisodeOrderLine $line): array => [
        'value' => $line->service . '|' . $line->value,
        'label' => $line->name(),
    ], $compared['lines']),
];
$query = http_build_query(['service' => $compared['service'], 'order' => $compared['value']], '', '&', PHP_QUERY_RFC3986);
$vals = Json::encodeValue(['service' => $compared['service'], 'order' => $compared['value'], 'entries' => $entryList]) ?? '{}';
$entryVals = static fn(int $entryId): string => Json::encodeValue(['service' => $compared['service'], 'order' => $compared['value'], 'entry_id' => $entryId, 'entries' => $entryList]) ?? '{}';
/**
 * A file's list of what it may be, as Tabularr's combo box: it posts its episode as one of the
 * file's `provider_ids[]`, with the file's other lists, and searches the order's episodes once
 * they are filled in.
 *
 * @param list<array{value: string, label: string}> $options
 * @return array<string, mixed>
 */
$choice = static fn(string $ariaLabel, array $options, string $value): array => [
    'name'        => 'provider_ids[]',
    'value'       => $value,
    'className'   => 'combobox--sm',
    'ariaLabel'   => $ariaLabel,
    'searchable'  => true,
    'searchAbove' => 10,
    'options'     => $options,
];
$freeEpisodes = [
    ...$compared['free'],
    ...array_map(static fn(array $option): array => [...$option, 'group' => 'Held by Another File'], $compared['held']),
];
?>
<div class="list-toolbar eo-toolbar">
    <div id="eo-order-pick" class="eo-order-pick" data-combo="<?= ViewEscape::jsonAttribute($orderCombo) ?>"
         hx-get="<?= ViewEscape::escape($bodyUrl) ?>" hx-trigger="change" hx-target="#episode-compare-body" hx-swap="innerHTML" hx-include="#eo-order-pick input[name='pick']"></div>
    <?php if ($chosen): ?>
    <div class="segmented-control segmented-control--sm" role="group" aria-label="Episodes">
        <?php foreach ($filters as $index => [$value, $label, $count]): ?>
            <button type="button" class="segmented-control__item" aria-pressed="<?= $value === $fitNow ? 'true' : 'false' ?>" data-action="episode-compare.filter" data-fit="<?= ViewEscape::escape($value) ?>"><?= ViewEscape::escape($label) ?><span class="segmented-control__count"><?= ViewEscape::escape(CountFormatter::format($count)) ?></span></button>
        <?php endforeach; ?>
    </div>
    <?php if (!$isChoosing): ?>
    <div class="list-toolbar__end">
        <a class="btn btn--sm" href="/ui/title/<?= (int) $titleId ?>/episode-compare.csv?<?= ViewEscape::escape($query) ?>" download="episodes-<?= (int) $titleId ?>.csv" data-action="episode-compare.export"><?= Icon::Export->html() ?> Export Table as CSV</a>
    </div>
    <?php endif; ?>
    <?php endif; ?>
</div>
<?= InlineStatus::html('', attributes: ['id' => 'episode-compare-status', 'role' => 'alert']) ?>
<?php if (!$chosen): ?>
    <?= EmptyState::line($isChoosing ? 'Choose an order to choose the episode of each of these files in that order.' : 'Choose an order to see each file of this series with the episode Tabularr matched it to in that order.', Icon::CompareVersions) ?>
    <?php return; ?>
<?php endif; ?>
<div class="data-table-stack data-table-stack--wide">
<table class="data-table data-table--sticky data-table--stack eo-compare">
    <thead><tr>
        <th>File</th>
        <?php if ($shown['date']): ?><th>Aired</th><?php endif; ?>
        <th><?= ViewEscape::escape($compared['provider']) ?></th>
        <?php if ($shown['orderDate']): ?><th>Aired</th><?php endif; ?>
        <th>State</th>
        <?php if ($shown['proofs']): ?><th>Proofs</th><?php endif; ?>
    </tr></thead>
    <tbody>
    <?php foreach ($compared['rows'] as $row): ?>
        <tr data-fit="<?= ViewEscape::escape($row->filter()->value ?? '') ?>"<?= $row->namedOtherwise ? ' data-named' : '' ?><?= $row->note() !== '' ? ' class="is-warning"' : '' ?><?= $inFilter($row) ? '' : ' hidden' ?>>
            <?php // A copy's tooltip holds its whole file name, because the title it goes by does not tell it from the episode's own file.?>
            <?php $fileTitle = ValueTitle::attribute($row->copy ? LogText::name($row->fileName) : trim($row->number . ' ' . LogText::name($row->name))); ?>
            <?php if ($row->play !== null && PreviewableMedia::isPreviewable($row->play['extension'])): ?>
                <?php // The Play button has a tooltip of its own, so the whole name's tooltip moves from the cell to the name beside it.?>
                <td class="data-table__main eo-name"><span class="eo-playable"><button type="button" class="btn btn--xs btn--icon btn--ghost eo-play" data-action="preview.open" data-file-id="<?= (int) $row->play['fileId'] ?>" data-ext="<?= ViewEscape::escape($row->play['extension']) ?>" data-label="<?= ViewEscape::escape($row->play['fileName']) ?>" data-tooltip="<?= ViewEscape::escape('Play ' . $row->number) ?>" aria-label="<?= ViewEscape::escape('Play ' . $row->number) ?>"><?= Icon::StagedPlay->html() ?></button><span class="eo-clip"<?= $fileTitle ?>><span class="eo-number"><?= ViewEscape::escape($row->number) ?></span> <?= ViewEscape::name($row->name) ?></span></span></td>
            <?php elseif ($row->copy): ?>
                <?php // A further copy of the episode's file stands under the episode's row with the title its file name gives, after a Copy tag that tells it from the episode's own file, as the parts of one line whose title is cut with an ellipsis.?>
                <td class="data-table__main eo-name"<?= $fileTitle ?>><span class="parts parts--cut eo-copy"><?= LineParts::htmlOf(['<span class="eo-number">' . ViewEscape::escape($row->number) . '</span>', Badge::html('Copy', BadgeTone::Muted, small: true), ViewEscape::name($row->name)]) ?></span></td>
            <?php else: ?>
                <td class="data-table__main eo-name"<?= $fileTitle ?>><span class="eo-clip"><span class="eo-number"><?= ViewEscape::escape($row->number) ?></span> <?= ViewEscape::name($row->name) ?></span></td>
            <?php endif; ?>
            <?php if ($shown['date']): ?><td class="data-table__muted data-table__end eo-date<?= $row->date === '' ? ' data-table__blank' : '' ?>" data-label="Aired"><?= ViewEscape::escape($row->date) ?></td><?php endif; ?>
            <?php if (!$isChoosing || $row->copy): ?>
                <?php // Compare Episodes compares only, so a file's episode is text, with each further episode a person said it holds on a line of its own. A copy's episode is text in Choose Episodes too, because the episode's own row chooses for every file of it.?>
                <?php $noEpisode = $row->orderNumber === '' && $row->orderName === ''; ?>
                <td class="eo-episode<?= $noEpisode ? ' data-table__muted' : '' ?>" data-label="<?= ViewEscape::escape($compared['provider']) ?>">
                    <span class="eo-sure-name"><?php if ($noEpisode): ?>No episode<?php else: ?><?= ViewEscape::escape($row->orderNumber) ?><?= $row->orderNumber !== '' && $row->orderName !== '' ? "\u{00A0}" : '' ?><?= $row->orderName !== '' ? ViewEscape::name($row->orderName) : '' ?><?php endif; ?></span>
                    <?php foreach ($row->further as $option): ?>
                        <br><span class="eo-sure-name"><?= ViewEscape::name($option['label']) ?></span>
                    <?php endforeach; ?>
                </td>
            <?php else: ?>
            <td class="eo-episode<?= $row->state === EpisodeMatchState::Sure ? '' : ' eo-episode--choice' ?>" data-label="<?= ViewEscape::escape($compared['provider']) ?>">
                <?php if ($row->state === EpisodeMatchState::Sure): ?>
                    <span class="eo-sure">
                        <span class="eo-sure-name"><?= ViewEscape::escape($row->orderNumber) ?><?= $row->orderNumber !== '' && $row->orderName !== '' ? "\u{00A0}" : '' ?><?= $row->orderName !== '' ? ViewEscape::name($row->orderName) : '' ?></span>
                        <button type="button" class="btn btn--link" data-action="episode-compare.change" aria-label="<?= ViewEscape::escape('Change what ' . $row->number . ' is') ?>">Change</button>
                    </span>
                    <template>
                <?php endif; ?>
                    <div class="eo-answer">
                        <?php $firstOptions = array_map(static fn(array $option): array => ['value' => $option['value'], 'label' => $option['value'] === 'auto' && $row->state !== EpisodeMatchState::Person && $row->orderNumber !== '' ? 'Automatic: ' . trim($row->orderNumber . ' ' . LogText::name($row->orderName)) : $option['label']] + (isset($option['group']) ? ['group' => $option['group']] : []), $row->options); ?>
                        <div class="eo-choice" data-combo="<?= ViewEscape::jsonAttribute($choice('What ' . $row->number . ' is', $firstOptions, $row->chosen)) ?>"
                             hx-post="/ui/title/<?= (int) $titleId ?>/episode-match" hx-trigger="change" hx-include="closest .eo-answer" hx-target="#episode-compare-body" hx-swap="innerHTML" hx-vals="<?= ViewEscape::escape($entryVals($row->entryId)) ?>"></div>
                        <?php foreach ($row->further as $index => $option): ?>
                            <div class="eo-choice" data-combo="<?= ViewEscape::jsonAttribute($choice('Episode ' . ($index + 2) . ' of ' . $row->number, [['value' => '', 'label' => 'Remove This Episode'], ['value' => $option['value'], 'label' => $option['label']]], $option['value'])) ?>"
                                 hx-post="/ui/title/<?= (int) $titleId ?>/episode-match" hx-trigger="change" hx-include="closest .eo-answer" hx-target="#episode-compare-body" hx-swap="innerHTML" hx-vals="<?= ViewEscape::escape($entryVals($row->entryId)) ?>"></div>
                        <?php endforeach; ?>
                        <?php if ($row->canAdd()): ?>
                            <button type="button" class="btn btn--link eo-add" data-action="episode-compare.add" aria-label="<?= ViewEscape::escape('Add an episode that ' . $row->number . ' holds too') ?>">Add an Episode</button>
                            <template>
                                <div class="eo-choice" data-combo="<?= ViewEscape::jsonAttribute($choice('Episode ' . (count($row->further) + 2) . ' of ' . $row->number, [['value' => '', 'label' => 'Choose an Episode']], '')) ?>"
                                     hx-post="/ui/title/<?= (int) $titleId ?>/episode-match" hx-trigger="change" hx-include="closest .eo-answer" hx-target="#episode-compare-body" hx-swap="innerHTML" hx-vals="<?= ViewEscape::escape($entryVals($row->entryId)) ?>"></div>
                            </template>
                        <?php endif; ?>
                    </div>
                <?php if ($row->state === EpisodeMatchState::Sure): ?>
                    </template>
                <?php endif; ?>
            </td>
            <?php endif; ?>
            <?php if ($shown['orderDate']): ?><td class="data-table__muted eo-date<?= $row->orderDate === '' ? ' data-table__blank' : '' ?>" data-label="Aired"><?= ViewEscape::escape($row->orderDate) ?></td><?php endif; ?>
            <td class="data-table__end"><span class="parts eo-state"><?= LineParts::htmlOf([Badge::html($row->stateLabel(), $row->stateTone(), small: true), $row->note() === '' ? '' : '<span class="eo-note">' . OptionName::marked($row->note()) . '</span>']) ?></span></td>
            <?php if ($shown['proofs']): ?><td class="data-table__muted eo-proofs<?= $row->proofs === [] ? ' data-table__blank' : '' ?>" data-label="Proofs"<?php if ($row->proofs !== []): ?><?= ValueTitle::attribute(implode(', ', $row->proofs)) ?><?php endif; ?>><span class="eo-clip"><?= ViewEscape::escape(implode(', ', $row->proofs)) ?></span></td><?php endif; ?>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php if ($isChoosing): ?>
<div id="eo-free" hidden data-episodes="<?= ViewEscape::jsonAttribute($freeEpisodes) ?>"></div>
<p class="eo-hint">
    An episode you choose here is yours and stands until you clear it. A file that held it is matched again.
    When a file holds more than one episode, choose its first episode in its list, and then press <?= OptionName::html('Add an Episode') ?> for each of the others.
    <?php if ($compared['answered']): ?>
        <button type="button" class="btn btn--link" hx-post="/ui/title/<?= (int) $titleId ?>/episode-match/clear" hx-vals="<?= ViewEscape::escape($vals) ?>" hx-target="#episode-compare-body" hx-swap="innerHTML">Clear My Choices</button>
    <?php endif; ?>
</p>
<?php endif; ?>
