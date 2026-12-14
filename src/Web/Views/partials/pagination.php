<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\TitleCase;
use App\Web\Presenters\PageWindow;
use App\Web\Presenters\ViewEscape;

/**
 * Shared pager for every server-rendered paged collection.
 *
 * The collection owns its query and HTMX behavior, and this partial owns the visual,
 * wording, accessibility and responsive contract.
 *
 * `pageAttributes` is the one navigation template. Every page button, Previous and Next
 * included, renders it with `{page}` replaced by the page that button opens, so the
 * numbered buttons cannot navigate differently from the arrows.
 *
 * @param array{
 *     id?: string,
 *     ariaLabel?: string,
 *     page?: int,
 *     perPage?: int,
 *     total?: int,
 *     totalPages?: int,
 *     rangeStart?: int,
 *     rangeEnd?: int,
 *     itemSingular?: string,
 *     itemPlural?: string,
 *     pageSizeOptions?: list<array{value: string, label: string}>,
 *     pageSizeName?: string,
 *     pageSizeComboId?: string,
 *     showPageSize?: bool,
 *     pageSizeAttributes?: array<string, string|int|bool>,
 *     pageAttributes?: array<string, string|int|bool>,
 *     summaryId?: string,
 *     showSummary?: bool,
 *     inline?: bool
 * } $pagination
 *
 * `showSummary` false drops the range summary, for a pager whose place already shows the
 * counts, as the task monitor's footer does. `inline` drops the pager's own edge and
 * spacing, for a pager inside a bar that draws them.
 */

/** @var array<string, mixed> $pagination */
$pagination = is_array($pagination ?? null) ? $pagination : [];
$page = max(1, Cast::toInt($pagination['page'] ?? 1));
$perPage = max(1, Cast::toInt($pagination['perPage'] ?? 25));
$total = max(0, Cast::toInt($pagination['total'] ?? 0));
$totalPages = max(1, Cast::toInt($pagination['totalPages'] ?? 1));
$rangeStart = max(0, Cast::toInt($pagination['rangeStart'] ?? 0));
$rangeEnd = max(0, Cast::toInt($pagination['rangeEnd'] ?? 0));

if ($total === 0) {
    return;
}


/**
 * Render a trusted attribute map while escaping every value.
 *
 * @param array<string, string|int|bool> $attributes
 */
$renderAttributes = static function (array $attributes): string {
    $html = '';
    foreach ($attributes as $name => $value) {
        if (preg_match('/^[a-zA-Z_:][-a-zA-Z0-9_:.]*$/', $name) !== 1 || $value === false) {
            continue;
        }
        // The name already passed the pattern above, so escaping it changes nothing.
        // The attribute is written the same way as its value, so a reader does not have
        // to find the guard to know it is escaped.
        $name = ViewEscape::escape($name);
        $html .= $value === true
            ? ' ' . $name
            : ' ' . $name . '="' . ViewEscape::escape(Cast::toString($value)) . '"';
    }
    return $html;
};

$id = Cast::toString($pagination['id'] ?? 'pagination');
$ariaLabel = Cast::toString($pagination['ariaLabel'] ?? 'Pages');
$itemSingular = Cast::toString($pagination['itemSingular'] ?? 'item');
$itemPlural = Cast::toString($pagination['itemPlural'] ?? $itemSingular . 's');
$itemLabel = CountFormatter::noun($total, $itemSingular, $itemPlural);
$pageSizeName = Cast::toString($pagination['pageSizeName'] ?? 'per_page');
$pageSizeComboId = Cast::toString($pagination['pageSizeComboId'] ?? $id . '-page-size');
$pageSizeOptions = is_array($pagination['pageSizeOptions'] ?? null) ? $pagination['pageSizeOptions'] : [];
$showPageSize = (bool) ($pagination['showPageSize'] ?? true);
$showSummary = (bool) ($pagination['showSummary'] ?? true);
$inline = (bool) ($pagination['inline'] ?? false);
$pageSizeAttributes = is_array($pagination['pageSizeAttributes'] ?? null) ? $pagination['pageSizeAttributes'] : [];
$pageAttributes = is_array($pagination['pageAttributes'] ?? null) ? $pagination['pageAttributes'] : [];

/**
 * The navigation template for one target page.
 *
 * @return array<string, string|int|bool>
 */
$attributesFor = static function (int $target) use ($pageAttributes): array {
    $attributes = [];
    foreach ($pageAttributes as $name => $value) {
        $attributes[$name] = is_string($value) ? str_replace('{page}', (string) $target, $value) : $value;
    }
    return $attributes;
};

$comboJson = ViewEscape::jsonAttribute([
    'name' => $pageSizeName,
    'options' => $pageSizeOptions,
    'value' => (string) $perPage,
    'className' => 'combobox--sm',
]);
?>
<nav id="<?= ViewEscape::escape($id) ?>"
     class="app-pagination<?= $inline ? ' app-pagination--inline' : '' ?>"
     aria-label="<?= ViewEscape::escape($ariaLabel) ?>"
     data-page="<?= $page ?>"
     data-total-pages="<?= $totalPages ?>">
    <?php if ($showSummary): ?>
        <span class="app-pagination-summary"<?= isset($pagination['summaryId']) ? ' id="' . ViewEscape::escape(Cast::toString($pagination['summaryId'])) . '"' : '' ?>>
            <?= ViewEscape::escape(CountFormatter::format($rangeStart)) ?>–<?= ViewEscape::escape(CountFormatter::format($rangeEnd)) ?> of <?= ViewEscape::escape(CountFormatter::format($total)) ?> <?= ViewEscape::escape($itemLabel) ?>
        </span>
    <?php endif; ?>
    <div class="app-pagination-controls">
        <?php if ($showPageSize): ?>
            <div class="app-pagination-size">
                <label for="<?= ViewEscape::escape($pageSizeComboId) ?>-input"><?= ViewEscape::escape(TitleCase::apply($itemPlural . ' per page')) ?></label>
                <div id="<?= ViewEscape::escape($pageSizeComboId) ?>"
                     class="app-pagination-size-select"
                     data-combo="<?= $comboJson ?>"<?= $renderAttributes($pageSizeAttributes) ?>></div>
            </div>
        <?php endif; ?>
        <div class="app-pagination-pages">
            <button type="button"
                    class="btn btn--sm btn--ghost btn--icon app-pagination-step"
                    aria-label="Previous page"
                    data-tooltip="Previous page"<?= $page <= 1 ? ' disabled' : $renderAttributes($attributesFor($page - 1)) ?>>
                <i class="fa-solid fa-angle-left" aria-hidden="true"></i>
            </button>
            <?php foreach (PageWindow::pages($page, $totalPages) as $number): ?>
                <?php if ($number === null): ?>
                    <span class="app-pagination-gap" aria-hidden="true">…</span>
                <?php elseif ($number === $page): ?>
                    <button type="button" class="btn btn--sm app-pagination-number is-current" aria-current="page" aria-label="Page <?= ViewEscape::escape(CountFormatter::format($number)) ?> of <?= ViewEscape::escape(CountFormatter::format($totalPages)) ?>" disabled><?= ViewEscape::escape(CountFormatter::format($number)) ?></button>
                <?php else: ?>
                    <button type="button" class="btn btn--sm btn--ghost app-pagination-number" aria-label="Page <?= ViewEscape::escape(CountFormatter::format($number)) ?>"<?= $renderAttributes($attributesFor($number)) ?>><?= ViewEscape::escape(CountFormatter::format($number)) ?></button>
                <?php endif; ?>
            <?php endforeach; ?>
            <button type="button"
                    class="btn btn--sm btn--ghost btn--icon app-pagination-step"
                    aria-label="Next page"
                    data-tooltip="Next page"<?= $page >= $totalPages ? ' disabled' : $renderAttributes($attributesFor($page + 1)) ?>>
                <i class="fa-solid fa-angle-right" aria-hidden="true"></i>
            </button>
        </div>
    </div>
</nav>
