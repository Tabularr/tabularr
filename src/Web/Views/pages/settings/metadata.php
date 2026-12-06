<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Config\SettingsPage;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SettingsPageBaseline;
use App\Web\Presenters\ViewEscape;

/**
 * The Metadata settings page: the order the sources of a title's details are asked in, the
 * fields that have an order of their own, what the metadata providers answer in, how Tabularr
 * matches a title and which wrong matches in a media server Metadata Matches shows, and the Plex
 * metadata provider.
 *
 * It is on the settings shell as a wide page with a page form (docs/SETTINGS_UI.md), so every
 * change waits for Save in the header, which writes the settings `SettingsPage::Metadata`
 * declares and the orders that changed in one request. Two things still act at once and say so:
 * the Tabularr Metadata Provider switch, and the buttons of the Custom Metadata Provider for Plex section and its dialog.
 * Metadata Priority, Field Order, and Custom Metadata Provider for Plex are advanced sections, which the
 * Show advanced switch in the header hides. The partials are under `partials/settings/metadata/`.
 *
 * Expected variables injected by the controller:
 *
 * @var array<string, string> $values Stored values of the page's settings, keyed by setting.
 * @var list<\App\Config\Model\MetadataSource> $metadata_precedence
 * @var array<string, int> $metadata_source_counts
 * @var bool $showAdvancedSettings Stored state of the Show advanced switch.
 * @var bool $plexProviderOn Whether the Tabularr Metadata Provider answers.
 */

$csrf = Cast::toString($_SESSION['_csrf_token'] ?? '');
$csrfEsc = ViewEscape::escape($csrf);
$values = is_array($values ?? null) ? $values : [];

require __DIR__ . '/../../partials/settings/_advanced.php';
/** @var callable(SettingsPage, bool): string $advancedToggle */
$showAdvancedSettings = (bool) ($showAdvancedSettings ?? false);

$baseline = SettingsPageBaseline::build(SettingsPage::Metadata->keys(), $values);
$pageDefaultsJson = ViewEscape::jsonAttribute($baseline['defaults']);

$shellSections = [
    'metadata-priority' => ['title' => 'Metadata Priority', 'icon' => Icon::Workspace->glyph(), 'description' => 'The source at the top comes first. For each field, the first source that has a value supplies it, and the sources below fill in what it leaves empty. A new order waits for ' . OptionName::html('Save') . ', and Rebuild Title Metadata then brings it to every title in the background. A source with no connection is not listed.', 'tag' => 'Advanced', 'advanced' => true],
    'field-order' => ['title' => 'Field Order', 'icon' => Icon::MetadataFieldOrder->glyph(), 'description' => 'These fields take their value from an order of their own instead of ' . OptionName::html('Metadata Priority') . ', because a different source answers them better, as each field says. Opening a field lets you change its order, and a new order waits for ' . OptionName::html('Save') . '.', 'tag' => 'Advanced', 'advanced' => true],
    'metadata-providers' => ['title' => 'Metadata Providers', 'icon' => Icon::MetadataProviderSettings->glyph(), 'description' => 'The language and the country that TMDB and TVDB answer in, and whether a title uses the name it was released under.'],
    'title-matching' => ['title' => 'Title Matching', 'icon' => Icon::ReviewMatches, 'description' => 'These settings choose how Tabularr matches each title to its record on TVDB and TMDB, and which wrong matches in a media server the Metadata Matches page lists. They do not choose which source Tabularr prefers for a title\'s details, which ' . OptionName::html('Metadata Priority') . ' chooses.'],
    'plex-provider' => ['title' => 'Custom Metadata Provider for Plex', 'icon' => 'fa-server', 'description' => 'With the Tabularr Metadata Provider, Plex gets what Tabularr shows of your TV shows and movies, except the text that TVDB gave without your own key, and Tabularr fills in what Plex has no text for, such as an episode Plex cannot match. Plex Series and Plex Movie stay the primary providers and keep all they have.', 'tag' => 'Advanced', 'advanced' => true, 'experimental' => true],
];
require __DIR__ . '/../../partials/settings/_shell.php';
/** @var callable(string, string=): string $sectionHead */
?>
<div class="settings-page settings-page--wide"<?= $showAdvancedSettings ? '' : ' data-hide-advanced' ?>>
    <form id="settings-metadata-form" class="js-settings-form"
          hx-post="/settings/metadata/save" hx-target="#settings-save-status" hx-swap="innerHTML"
          data-defaults="<?= $pageDefaultsJson ?>"
          data-settings-form-post="changed" method="post">
        <input type="hidden" name="_csrf" value="<?= $csrfEsc ?>">

        <header class="settings-action-bar" data-page-head>
            <div class="settings-header-text">
                <h1 class="settings-action-bar-title">Metadata</h1>
                <p class="settings-header-sub">Where a title's details come from. The connections that supply them are on the <?= AppLink::html(SettingsDestination::Connections) ?> page.</p>
            </div>
            <div class="settings-action-bar-actions">
                <?= $advancedToggle(SettingsPage::Metadata, $showAdvancedSettings) ?>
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
            <?php include __DIR__ . '/../../partials/settings/metadata/section-metadata-priority.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/metadata/section-field-order.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/metadata/section-metadata-providers.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/metadata/section-title-matching.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/metadata/section-plex-provider.php'; ?>
        </div>
    </form>
</div>


<?php include __DIR__ . '/../../partials/settings/metadata/plex-provider-modal.php'; ?>
