<?php
declare(strict_types=1);

/**
 * The kind picker: two pages a dialog shows ahead of its form when the first choice decides
 * the rest. Page 1 holds one card per kind, and each kind's page holds its services as tiles.
 * Every card and tile is a button, and `app/kind-picker` turns the pages and reports the
 * chosen service. A kind's page is rendered once and hidden, so an edit can still find the
 * tile of a saved service for the dialog's header.
 *
 * The including view sets `$kindPickerId`, the root's id, `$kindPickerLead`, the line above
 * the cards, and `$kindPickerKinds`. Each kind carries its plural name, its singular name,
 * the title its page gives the dialog, the line saying what it does, and its services. A
 * service's logo is a logo key, such as `plex`, or '' for its initials. A service with no logo
 * of its own, such as a custom trigger source, may name an icon's classes to show in place of
 * initials.
 *
 * `$kindPickerFill`, for a dialog whose kinds hold a few services each, spreads a kind's tiles
 * across the whole width in equal columns with larger logos.
 *
 * `$kindPickerRows`, for a list as long as the task types', draws each kind's services as
 * rows with their descriptions, the cards in two columns with the kind's own icon and its
 * count, and a search above the cards over every service. `$kindPickerNouns` names one
 * service and several in the search's count, such as ['task', 'tasks'].
 */

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\Logo;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SearchField;
use App\Web\Presenters\ViewEscape;

$kindPickerId = Cast::toString($kindPickerId ?? '');
$kindPickerLead = Cast::toString($kindPickerLead ?? '');
/** @var list<array{key: string, name: string, singular: string, title: string, line: string, icon?: string, services: list<array{value: string, label: string, note: string, logo: string, icon?: string, description?: string, search?: string}>}> $kindPickerKinds */
$kindPickerKinds ??= [];
$kindPickerRows = (bool) ($kindPickerRows ?? false);
$kindPickerFill = (bool) ($kindPickerFill ?? false);
/** @var array{0: string, 1: string} $kindPickerNouns */
$kindPickerNouns ??= ['service', 'services'];

/**
 * A service's logo, else its icon, else its initials on an accent square, at 48px, or at
 * `--sm` or `--head` size. The initials are the label's capitals when it has two or more, as
 * in FileFlows, and else its first two letters, as in Unmanic.
 */
$kindPickerLogo = static function (string $label, string $logo, string $icon, string $size = ''): string {
    $classes = match ($size) {
        'sm' => 'kind-picker-logo kind-picker-logo--sm',
        'head' => 'kind-picker-logo kind-picker-logo--head',
        default => 'kind-picker-logo',
    };
    if (Logo::exists($logo)) {
        return Logo::html($logo, class: $classes);
    }
    if ($icon !== '') {
        return '<span class="' . $classes . ' kind-picker-logo--icon" aria-hidden="true"><i class="' . ViewEscape::escape($icon) . '"></i></span>';
    }
    $capitals = preg_replace('/[^A-Z]/', '', $label) ?? '';
    $initials = strlen($capitals) >= 2 ? substr($capitals, 0, 2) : ucfirst(strtolower(substr($label, 0, 2)));

    return '<span class="' . $classes . ' kind-picker-logo--initials" aria-hidden="true">' . ViewEscape::escape($initials) . '</span>';
};

/**
 * A service as a row: its icon, its name and its description. In the search results it also
 * carries its kind, the text the search matches and its kind's name. The text the search matches
 * holds the service's search words too, such as a task's search terms, which nobody sees.
 */
$kindPickerRow = static function (string $value, string $label, string $icon, string $description, string $kindKey = '', string $kindName = '', string $search = ''): string {
    $found = $kindKey === '' ? '' : ' data-kind="' . ViewEscape::escape($kindKey) . '"'
        . ' data-search="' . ViewEscape::escape(mb_strtolower(trim($label . ' ' . $description . ' ' . $kindName . ' ' . $search))) . '" hidden';
    $kindBadge = $kindName === '' ? '' : Badge::html($kindName, BadgeTone::Muted, small: true, extra: 'service-row__kind');
    $arrow = Icon::Forward->html('service-row__arrow');

    return '<button type="button" class="service-row" data-service="' . ViewEscape::escape($value) . '"'
        . ' data-service-label="' . ViewEscape::escape($label) . '"'
        . ' data-service-icon="' . ViewEscape::escape($icon) . '"' . $found . '>'
        . '<span class="icon-tile icon-tile--sm" aria-hidden="true"><i class="' . ViewEscape::escape($icon) . '"></i></span>'
        . '<span class="service-row__text"><span class="service-row__name">' . ViewEscape::escape($label) . '</span>'
        . '<span class="service-row__desc">' . OptionName::marked($description) . '</span></span>'
        . $kindBadge . $arrow
        . '</button>';
};
?>
<div class="kind-picker<?= $kindPickerRows ? ' kind-picker--rows' : '' ?><?= $kindPickerFill ? ' kind-picker--fill' : '' ?>" id="<?= ViewEscape::escape($kindPickerId) ?>" data-kind-picker hidden>
    <div class="kind-picker__page" data-kind-picker-page="">
        <p class="modal-description"><?= ViewEscape::escape($kindPickerLead) ?></p>
        <?php if ($kindPickerRows): ?>
            <?= SearchField::open(fill: true, extra: 'kind-picker__search') ?>
                <input type="search" class="search-field-input" data-kind-picker-search
                       placeholder="Search <?= ViewEscape::escape($kindPickerNouns[1]) ?>…" autocomplete="off"
                       aria-label="Search <?= ViewEscape::escape($kindPickerNouns[1]) ?>">
            <?= SearchField::close() ?>
        <?php endif; ?>
        <div class="kind-picker__cards<?= $kindPickerRows ? ' kind-picker__cards--columns' : '' ?>">
            <?php foreach ($kindPickerKinds as $kind): ?>
                <button type="button" class="kind-card" data-kind="<?= ViewEscape::escape($kind['key']) ?>">
                    <span class="kind-card__logos">
                        <?php if (($kind['icon'] ?? '') !== ''): ?>
                            <?= $kindPickerLogo($kind['name'], '', $kind['icon'] ?? '', 'head') ?>
                        <?php else: ?>
                            <?php foreach ($kind['services'] as $service): ?>
                                <?= $kindPickerLogo($service['label'], $service['logo'], $service['icon'] ?? '', 'sm') ?>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </span>
                    <span class="kind-card__text">
                        <span class="kind-card__name"><?= ViewEscape::name($kind['name']) ?><?php if ($kindPickerRows): ?><?= Badge::html((string) count($kind['services']), BadgeTone::Muted, small: true, extra: 'kind-card__count') ?><?php endif; ?></span>
                        <span class="kind-card__line"><?= ViewEscape::escape($kind['line']) ?></span>
                    </span>
                    <?= Icon::Forward->html('kind-card__arrow') ?>
                </button>
            <?php endforeach; ?>
        </div>
        <?php if ($kindPickerRows): ?>
            <?php // Every service once more, hidden until the search matches it.?>
            <div class="kind-picker__results" data-kind-picker-results
                 data-noun-one="<?= ViewEscape::escape($kindPickerNouns[0]) ?>"
                 data-noun-many="<?= ViewEscape::escape($kindPickerNouns[1]) ?>" hidden>
                <p class="kind-picker__found" role="status" data-kind-picker-found></p>
                <div class="kind-picker__rows">
                    <?php foreach ($kindPickerKinds as $kind): ?>
                        <?php foreach ($kind['services'] as $service): ?>
                            <?= $kindPickerRow($service['value'], $service['label'], $service['icon'] ?? '', $service['description'] ?? '', $kind['key'], $kind['singular'], $service['search'] ?? '') ?>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>
    <?php foreach ($kindPickerKinds as $kind): ?>
        <div class="kind-picker__page" data-kind-picker-page="<?= ViewEscape::escape($kind['key']) ?>"
             data-kind-title="<?= ViewEscape::escape($kind['title']) ?>"
             data-kind-label="<?= ViewEscape::escape($kind['singular']) ?>" hidden>
            <p class="modal-description"><?= ViewEscape::escape($kind['line']) ?></p>
            <?php if ($kindPickerRows): ?>
                <div class="kind-picker__rows">
                    <?php foreach ($kind['services'] as $service): ?>
                        <?= $kindPickerRow($service['value'], $service['label'], $service['icon'] ?? '', $service['description'] ?? '') ?>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="kind-picker__tiles">
                    <?php foreach ($kind['services'] as $service): ?>
                        <button type="button" class="service-tile"
                                data-service="<?= ViewEscape::escape($service['value']) ?>"
                                data-service-label="<?= ViewEscape::escape($service['label']) ?>">
                            <?= $kindPickerLogo($service['label'], $service['logo'], $service['icon'] ?? '') ?>
                            <span class="service-tile__name"><?= ViewEscape::escape($service['label']) ?></span>
                            <?php if ($service['note'] !== ''): ?>
                                <span class="service-tile__note"><?= OptionName::marked($service['note']) ?></span>
                            <?php endif; ?>
                        </button>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
</div>
