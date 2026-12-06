<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Config\SettingsPage;
use App\Web\Confirm\ConfirmLines;
use App\Web\Confirm\EmptiedTrash;
use App\Web\Presenters\SettingsPageBaseline;
use App\Web\Presenters\ViewEscape;

/**
 * The Trash settings page: the three knobs that govern the trash directory, above the
 * durable ledger of everything this app has put in it.
 *
 * It is on the settings shell (docs/SETTINGS_UI.md): one page form, a header
 * with Reset and Save and two sections across the full width. Each section is a partial
 * under `partials/settings/trash/`, and the keys
 * the settings section renders are declared on `SettingsPage::Trash`. The ledger is an
 * HTMX island inside the page form, so its filters stay out of the save baseline.
 *
 * Expected variables injected by the controller:
 *
 * @var list<\App\Web\Models\TrashLedgerEntry> $rows The first page of the ledger.
 * @var int $total
 * @var int $ledgerTotal
 * @var int $page
 * @var int $perPage
 * @var int $totalPages
 * @var int $retentionDays
 * @var string $search
 * @var string $state
 * @var string $source
 * @var string $task
 * @var list<array{value: string, label: string}> $taskOptions
 * @var string $trashDir The raw configured directory, '' when none is set.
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

/** @var string $search */
$search = Cast::toString($search ?? '');
/** @var string $state */
$state = Cast::toString($state ?? '');
/** @var string $source */
$source = Cast::toString($source ?? '');
$task = Cast::toString($task ?? '');
$taskOptions = $taskOptions ?? [['value' => '', 'label' => 'All Tasks']];
$trashDir = Cast::toString($trashDir ?? '');

require __DIR__ . '/../../partials/settings/_advanced.php';
/** @var callable(SettingsPage, bool): string $advancedToggle */
$showAdvancedSettings = (bool) ($showAdvancedSettings ?? false);

$ledgerDescription = 'Files Tabularr moved to the trash, and the copies its tasks keep there. A file another program put there is not listed.';

$shellSections = [
    'trash-settings' => ['title' => 'Trash Settings', 'icon' => Icon::DeleteItem->glyph(), 'description' => 'Where deleted and replaced files are kept, and when they are deleted for good.'],
    'trashed-files'  => ['title' => 'Trashed Files', 'icon' => Icon::DeleteItem, 'description' => $ledgerDescription],
];
require __DIR__ . '/../../partials/settings/_shell.php';
/** @var callable(string, string=): string $sectionHead */

$baseline = SettingsPageBaseline::build(SettingsPage::Trash->keys(), $values);
$pageDefaultsJson = ViewEscape::jsonAttribute($baseline['defaults']);
?>
<div class="settings-page settings-page--wide"<?= $showAdvancedSettings ? '' : ' data-hide-advanced' ?>>
    <form id="settings-trash-form" class="js-settings-form"
          hx-post="/settings/trash/save" hx-target="#settings-save-status" hx-swap="innerHTML"
          data-defaults="<?= $pageDefaultsJson ?>"
          data-settings-form-post="changed" method="post">
        <input type="hidden" name="_csrf" value="<?= $csrfEsc ?>">

        <header class="settings-action-bar" data-page-head>
            <div class="settings-header-text">
                <h1 class="settings-action-bar-title">Trash</h1>
                <p class="settings-header-sub">Where replaced and deleted files are kept, how long they stay, and what is in there now.</p>
            </div>
            <div class="settings-action-bar-actions">
                <?= $advancedToggle(SettingsPage::Trash, $showAdvancedSettings) ?>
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
            <?php include __DIR__ . '/../../partials/settings/trash/section-trash-settings.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/trash/section-trashed-files.php'; ?>
        </div>
    </form>
</div>

<script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>" type="application/json" id="confirm-lines"><?= ViewEscape::jsonElement([
    'emptyTrash' => ConfirmLines::of(EmptiedTrash::cases()),
]) ?></script>
