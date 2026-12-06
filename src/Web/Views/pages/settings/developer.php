<?php
declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\SearchField;
use App\Web\Presenters\ViewEscape;

/**
 * Read-only diagnostic inventory of registered settings and operational state.
 * Values with curated editors stay editable only on their owning settings page.
 *
 * It is drawn with the settings shell's vocabulary (docs/SETTINGS_UI.md) as a
 * wide page: a header with the search field, one section per group with the group's
 * count in its description, and the keys as rows, but it is not a settings form and the
 * contract's status table says so. `app/settings-developer` filters the rows by
 * `data-settings-search` and hides a group whose rows are all hidden.
 *
 * @var array<string, list<array{key: string, value: string, type: string, default: string, store: string, bounds: string}>> $settingGroups
 */
$settingGroups = $settingGroups ?? [];

// One section per group, keyed by a slug of its label so the id is stable.
$shellSections = [];
foreach ($settingGroups as $groupLabel => $items) {
    $slug = 'dev-' . trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower((string) $groupLabel)), '-');
    $shellSections[$slug] = [
            'title' => (string) $groupLabel,
            'icon' => $groupLabel === 'Internal State' ? Icon::DeveloperSettings : Icon::Options,
            'description' => CountFormatter::withNoun(count($items), 'key', 'keys') . '.',
    ];
}
require __DIR__ . '/../../partials/settings/_shell.php';
/** @var callable(string, string=): string $sectionHead */
?>

<div class="settings-page settings-page--wide settings-developer-page">
    <header class="settings-action-bar" data-page-head>
        <div class="settings-header-text">
            <h1 class="settings-action-bar-title">Developer</h1>
            <p class="settings-header-sub">Every registered setting and Tabularr's internal state, read-only.</p>
        </div>
        <div class="settings-action-bar-actions">
            <?= SearchField::open() ?>
                <input id="developer-settings-search" class="search-field-input" type="search"
                       placeholder="Search settings" aria-label="Search settings by key, category, store, or value"
                       autocomplete="off">
            <?= SearchField::close() ?>
            <a class="btn btn--ghost" href="/settings/developer/matcher-calibration">Matcher Calibration</a>
        </div>
    </header>

    <div class="settings-page-main" id="developer-settings-groups">
        <?php if ($settingGroups === []): ?>
            <p class="data-table-caption">No settings found yet.</p>
        <?php else: ?>
            <?php $slugs = array_keys($shellSections); ?>
            <?php foreach (array_values($settingGroups) as $index => $items): ?>
                <?php $slug = $slugs[$index]; ?>
                <section class="settings-section" id="<?= ViewEscape::escape($slug) ?>" data-settings-group>
                    <?= $sectionHead($slug) ?>
                    <div class="card">
                        <?php foreach ($items as $item): ?>
                            <?php
                            $searchText = strtolower(implode(' ', [
                                    $shellSections[$slug]['title'],
                                    $item['key'],
                                    $item['value'],
                                    $item['type'],
                                    $item['store'],
                            ]));
                            ?>
                            <div class="settings-row settings-developer-row"
                                 data-settings-search="<?= ViewEscape::escape($searchText) ?>">
                                <div class="settings-row-key">
                                    <strong><code><?= ViewEscape::escape($item['key']) ?></code></strong>
                                    <span class="settings-row-desc">
                                        <?= Badge::html($item['store'], BadgeTone::Muted) ?>
                                        Type: <?= ViewEscape::escape($item['type']) ?>
                                        <?php if ($item['default'] !== ''): ?> · Default:
                                            <code><?= ViewEscape::escape($item['default']) ?></code><?php endif; ?>
                                        <?php if ($item['bounds'] !== ''): ?> · Bounds: <?= ViewEscape::escape($item['bounds']) ?><?php endif; ?>
                                    </span>
                                </div>
                                <div class="settings-row-value settings-row-value--stack">
                                    <code class="settings-developer-value"><?= ViewEscape::escape($item['value'] !== '' ? $item['value'] : '—') ?></code>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endforeach; ?>
            <p class="data-table-caption" id="developer-settings-empty" hidden>No settings match this search.</p>
        <?php endif; ?>
    </div>
</div>
