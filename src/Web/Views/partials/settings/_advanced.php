<?php

declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Web\Config\SettingsPage;
use App\Web\Presenters\ToggleSwitch;

/**
 * Defines the helpers a settings page needs for the "Show Advanced" switch, in the
 * same `require`-a-partial-that-defines-closures shape as `partials/_path-display.php`.
 *
 * `$adv(string ...$keys): string` is the row marker. It returns ` data-advanced` when
 * every named key is flagged advanced in {@see SettingsRegistry}, `''` otherwise. Drop it
 * into the opening tag of the row (or section) that hosts those keys:
 *
 *     <div class="settings-row"<?= $adv('logging.retention_days') ?>>
 *
 * Keys must be written as literal quoted strings. `SettingsPageTest` reads the view
 * source to check the markers against the registry in both directions, so a constant or
 * a variable here renders fine and fails the suite. It is variadic because a few rows
 * host more than one key.
 *
 * A row that mixes an advanced key with a non-advanced one gets `''`, because the
 * alternative hides a control nobody marked advanced. `SettingsPageTest` catches the mix
 * rather than a runtime throw, since this file is analyzed by PHPStan like the rest of
 * `src/` and CODING_STANDARDS bans throwing outside bootstrap.
 *
 * `$advancedToggle(SettingsPage $page, bool $shown): string` is the switch itself, for the
 * first slot in `.settings-action-bar-actions`, where its caption reads before the track, with
 * or without a rail. It is an empty string for a page with no advanced keys, so removing the
 * last one retires the toggle instead of leaving a dead control. It is bound and persisted by `web/assets/js/app/settings-advanced.js`.
 *
 * `$advancedToggleHtml(bool $shown): string` renders the same switch unconditionally, for
 * a page that has no `SettingsPage` case to ask. Security has advanced rows outside that enum,
 * and Connections has advanced sections that hold no setting. The id, the CSS and the module
 * that binds it are shared, so the switch behaves identically there.
 *
 * The hiding is CSS-only. Advanced rows always render and always sit in the page form, so
 * a change to one is posted like any other. Removing them from the DOM would hide them
 * from the dirty tracker and from Reset, which then could neither send an edit nor restore
 * a default (see CODING_STANDARDS "Settings storage — one owner per key"). Reset, the
 * dirty tracker and the save allowlist therefore keep seeing every field, visible or not. One rule in
 * `settings.css` does the hiding, keyed on `data-hide-advanced` on the page's
 * `.settings-page` wrapper. A section whose every row is advanced carries the marker on
 * its `<section>`, because hidden rows do not hide their section.
 *
 * See docs/SETTINGS_UI.md "Show Advanced".
 */

/*
 * The switch's own state lives in `ui.show_advanced_settings`, which is not a
 * SettingsPage key. No page form owns it, so it stays out of every save allowlist, dirty
 * baseline and Reset map. It persists through the generic `/settings/save` endpoint
 * instead, like `schedules.run_missed_on_startup`, from `app/settings-advanced`, which is
 * where that key is spelled.
 */

$adv = static function (string ...$keys): string {
    $flagged = 0;
    foreach ($keys as $key) {
        if (SettingsRegistry::isAdvanced($key)) {
            $flagged++;
        }
    }

    return $flagged === count($keys) && $flagged > 0 ? ' data-advanced' : '';
};

$advancedToggleHtml = static function (bool $shown): string {
    /*
     * The checkbox carries no `name` and no hx-* attributes.
     *
     * No name: it sits inside the page's own <form>, and a named input there would join
     * the save payload and the `data-defaults` dirty baseline, so the Save button would
     * light up because the user looked at some settings. A nested <form>, as the
     * schedules page's self-saving row uses, is not an option either, because nested
     * forms are invalid HTML.
     *
     * No htmx: `hx-post` with `hx-vals` needs `hx-params="none"` to stop htmx posting the
     * enclosing form along with it, and in htmx 2.0.10 that filter eats the merged
     * hx-vals as well, so the save answers 400 "Missing key". The switch is bound by
     * `app/settings-advanced`, which flips the attribute the CSS reads and persists the
     * key through `postForm()`. The id below is how that module finds it, so keep the two
     * in step.
     */
    return ToggleSwitch::html(
        $shown,
        ['id' => 'show-advanced-toggle', 'aria-label' => 'Show advanced settings'],
        'Show Advanced',
        small: true,
        extra: 'switch--caption-first settings-advanced-toggle',
    );
};

$advancedToggle = static function (SettingsPage $page, bool $shown) use ($advancedToggleHtml): string {
    return $page->advancedKeys() === [] ? '' : $advancedToggleHtml($shown);
};
