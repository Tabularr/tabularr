<?php
declare(strict_types=1);

use App\Config\Model\MetadataSource;
use App\Core\Utils\ListWords;
use App\Library\Merge\MetadataMergeService;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ServiceMark;
use App\Web\Presenters\ViewEscape;

/**
 * The field orders of the Field Order section: one folded row per title field, with its sources
 * highest first and the ones it does not use after a line of their own. A field that has its own
 * order, or that ships with one, comes first and says why. The rest are folded together.
 * `app/settings-metadata-priority` moves the opaque rows, across that line too, and writes the
 * field's order into its hidden `field_order[<field>]` field, which the page's Save button posts
 * when it changed. Use Metadata Priority empties that field, which makes the field follow the main
 * order once saved.
 *
 * Collection says so when the source first in the main order is one whose collections are often
 * lists and it uses them. The module shows and hides that line as either order moves.
 *
 * A row whose order is the one the app ships says Default on its right, and a changed row says
 * nothing there, because the open row shows the order. The list hides a source with no enabled
 * connection, as the main list does, and one that never gives the field, and a field fewer than
 * two sources give has no row. An open row whose order differs only in hidden sources says it is
 * the same as the main one until they are connected.
 *
 * @var list<MetadataSource> $metadata_precedence The main order, highest first.
 * @var array<string, list<MetadataSource>> $metadata_field_precedence Each field's own order.
 * @var array<string, list<MetadataSource>> $metadata_field_unused The sources a field does not use.
 * @var array<string, int> $metadata_source_counts Source value to configured, enabled connection count.
 */

/** @var list<MetadataSource> $main */
$main = is_array($metadata_precedence ?? null) ? $metadata_precedence : [];
/** @var array<string, list<MetadataSource>> $fieldOrders */
$fieldOrders = is_array($metadata_field_precedence ?? null) ? $metadata_field_precedence : [];
/** @var array<string, int> $counts */
$counts = is_array($metadata_source_counts ?? null) ? $metadata_source_counts : [];

/** @var array<string, list<MetadataSource>> $fieldUnused */
$fieldUnused = is_array($metadata_field_unused ?? null) ? $metadata_field_unused : [];

$shippedProblem = null;
$shipped = MetadataSourcePrecedence::fieldDefaults($shippedProblem);
$nfoListed = MetadataSource::listed([MetadataSource::from(MetadataSource::NFO)], $counts) !== [];

/** What a field row says on its right while its order is the one the app ships. A changed order says nothing there. */
$defaultSummary = 'Default';

/** @var array{own: list<string>, other: list<string>} $groups */
$groups = ['own' => [], 'other' => []];
foreach (MetadataSourcePrecedence::fields() as $field) {
    $giving = MetadataMergeService::sourcesOf($field);
    if (count($giving) - (!$nfoListed && in_array(MetadataSource::NFO, $giving, true) ? 1 : 0) < 2) {
        continue;
    }
    $order = $fieldOrders[$field] ?? $shipped[$field] ?? null;
    if ($order !== null && !isset($fieldUnused[$field])) {
        $gives = static fn(MetadataSource $source): bool => in_array($source->value, $giving, true);
        $shown = array_values(array_filter(MetadataSource::listed($main, $counts), $gives));
        $waits = array_map(static fn(MetadataSource $source): string => $source->value, MetadataSourcePrecedence::fieldOrderWaitsOn($order, $main, $shown));
        if (array_values(array_intersect($waits, $giving)) === [MetadataSource::NFO] && array_values(array_filter(MetadataSource::listed($order, $counts), $gives)) === $shown) {
            // NFO files alone part the two orders, and no library path reads them.
            $order = null;
        }
    }
    $groups[$order === null ? 'other' : 'own'][] = $field;
}
?>
<div id="metadata-field-priority" class="metadata-priority-fields" data-setting-key="metadata.field_precedence">
    <?php foreach ($groups as $group => $fields):
        if ($group === 'other' && $fields !== []): ?>
            <details class="metadata-priority-field metadata-priority-field--more">
                <summary class="metadata-priority-field-summary">
                    <?= Icon::ExpandRow->html('metadata-priority-field-chevron') ?>
                    <span class="metadata-priority-field-text">
                        <span class="metadata-priority-name">More Fields</span>
                        <span class="metadata-priority-desc">These follow Metadata Priority.</span>
                    </span>
                    <span class="metadata-priority-field-order"></span>
                </summary>
        <?php endif;
        foreach ($fields as $field):
        $own = $group === 'own' && isset($fieldOrders[$field]);
        $giving = MetadataMergeService::sourcesOf($field);
        $gives = static fn(MetadataSource $source): bool => in_array($source->value, $giving, true);
        $mainShown = array_values(array_filter(MetadataSource::listed($main, $counts), $gives));
        $order = array_values(array_filter(MetadataSource::listed($own ? $fieldOrders[$field] : $main, $counts), $gives));
        $unused = array_values(array_filter(MetadataSource::listed($fieldUnused[$field] ?? [], $counts), $gives));
        $label = MetadataSourcePrecedence::fieldLabel($field);
        $reason = $group === 'own' ? MetadataSourcePrecedence::fieldReason($field) : '';
        $total = count($order) + count($unused);
        $firstListed = MetadataSource::listed($main, $counts)[0] ?? null;
        $hidden = [];
        foreach ($own ? MetadataSourcePrecedence::fieldOrderWaitsOn($fieldOrders[$field], $main, $mainShown) : [] as $source) {
            // NFO files wait on a library path rather than on a connection.
            if ($source->value !== MetadataSource::NFO && in_array($source->value, $giving, true)) {
                $hidden[] = $source->label();
            }
        }
        $waitsOn = ListWords::joined($hidden, 'or');
        $isDefault = MetadataSourcePrecedence::isShippedFieldOrder($field, $fieldOrders[$field] ?? null, $fieldUnused[$field] ?? []);
        $shipsFollowing = !isset($shipped[$field]);
        $posted = implode(',', [...array_map(static fn(MetadataSource $source): string => $source->value, $order), MetadataSourcePrecedence::UNUSED_MARK, ...array_map(static fn(MetadataSource $source): string => $source->value, $unused)]);
        $note = match (true) {
            !$own                                   => '',
            $order === []                           => 'None of its sources is connected.',
            $order === $mainShown && $hidden !== [] => 'Same as Metadata Priority until ' . $waitsOn . ' is connected.',
            default                                 => '',
        }; ?>
        <details class="metadata-priority-field" data-metadata-field="<?= ViewEscape::escape($field) ?>"<?= $shipsFollowing ? ' data-metadata-field-ships-following' : '' ?>>
            <input type="hidden" name="field_order[<?= ViewEscape::escape($field) ?>]" data-settings-post-changed value="<?= ViewEscape::escape($posted) ?>">

            <summary class="metadata-priority-field-summary">
                <?= Icon::ExpandRow->html('metadata-priority-field-chevron') ?>
                <span class="metadata-priority-field-text">
                    <span class="metadata-priority-name"><?= ViewEscape::escape($label) ?></span>
                    <?php if ($reason !== ''): ?>
                        <span class="metadata-priority-desc"><?= OptionName::marked($reason) ?></span>
                    <?php endif; ?>
                    <?php foreach ($field === 'collection' ? [...$order, ...$unused] : [] as $source):
                        if ($source->collectionsAreLists()): ?>
                            <span class="metadata-priority-desc" data-metadata-field-note="<?= ViewEscape::escape($source->value) ?>"<?= $source === $firstListed && in_array($source, $order, true) ? '' : ' hidden' ?>><?= ViewEscape::escape($source->label()) ?> is first in Metadata Priority and its collections are used here. They are often lists someone made.</span>
                        <?php endif;
                    endforeach; ?>
                </span>
                <span class="metadata-priority-field-order" data-metadata-field-order><?= $isDefault ? OptionName::marked($defaultSummary) : '' ?></span>
            </summary>
            <?php if ($note !== ''): ?>
                <p class="metadata-priority-field-note" data-metadata-field-waits><?= OptionName::marked($note) ?></p>
            <?php endif; ?>
            <ol class="metadata-priority-list metadata-priority-list--field" data-metadata-field-list="<?= ViewEscape::escape($field) ?>">
                <?php foreach ([...$order, null, ...$unused] as $index => $source):
                    if ($source === null): ?>
                        <li class="metadata-priority-unused" data-metadata-unused>Not Used</li>
                        <?php continue;
                    endif;
                    $used = $index < count($order);
                    $rank = $used ? $index + 1 : $index; ?>
                    <li class="metadata-priority-row<?= $used ? '' : ' metadata-priority-row--unused' ?>" data-metadata-source="<?= ViewEscape::escape($source->value) ?>">
                        <?= Badge::html($used ? (string) $rank : '', BadgeTone::Accent, attributes: ['data-metadata-rank' => true, 'aria-hidden' => 'true']) ?>
                        <?= ServiceMark::html($source->value) ?>
                        <div class="metadata-priority-text">
                            <span class="metadata-priority-name"><?= ViewEscape::escape($source->label()) ?></span>
                        </div>
                        <div class="metadata-priority-move">
                            <button type="button" class="btn btn--sm btn--icon btn--ghost" data-metadata-move="up"
                                    data-tooltip="Move <?= ViewEscape::escape($source->label()) ?> up for <?= ViewEscape::escape($label) ?>"
                                    aria-label="Move <?= ViewEscape::escape($source->label()) ?> up for <?= ViewEscape::escape($label) ?>"
                                <?= $used && $index === 0 ? 'disabled' : '' ?>>
                                <i class="fa-solid fa-chevron-up" aria-hidden="true"></i>
                            </button>
                            <button type="button" class="btn btn--sm btn--icon btn--ghost" data-metadata-move="down"
                                    data-tooltip="Move <?= ViewEscape::escape($source->label()) ?> down for <?= ViewEscape::escape($label) ?>"
                                    aria-label="Move <?= ViewEscape::escape($source->label()) ?> down for <?= ViewEscape::escape($label) ?>"
                                <?= ($used ? $total === 1 || count($order) === 1 : $rank === $total) ? 'disabled' : '' ?>>
                                <i class="fa-solid fa-chevron-down" aria-hidden="true"></i>
                            </button>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ol>
            <div class="metadata-priority-field-actions">
                <button type="button" class="btn btn--sm btn--secondary" data-metadata-field-reset<?= $own ? '' : ' disabled' ?>>Use Metadata Priority</button>
            </div>
        </details>
        <?php endforeach;
        if ($group === 'other' && $fields !== []): ?>
            </details>
        <?php endif;
    endforeach; ?>
</div>
