<?php
declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Core\Events\EventDomain;
use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Config\SettingsPage;
use App\Web\Presenters\SettingsPageBaseline;
use App\Web\Presenters\ViewEscape;

/**
 * The Events settings page: the history of what the app did, filtered and paged in
 * place, and how long that history is kept.
 *
 * It is on the settings shell (docs/SETTINGS_UI.md): one page form, a header
 * with Reset and Save and two sections across the full width. Each section is a partial
 * under `partials/settings/events/`, and the one
 * key the page saves is declared on `SettingsPage::Events`. The history table is an
 * HTMX island inside the page form, so its filters stay out of the save baseline.
 *
 * Expected variables injected by the controller:
 *
 * @var list<\App\Core\Events\EventEntry> $rows The first page of events.
 * @var int $total
 * @var int $page
 * @var int $perPage
 * @var int $totalPages
 * @var string $minLevel The severity filter, which the `?level=` query keeps across a reload.
 * @var string $domain
 * @var string $search
 * @var bool $filtered
 * @var array<string, string> $values Stored values, keyed by setting.
 * @var array<string, array{type: string, category: string, default: string, min?: int, max?: int}> $defaults
 */

$values = $values ?? [];
$defaults = $defaults ?? [];
$csrfToken = Cast::toString($_SESSION['_csrf_token'] ?? '');
$csrfEsc = ViewEscape::escape($csrfToken);

$val = static fn(string $k) => $values[$k] ?? null;
$def = static fn(string $k) => $defaults[$k]['default'] ?? '';
$bound = static fn(string $k, string $which, string $absent = ''): int|string
    => isset($defaults[$k][$which])
        ? (int) $defaults[$k][$which]
        : ViewEscape::escape($absent);

/** @var string $minLevel */
$minLevel = Cast::toString($minLevel ?? 'info');
/** @var string $domain */
$domain = Cast::toString($domain ?? '');
/** @var string $search */
$search = Cast::toString($search ?? '');
/** @var int $perPage */
$perPage = Cast::toInt($perPage ?? SettingsRegistry::EVENTS_DEFAULT_PER_PAGE);

$levelOptions = [
    ['value' => 'info', 'label' => 'All'],
    ['value' => 'warning', 'label' => 'Warnings and Errors'],
    ['value' => 'error', 'label' => 'Errors'],
];
$domainOptions = [['value' => '', 'label' => 'All']];
foreach (EventDomain::cases() as $case) {
    $domainOptions[] = ['value' => $case->value, 'label' => $case->label()];
}

require __DIR__ . '/../../partials/settings/_advanced.php';
/** @var callable(SettingsPage, bool): string $advancedToggle */
$showAdvancedSettings = (bool) ($showAdvancedSettings ?? false);

$shellSections = [
    'history'   => ['title' => 'Event History', 'icon' => Icon::History, 'description' => 'Recent Tabularr activity, newest first, with repeats of one event collapsed into a row that carries a count.'],
    'retention' => ['title' => 'Retention', 'icon' => Icon::Archive->glyph(), 'description' => 'How long the history is kept.'],
];
require __DIR__ . '/../../partials/settings/_shell.php';
/** @var callable(string, string=): string $sectionHead */

$baseline = SettingsPageBaseline::build(SettingsPage::Events->keys(), $values);
$pageDefaultsJson = ViewEscape::jsonAttribute($baseline['defaults']);
?>
<div class="settings-page settings-page--wide"<?= $showAdvancedSettings ? '' : ' data-hide-advanced' ?>>
    <form id="settings-events-form" class="js-settings-form"
          hx-post="/settings/events/save" hx-target="#settings-save-status" hx-swap="innerHTML"
          data-defaults="<?= $pageDefaultsJson ?>"
          data-settings-form-post="changed" method="post">
        <input type="hidden" name="_csrf" value="<?= $csrfEsc ?>">

        <header class="settings-action-bar" data-page-head>
            <div class="settings-header-text">
                <h1 class="settings-action-bar-title">Events</h1>
                <p class="settings-header-sub">What Tabularr did, newest first, and how long the history is kept.</p>
            </div>
            <div class="settings-action-bar-actions">
                <?= $advancedToggle(SettingsPage::Events, $showAdvancedSettings) ?>
                <button id="settings-reset-btn" type="button" class="btn btn--ghost"
                        data-action-enter="settings.preview-defaults" data-action-leave="settings.restore-defaults"
                        data-action="settings.commit-defaults"<?= $baseline['allAtDefaults'] ? ' disabled' : '' ?>>
                    <i class="<?= Icon::Reset->classes() ?>" aria-hidden="true"></i> Reset Defaults
                </button>
                <button id="settings-save-btn" type="submit" class="btn btn--primary" disabled>
                    <i class="<?= Icon::Save->classes() ?>" aria-hidden="true"></i> Save
                </button>
                <span id="settings-save-status" class="settings-save-status" role="status" aria-live="polite"></span>
            </div>
        </header>

        <div class="settings-page-main">
            <?php include __DIR__ . '/../../partials/settings/events/section-history.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/events/section-retention.php'; ?>
        </div>
    </form>
</div>
