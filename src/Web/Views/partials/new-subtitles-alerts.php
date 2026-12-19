<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Web\Presenters\NewSubtitlesQuery;
use App\Web\Presenters\ViewEscape;

/**
 * The Alerts menu of New Subtitles, which names the kind chosen on its button and offers All and
 * every kind of alert, each with the count of the rows of the status that hold it. A kind whose
 * count is 0 is drawn with `combobox-option--muted` and stays a choice, as a muted chip does, so
 * a kind never seems to vanish. Its choice travels in the toolbar's form as `alert`.
 *
 * The list draws it without counts, with `$lazy` set, and it then asks
 * `GET /partials/new-subtitles/alerts` for itself with its counts and takes their place, because
 * counting the kinds of alert of a large list takes a few tenths of a second nobody should wait
 * for. It names itself as the target, because it stands inside the toolbar's form, whose target
 * is the whole list, and htmx gives an element the target of the nearest one above it that names
 * one. An item whose count is null shows none. `data-counts-url` names the same address, which the
 * page asks again each time the menu opens, so its counts follow the live updates and the row
 * actions without a reload.
 *
 * @param list<array{value: string, label: string, count: int|null, title: string}> $alerts
 * @param NewSubtitlesQuery $query The filters shown, whose menu this is.
 * @param bool              $lazy  Whether the menu asks for its counts once it is drawn.
 */

/** @var list<array{value: string, label: string, count: int|null, title: string}> $alerts */
/** @var NewSubtitlesQuery $query */
$lazy = ($lazy ?? false) === true;
$alertCombo = ViewEscape::jsonAttribute([
    'name' => 'alert',
    'options' => array_map(static fn(array $item): array => [
        'value' => $item['value'],
        'label' => $item['label'],
        'badge' => $item['count'] === null ? '' : CountFormatter::format($item['count']),
        'optClass' => $item['count'] === 0 && $item['value'] !== '' ? 'combobox-option--muted' : '',
        'title' => $item['title'],
    ], $alerts),
    'value' => $query->alert,
    'className' => 'combobox--flat',
    'neutralValue' => '',
    'checkmark' => true,
    'ariaLabel' => 'Alerts',
    'registryId' => 'ns-alerts',
]);
?>
<div id="ns-alerts" data-combo="<?= $alertCombo ?>" data-counts-url="<?= ViewEscape::escape($query->alertsUrl()) ?>"<?php if ($lazy) : ?> hx-get="<?= ViewEscape::escape($query->alertsUrl()) ?>" hx-trigger="load" hx-target="this" hx-swap="outerHTML"<?php endif; ?>></div>
