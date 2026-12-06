<?php
declare(strict_types=1);

use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Web\Config\Icon;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * The Connections settings page: every media manager, subtitle manager, media server, encoder, and metadata
 * provider connection in one table with a group row per role. It is a page of things a person
 * adds, so it holds no setting of its own, and each connection saves in its own dialog.
 * {@see ConnectionTypeCatalog} owns the type list, and a view never restates it.
 *
 * It is on the settings shell as a wide page (docs/SETTINGS_UI.md): a header with Add
 * Connection, the sections across the whole width, no rail and no page form. The table is
 * `partials/settings/connections/table.php`, which every connection endpoint answers with
 * again, and the dialogs are the partials beside it. Library data is bootstrapped so the
 * script can refuse to delete a connection a library path still names. The sources' order and
 * which wrong matches in a media server are shown are on the Metadata page.
 *
 * Expected variables injected by the controller:
 *
 * @var array<int, array<string, mixed>> $libraries Every library with its paths.
 * @var array<int, array<string, mixed>> $connections The configured connections.
 * @var list<\App\Config\Model\MetadataSource> $metadata_precedence
 * @var array<string, int> $metadata_source_counts
 */

$libraries = is_array($libraries ?? null) ? $libraries : [];
$connections = is_array($connections ?? null) ? $connections : [];

$csrfToken = Cast::toString($_SESSION['_csrf_token'] ?? '');
$csrfEsc = ViewEscape::escape($csrfToken);

// The subtitle counts the connections by role.
// The line under the title counts the connections of each role, in the order of the families in
// the connection dialog, and a type no role claims counts as an encoder.
$byRole = array_fill_keys(array_map(static fn(ConnectionRole $role): string => $role->name, ConnectionRole::cases()), 0);
foreach ($connections as $conn) {
    $role = ConnectionRole::forType(strtolower(Cast::toString($conn['type'] ?? ''))) ?? ConnectionRole::Processing;
    $byRole[$role->name]++;
}
$count = static fn(int $n, string $one, string $many): string => CountFormatter::withNoun($n, $one, $many);
$subtitle = 'The services Tabularr talks to: named here, bound to library paths under Libraries, and given path mappings from the row actions.';
if ($connections !== []) {
    $parts = [$count(count($connections), 'connection', 'connections')];
    foreach (ConnectionRole::cases() as $role) {
        if ($byRole[$role->name] > 0) {
            $parts[] = $count($byRole[$role->name], strtolower($role->label()), strtolower($role->pluralLabel()));
        }
    }
    $total = array_shift($parts);
    $subtitle = $parts === [] ? $total : $total . ': ' . ListWords::joined($parts);
}

$shellSections = [
    'connections'       => ['title' => 'Connections', 'icon' => Icon::Connection->glyph(), 'description' => 'You choose which library paths use each media manager and media server on the ' . OptionName::html('Libraries') . ' page. You set the path mappings of a connection from the actions menu at the end of its row. Priority is the connection\'s place in ' . OptionName::html('Metadata Priority') . ' on the ' . OptionName::html('Metadata') . ' page, which also lists sources that are not connections, such as NFO files.'],
];
require __DIR__ . '/../../partials/settings/_shell.php';
/** @var callable(string, string=): string $sectionHead */
?>
<div class="settings-page settings-page--wide">
    <header class="settings-action-bar" data-page-head>
        <div class="settings-header-text">
            <h1 class="settings-action-bar-title">Connections</h1>
            <p class="settings-header-sub"><?= ViewEscape::escape($subtitle) ?></p>
        </div>
        <div class="settings-action-bar-actions">
            <button data-setting-key="connections.add" id="add-connection-btn" class="btn btn--primary" type="button">
                <i class="<?= Icon::AddItem->classes() ?>" aria-hidden="true"></i> Add Connection
            </button>
        </div>
    </header>

    <div class="settings-page-main">
        <?php include __DIR__ . '/../../partials/settings/connections/section-connections.php'; ?>
    </div>
</div>

<?php include __DIR__ . '/../../partials/settings/connections/connection-modal.php'; ?>
<?php include __DIR__ . '/../../partials/settings/connections/path-mapping-modal.php'; ?>

<?php include __DIR__ . '/../../partials/settings/connections/dialog-data.php'; ?>
<script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>">
    // The libraries let the script refuse to delete a connection a library path still names.
    window.__settingsBootstrap = {
        libraries: <?= ViewEscape::jsonScript($libraries) ?>,
        connections: <?= ViewEscape::jsonScript($connections) ?>,
    };
</script>
