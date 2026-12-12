<?php

declare(strict_types=1);

use App\Core\Logging\LogText;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\MetadataProvider\EpisodeMap\EpisodeMatchState;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderFit;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\EpisodeCompareRow;
use App\Web\Presenters\EpisodeCompareServer;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\EpisodeOrderUser;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\LineParts;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\PreviewableMedia;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The side by side list: the order, the filter by how a file fits, and every file with its episode
 * there. A file has a list of what it may be, Tabularr's own combo box, which `app/episode-compare`
 * fills with the order's episodes from `#eo-free` when it is first pressed or reached by the
 * keyboard, because every list would hold the same hundreds. The list of a sure
 * match waits in a template until Change is chosen. A file a person answered has a list for each
 * further episode it holds, and Add an Episode gives it one more, so a file that holds two episodes
 * is answered with both. Each list sends the file's whole answer. A file's name and its proofs
 * each stay on one line that ends in an ellipsis, with the whole text in the cell's tooltip,
 * because a person needs to see that a file has proofs, and reads them only when they ask.
 *
 * A file named for another episode than the one Sonarr has it under, which no person decided yet,
 * is under Sonarr Differs, the proof its Proofs column shows, beside the filters by fit. The
 * card's warning opens the list on it through `$fit`. Its list offers first the episode its name
 * gives and Sonarr's, each under its heading, and a Play button before its number opens the file in the player, so a person can watch
 * it and decide here. The filter pressed stays when the list is drawn again after an answer.
 *
 * The order's box is Tabularr's own combo box, because a browser's list cannot show a picture: every
 * order in its open list carries at the end of its row the marks of the apps that use it, as the
 * card's Used By column shows them, and the box shows the chosen order's before its chevron, so the
 * footer need not say who uses it. Each mark says in its tooltip why that app uses the order, as
 * on the card. Choosing an order asks for the body again with that order. Set in Tabularr and each media server's Set stand in the dialog's footer, which a body
 * drawn again for another order replaces out of band, so its buttons always act on the order shown.
 *
 * @var int $titleId
 * @var bool $bodyOnly Whether the body is drawn again inside the open dialog.
 * @var string|null $fit The filter the list opens on, a fit's value or `named`, or null or '' for All.
 * @var array{title: string, service: string, provider: string, value: string, lines: list<EpisodeOrderLine>, rows: list<EpisodeCompareRow>, free: list<array{value: string, label: string}>, held: list<array{value: string, label: string}>, answered: bool, usedInTabularr: bool, servers: list<EpisodeCompareServer>, usedBy?: array<string, list<EpisodeOrderUser>>} $compared
 */

$counts = array_count_values(array_map(static fn(EpisodeCompareRow $row): string => $row->filter()->value ?? '', $compared['rows']));
$filters = [['', 'All', count($compared['rows'])]];
foreach ([EpisodeOrderFit::Other, EpisodeOrderFit::Review, EpisodeOrderFit::Missing] as $filterFit) {
    $filters[] = [$filterFit->value, $filterFit->label(), $counts[$filterFit->value] ?? 0];
}
$namedCount = count(array_filter($compared['rows'], static fn(EpisodeCompareRow $row): bool => $row->named));
if ($namedCount > 0) {
    $filters[] = ['named', 'Sonarr Differs', $namedCount];
}
$fitNow = isset($fit) && is_string($fit) && in_array($fit, array_column($filters, 0), true) ? $fit : '';
// Whether a row is under the filter pressed: its fit, or Sonarr Differs for a file named otherwise than Sonarr.
$inFilter = static fn(EpisodeCompareRow $row): bool => $fitNow === '' || ($fitNow === 'named' ? $row->named : ($row->filter()->value ?? '') === $fitNow);
// A column no row fills gives its room to the rest.
$shown = [
    'date'      => array_any($compared['rows'], static fn(EpisodeCompareRow $row): bool => $row->date !== ''),
    'orderDate' => array_any($compared['rows'], static fn(EpisodeCompareRow $row): bool => $row->orderDate !== ''),
    'proofs'    => array_any($compared['rows'], static fn(EpisodeCompareRow $row): bool => $row->proofs !== []),
];
$usedBy = $compared['usedBy'] ?? [];
// The marks of the apps that use an order, as the card's Used By column draws them.
$marksHtml = static function (EpisodeOrderUser ...$users): string {
    $marks = '';
    foreach ($users as $user) {
        $marks .= '<span class="pm-users__app" data-tooltip="' . ViewEscape::escape($user->why) . '">' . $user->appIconHtml() . '</span>';
    }

    return $marks === '' ? '' : '<span class="pm-users">' . $marks . '</span>';
};
$orderCombo = [
    'name'      => 'pick',
    'value'     => $compared['service'] . '|' . $compared['value'],
    'className' => 'combobox--sm',
    'ariaLabel' => 'Episode Order',
    'options'   => array_map(static fn(EpisodeOrderLine $line): array => [
        'value'     => $line->service . '|' . $line->value,
        'label'     => $line->name() . ': ' . $line->sentence(),
        'marksHtml' => $marksHtml(...($usedBy[$line->service . '|' . $line->value] ?? [])),
    ], $compared['lines']),
];
$query = http_build_query(['service' => $compared['service'], 'order' => $compared['value']], '', '&', PHP_QUERY_RFC3986);
$vals = Json::encodeValue(['service' => $compared['service'], 'order' => $compared['value']]) ?? '{}';
$entryVals = static fn(int $entryId): string => Json::encodeValue(['service' => $compared['service'], 'order' => $compared['value'], 'entry_id' => $entryId]) ?? '{}';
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
         hx-get="/partials/title/<?= (int) $titleId ?>/episode-compare?body=1" hx-trigger="change" hx-target="#episode-compare-body" hx-swap="innerHTML" hx-include="#eo-order-pick input[name='pick']"></div>
    <div class="segmented-control segmented-control--sm" role="group" aria-label="Episodes">
        <?php foreach ($filters as $index => [$value, $label, $count]): ?>
            <button type="button" class="segmented-control__item" aria-pressed="<?= $value === $fitNow ? 'true' : 'false' ?>" data-action="episode-compare.filter" data-fit="<?= ViewEscape::escape($value) ?>"><?= ViewEscape::escape($label) ?><span class="segmented-control__count"><?= ViewEscape::escape(CountFormatter::format($count)) ?></span></button>
        <?php endforeach; ?>
    </div>
    <div class="list-toolbar__end">
        <a class="btn btn--sm" href="/ui/title/<?= (int) $titleId ?>/episode-compare.csv?<?= ViewEscape::escape($query) ?>" download="episodes-<?= (int) $titleId ?>.csv" data-action="episode-compare.export"><?= Icon::Export->html() ?> Export Table as CSV</a>
    </div>
</div>
<?= InlineStatus::html('', attributes: ['id' => 'episode-compare-status', 'role' => 'alert']) ?>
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
        <tr data-fit="<?= ViewEscape::escape($row->filter()->value ?? '') ?>"<?= $row->named ? ' data-named' : '' ?><?= $row->note() !== '' ? ' class="is-warning"' : '' ?><?= $inFilter($row) ? '' : ' hidden' ?>>
            <?php $fileTitle = ValueTitle::attribute(trim($row->number . ' ' . LogText::name($row->name))); ?>
            <?php if ($row->play !== null && PreviewableMedia::isPreviewable($row->play['extension'])): ?>
                <?php // The Play button has a tooltip of its own, so the whole name's tooltip moves from the cell to the name beside it.?>
                <td class="data-table__main eo-name"><span class="eo-playable"><button type="button" class="btn btn--xs btn--icon btn--ghost eo-play" data-action="preview.open" data-file-id="<?= (int) $row->play['fileId'] ?>" data-ext="<?= ViewEscape::escape($row->play['extension']) ?>" data-label="<?= ViewEscape::escape($row->play['fileName']) ?>" data-tooltip="<?= ViewEscape::escape('Play ' . $row->number) ?>" aria-label="<?= ViewEscape::escape('Play ' . $row->number) ?>"><?= Icon::StagedPlay->html() ?></button><span class="eo-clip"<?= $fileTitle ?>><span class="eo-number"><?= ViewEscape::escape($row->number) ?></span> <?= ViewEscape::name($row->name) ?></span></span></td>
            <?php else: ?>
                <td class="data-table__main eo-name"<?= $fileTitle ?>><span class="eo-clip"><span class="eo-number"><?= ViewEscape::escape($row->number) ?></span> <?= ViewEscape::name($row->name) ?></span></td>
            <?php endif; ?>
            <?php if ($shown['date']): ?><td class="data-table__muted data-table__end eo-date<?= $row->date === '' ? ' data-table__blank' : '' ?>" data-label="Aired"><?= ViewEscape::escape($row->date) ?></td><?php endif; ?>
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
            <?php if ($shown['orderDate']): ?><td class="data-table__muted eo-date<?= $row->orderDate === '' ? ' data-table__blank' : '' ?>" data-label="Aired"><?= ViewEscape::escape($row->orderDate) ?></td><?php endif; ?>
            <td class="data-table__end"><span class="parts eo-state"><?= LineParts::htmlOf([Badge::html($row->stateLabel(), $row->stateTone(), small: true), $row->note() === '' ? '' : '<span class="eo-note">' . ViewEscape::escape($row->note()) . '</span>']) ?></span></td>
            <?php if ($shown['proofs']): ?><td class="data-table__muted eo-proofs<?= $row->proofs === [] ? ' data-table__blank' : '' ?>" data-label="Proofs"<?php if ($row->proofs !== []): ?><?= ValueTitle::attribute(implode(', ', $row->proofs)) ?><?php endif; ?>><span class="eo-clip"><?= ViewEscape::escape(implode(', ', $row->proofs)) ?></span></td><?php endif; ?>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<div id="eo-free" hidden data-episodes="<?= ViewEscape::jsonAttribute($freeEpisodes) ?>"></div>
<p class="eo-hint">
    An episode you choose here is yours and stands until you clear it. A file that held it is matched again.
    When a file holds more than one episode, choose its first episode in its list, and then press <?= OptionName::html('Add an Episode') ?> for each of the others.
    <?php if ($compared['answered']): ?>
        <button type="button" class="btn btn--link" hx-post="/ui/title/<?= (int) $titleId ?>/episode-match/clear" hx-vals="<?= ViewEscape::escape($vals) ?>" hx-target="#episode-compare-body" hx-swap="innerHTML">Clear My Choices</button>
    <?php endif; ?>
</p>
<?php if ($bodyOnly ?? false): ?>
    <?php $footerOob = true; ?>
    <?php require __DIR__ . '/episode-compare-footer.php'; ?>
<?php endif; ?>
