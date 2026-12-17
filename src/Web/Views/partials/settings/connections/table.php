<?php
declare(strict_types=1);

/**
 * The connections table of the Connections settings page: one table with a group row
 * per role, rendered on the page and returned as the swap target of every connection
 * endpoint in ConnectionsController.
 *
 * A row is `.connection-row[data-connection-id]` and its name `.connection-row-name`
 * carries the `data-conn-*` the edit dialog opens from, which are the hooks
 * `app/settings-connections` reads, kept from the card layout the page had before the
 * shell. The row never carries the API key, only whether one is stored. A user can
 * request one stored key explicitly from the edit dialog.
 *
 * @var array<int, array{
 *     id?: string, name?: string, type?: string, enabled?: bool, address?: string,
 *     port?: int, ssl?: bool, base_url?: string, has_api_key?: bool, key_from_sign_in?: bool, web_url?: string,
 *     path_mappings?: list<array<string, string>>, scan_requests?: string, details_kept?: string, allowed_changes?: list<string>,
 *     follows?: array<string, string>
 * }> $connections
 * @var array<int, array<string, mixed>> $libraries Every library with its paths, for the Bound To column.
 * @var bool $libraries_unread Whether the library paths could not be read, so the Bound To column cannot say what is bound.
 * @var list<MetadataSource> $metadata_precedence The effective metadata priority order, so a row can state its rank.
 * @var array<string, ConnectionOutage> $connection_outages Each connection the monitor holds unavailable, by id.
 * @var array{deleting?: list<ConnectionDataClear>, clearing?: array<string, ConnectionDataClear>, server_changed?: list<string>, missing?: list<MissingConnection>} $connection_data_states The connections whose data is being deleted, the ones that answer as another server, and the ones missing from config.json.
 * @var list<string> $rescan_types The media manager types that can rescan a whole library, which the row offers a library rescan for.
 *
 * @internal \App\Core\Utils\DateFormatter|null $dateFormatter is a template global.
 */

use App\Config\Model\MetadataSource;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionFolderTimes;
use App\Connections\Registry\ConnectionDataClear;
use App\Connections\Registry\ConnectionOutage;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\DetailsKept;
use App\Connections\Registry\FolderWatchStatus;
use App\Connections\Registry\MissingConnection;
use App\Connections\Registry\ScanRequests;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\SettingsPath;
use App\Core\Utils\TitleCase;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\ConnectionDataText;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ServiceMark;
use App\Web\Presenters\StateDot;
use App\Web\Presenters\StateDotTone;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

$connections = is_array($connections ?? null) ? $connections : [];
$libraries = is_array($libraries ?? null) ? $libraries : [];
// A library list that did not read leaves every count empty, so the Bound To cell says that it
// could not read the paths, as a Not checked row on the Status page does, rather than Not bound.
$librariesUnread = ($libraries_unread ?? false) === true;
/** @var list<MetadataSource> $metadataPrecedence */
$metadataPrecedence = is_array($metadata_precedence ?? null) ? $metadata_precedence : [];
/** @var array<string, int> $metadataCounts */
$metadataCounts = is_array($metadata_source_counts ?? null) ? $metadata_source_counts : [];
// A rank is the place Metadata Priority shows, so it counts only the sources listed there.
$listedSources = MetadataSource::listed($metadataPrecedence, $metadataCounts);
// The Priority link opens the Metadata Priority section, and its setting key shows the section
// while Show Advanced is off, because the section is an advanced one.
$priorityHref = AppLink::url(SettingsDestination::Metadata, 'metadata.source_precedence', 'metadata-priority');
/** @var array<string, ConnectionOutage> $outages */
$outages = is_array($connection_outages ?? null) ? $connection_outages : [];
/** @var list<string> $rescanTypes */
$rescanTypes = is_array($rescan_types ?? null) ? $rescan_types : [];
/** @var array{deleting: list<ConnectionDataClear>, clearing: array<string, ConnectionDataClear>, server_changed: list<string>, missing: list<MissingConnection>} $dataStates */
$dataStates = [...['deleting' => [], 'clearing' => [], 'server_changed' => [], 'missing' => []], ...(is_array($connection_data_states ?? null) ? $connection_data_states : [])];
$dateFormatter = $dateFormatter ?? null;
/** @var array<string, \App\Connections\Registry\FolderWatchStatus> $folder_watch_statuses */
$folder_watch_statuses = $folder_watch_statuses ?? [];
/** @var \App\Core\Utils\DateFormatter|null $dateFormatter */

$count = static fn(int $n, string $one, string $many): string => CountFormatter::withNoun($n, $one, $many);

/** The roles, in the order Add Connection lists them, with the types each one holds. */
$roles = [
    'managers'   => ['title' => TitleCase::apply(ConnectionRole::MediaManager->pluralLabel()), 'types' => ConnectionRole::MediaManager->types()],
    'servers'    => ['title' => TitleCase::apply(ConnectionRole::MediaServer->pluralLabel()), 'types' => ConnectionRole::MediaServer->types()],
    'providers'  => ['title' => TitleCase::apply(ConnectionRole::MetadataProvider->pluralLabel()), 'types' => ConnectionRole::MetadataProvider->types()],
    'subtitles'  => ['title' => TitleCase::apply(ConnectionRole::SubtitleManager->pluralLabel()), 'types' => ConnectionRole::SubtitleManager->types()],
    'processing' => ['title' => TitleCase::apply(ConnectionRole::Processing->pluralLabel()), 'types' => ConnectionRole::Processing->types()],
];
/** The service's logo, or a letter tile when it ships none, from the one list of services with a logo. */
$mark = static fn(string $type): string => ServiceMark::html($type);

// What each connection is bound to, from the library paths: a manager owns the paths
// that name it, and a media server serves the paths that list it.
$boundPaths = [];
foreach ($libraries as $library) {
    foreach (is_array($library['paths'] ?? null) ? $library['paths'] : [] as $path) {
        if (!is_array($path)) {
            continue;
        }
        $manager = Cast::toString($path['connection_config_key'] ?? '');
        if ($manager !== '') {
            $boundPaths[$manager] = ($boundPaths[$manager] ?? 0) + 1;
        }
        foreach ((array) ($path['media_servers'] ?? []) as $serverKey) {
            $serverKey = trim(Cast::toString($serverKey));
            if ($serverKey !== '') {
                $boundPaths[$serverKey] = ($boundPaths[$serverKey] ?? 0) + 1;
            }
        }
    }
}
/** The name of each connection, by id, which names what a subtitle manager follows. */
$connectionNames = [];
foreach ($connections as $named) {
    $connectionNames[Cast::toString($named['id'] ?? '')] = Cast::toString($named['name'] ?? '');
}
/**
 * The media manager connections a subtitle manager follows, by name, in the order of the kinds,
 * which its Bound To cell lists because it binds to no path. A key that names no connection is
 * left out.
 *
 * @return list<string>
 */
$followedNames = static fn(string $type, mixed $follows): array => array_values(array_filter(array_map(
    static fn(string $key): string => $connectionNames[$key] ?? '',
    array_values(Connection::followsFrom($follows, $type)),
), static fn(string $name): bool => $name !== ''));
/**
 * The Bound To cell of one connection, which is the path count and nothing else. A processing
 * service, a metadata provider, or a subtitle manager binds to no path, so its count is empty.
 *
 * It named the library as well while a connection held paths from exactly one, so the
 * column said "1 path in German Movies" on one row and "2 paths" on the next. The count
 * is the number this column is for, and the Libraries page is where a path's library is.
 */
$boundTo = static function (string $id, string $type) use ($boundPaths, $count, $roles): string {
    if (in_array($type, $roles['processing']['types'], true) || in_array($type, $roles['providers']['types'], true) || in_array($type, $roles['subtitles']['types'], true)) {
        return '';
    }
    $paths = $boundPaths[$id] ?? 0;

    return $paths === 0 ? '' : $count($paths, 'path', 'paths');
};

$rowsByRole = [];
foreach ($connections as $index => $conn) {
    $type = strtolower(Cast::toString($conn['type'] ?? ''));
    foreach ($roles as $role => $spec) {
        if (in_array($type, $spec['types'], true)) {
            $rowsByRole[$role][] = [$index, $conn];
            continue 2;
        }
    }
    $rowsByRole['processing'][] = [$index, $conn];
}
/** The deleted connections whose data a task is still deleting, by role. They take no action. */
$deletingByRole = [];
foreach ($dataStates['deleting'] as $clear) {
    foreach ($roles as $role => $spec) {
        if (in_array($clear->type, $spec['types'], true)) {
            $deletingByRole[$role][] = $clear;
        }
    }
}
/** The connections config.json lost, whose data waits for Add Again or Clear Data, by role. */
$missingByRole = [];
foreach ($dataStates['missing'] as $missing) {
    foreach ($roles as $role => $spec) {
        if (in_array($missing->connection->type, $spec['types'], true)) {
            $missingByRole[$role][] = $missing;
        }
    }
}
$missingActions = ViewEscape::jsonAttribute([
    'icon'          => Icon::MoreActions->classes(),
    'closeOnSelect' => true,
    'checkmark'     => false,
    'options'       => [
        ['value' => 'add-again', 'label' => 'Add Again', 'icon' => Icon::AddItem->classes()],
        ['value' => 'clear-data', 'label' => 'Clear Data', 'optClass' => 'menu-item--danger', 'icon' => 'fa-solid fa-eraser', 'separator' => true],
    ],
]);
?>
<?php if ($connections === [] && $deletingByRole === [] && $missingByRole === []): ?>
    <p class="data-table-caption">No connection yet. Add one and bind it to a library path under <?= OptionName::html('Libraries') ?>.</p>
<?php else: ?>
    <table class="data-table data-table--share data-table--lg data-table--inset data-table--grouped">
        <thead>
        <tr>
            <th>Connection</th>
            <th>Address</th>
            <th class="settings-col-wide">Bound To</th>
            <th class="data-table__fit settings-col-wide">Mappings</th>
            <th class="data-table__fit settings-col-standard data-table__center">Update</th>
            <th class="data-table__fit settings-col-wide data-table__center">Priority</th>
            <th class="data-table__fit">Status</th>
            <th class="data-table__actions"></th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($roles as $role => $spec):
            if (($rowsByRole[$role] ?? []) === [] && ($deletingByRole[$role] ?? []) === [] && ($missingByRole[$role] ?? []) === []) {
                continue;
            } ?>
            <?php // The group row spans the table, because it names the rows under it rather
            // than filling their columns.?>
            <tr class="data-table__group">
                <th scope="colgroup" colspan="8"><?= ViewEscape::name($spec['title']) ?></th>
            </tr>
            <?php foreach ($rowsByRole[$role] ?? [] as [$index, $conn]):
                $id = Cast::toString($conn['id'] ?? '');
                $name = Cast::toString($conn['name'] ?? $conn['id'] ?? '');
                $type = strtolower(Cast::toString($conn['type'] ?? ''));
                $enabled = (bool) ($conn['enabled'] ?? true);
                $address = Cast::toString($conn['address'] ?? '');
                // One source for the fill-in port, so the row and ConfigNormalizer cannot disagree.
                $port = Cast::toInt($conn['port'] ?? 0) ?: (ConnectionTypeCatalog::defaultPort($type) ?? 8989);
                $ssl = (bool) ($conn['ssl'] ?? false);
                $baseUrl = Cast::toString($conn['base_url'] ?? '');
                $webUrl = Cast::toString($conn['web_url'] ?? '');
                $hasApiKey = ($conn['has_api_key'] ?? false) === true;
                $keyFromSignIn = ($conn['key_from_sign_in'] ?? false) === true;
                $isMediaServer = ConnectionRole::forType($type) === ConnectionRole::MediaServer;
                $supportsScanRequests = ConnectionTypeCatalog::supportsScanRequests($type);
                $scanRequests = ScanRequests::tryFrom(Cast::toString($conn['scan_requests'] ?? '')) ?? ConnectionTypeCatalog::scanRequestsDefault($type);
                $allowedChanges = ConnectionChange::listFrom($conn['allowed_changes'] ?? null, $type);
                $folderWatch = $folder_watch_statuses[$id] ?? FolderWatchStatus::Unknown;
                $watchTip = $isMediaServer ? $folderWatch->tip($scanRequests) : '';
                $scheme = $ssl ? 'https' : 'http';
                $basePath = $baseUrl !== '' ? '/' . ltrim($baseUrl, '/') : '';
                $fixedBaseUrl = ConnectionTypeCatalog::fixedBaseUrl($type);
                $url = $fixedBaseUrl ?? "{$scheme}://{$address}:{$port}{$basePath}";
                $mappings = is_array($conn['path_mappings'] ?? null) ? count($conn['path_mappings']) : 0;
                // The row states this connection's rank in the metadata priority list rather
                // than whether it is the preferred source. A rank is true no matter how many
                // connections share a source. Tdarr contributes no metadata, so it gets nothing.
                // The hover names the row's service, because one source covers Sonarr, Radarr
                // and Lidarr.
                $metadataSource = MetadataSource::forConnectionType($type);
                $metadataIndex = $metadataSource !== null ? array_search($metadataSource, $listedSources, true) : false;
                $boundText = $boundTo($id, $type);
                $followsKinds = ConnectionTypeCatalog::followsKinds($type);
                $followed = $followsKinds === [] ? [] : $followedNames($type, $conn['follows'] ?? null);
                // While a task clears its data, the connection takes no action and no edit.
                $clearing = $dataStates['clearing'][$id] ?? null;
                $serverChanged = in_array($id, $dataStates['server_changed'], true);
                $options = [['value' => 'edit', 'label' => 'Edit Connection', 'icon' => Icon::EditItem->classes()]];
                // A fixed internet API reports no paths, so it has nothing to map.
                if ($fixedBaseUrl === null) {
                    $options[] = ['value' => 'path-mappings', 'label' => 'Manage Path Mappings', 'icon' => Icon::PathMapping->classes(), 'separator' => true];
                }
                // A whole-library rescan is offered for a type whose module lists a library
                // rescan. The label names the library's kind.
                $rescanned = ConnectionTypes::find($type)?->libraryKind?->pluralNoun() ?? 'titles';
                if ($enabled && in_array($type, $rescanTypes, true)) {
                    $options[] = ['value' => 'rescan', 'label' => 'Rescan All ' . TitleCase::apply($rescanned), 'icon' => Icon::Rescan->classes(), 'separator' => true];
                }
                // A subtitle manager's data is what it reported of each download, which the New
                // Subtitles page needs and which nothing reads again, so only Delete clears it.
                if (!in_array($type, $roles['processing']['types'], true) && !in_array($type, $roles['subtitles']['types'], true)) {
                    $options[] = ['value' => 'clear-data', 'label' => 'Clear Data', 'optClass' => 'menu-item--danger', 'icon' => 'fa-solid fa-eraser', 'separator' => true];
                }
                if (ConnectionRole::forType($type) === ConnectionRole::MediaServer) {
                    $options[] = ['value' => 'forget-server', 'label' => 'Forget Earlier Server', 'optClass' => 'menu-item--danger', 'icon' => 'fa-solid fa-eraser'];
                }
                $options[] = ['value' => 'delete', 'label' => 'Delete Connection', 'optClass' => 'menu-item--danger', 'icon' => Icon::DeleteItem->classes()];
                // The menu is the complete inventory of what can be done to a connection; the
                // Edit icon beside it and the Mappings column's link are shortcuts. Delete sits
                // last, behind a separator, furthest from where the pointer enters the menu.
                $actions = ViewEscape::jsonAttribute([
                    'icon'          => Icon::MoreActions->classes(),
                    'closeOnSelect' => true,
                    'checkmark'     => false,
                    'options'       => $options,
                ]);
                ?>
                <tr class="connection-row<?= $enabled && $clearing === null ? '' : ' is-disabled' ?>"<?= $serverChanged ? ' data-conn-server-changed' : '' ?> data-connection-index="<?= (int) $index ?>" data-connection-id="<?= ViewEscape::escape($id) ?>">
                    <td class="connections-list-identity">
                        <span class="connection-identity">
                            <?= $mark($type) ?>
                            <span class="connection-identity-text">
                                <span class="connection-row-name"
                                      data-conn-id="<?= ViewEscape::escape($id) ?>"
                                      data-conn-name="<?= ViewEscape::escape($name) ?>"
                                      data-conn-type="<?= ViewEscape::escape($type) ?>"
                                      data-conn-rescan-noun="<?= ViewEscape::escape($rescanned) ?>"
                                      data-conn-enabled="<?= $enabled ? '1' : '0' ?>"
                                      data-conn-address="<?= ViewEscape::escape($address) ?>"
                                      data-conn-port="<?= (int) $port ?>"
                                      data-conn-ssl="<?= $ssl ? '1' : '0' ?>"
                                      data-conn-base-url="<?= ViewEscape::escape($baseUrl) ?>"
                                      data-conn-web-url="<?= ViewEscape::escape($webUrl) ?>"
                                      data-conn-has-api-key="<?= $hasApiKey ? '1' : '0' ?>"
                                      data-conn-key-from-sign-in="<?= $keyFromSignIn ? '1' : '0' ?>"
                                      <?php if ($supportsScanRequests): ?>
                                      data-conn-scan-requests="<?= ViewEscape::escape($scanRequests->value) ?>"
                                      <?php endif; ?>
                                      <?php if (ConnectionTypeCatalog::keepsDetails($type)): ?>
                                      data-conn-details-kept="<?= ViewEscape::escape(DetailsKept::fromStored($conn['details_kept'] ?? null)->value) ?>"
                                      <?php endif; ?>
                                      <?php if (ConnectionTypeCatalog::setsFolderTimes($type)): ?>
                                      data-conn-folder-times="<?= ($conn[ConnectionFolderTimes::FIELD] ?? true) === false ? '0' : '1' ?>"
                                      <?php endif; ?>
                                      <?php if ($followsKinds !== []): ?>
                                      data-conn-follows="<?= ViewEscape::jsonAttribute((object) Connection::followsFrom($conn['follows'] ?? null, $type)) ?>"
                                      <?php endif; ?>
                                      <?php if ($allowedChanges !== []): ?>
                                      data-conn-allowed-changes="<?= ViewEscape::escape(implode(' ', array_map(static fn(ConnectionChange $change): string => $change->value, $allowedChanges))) ?>"
                                      <?php endif; ?>
                                      <?php if ($isMediaServer): ?>
                                      data-conn-watches-folders="<?= ViewEscape::escape($folderWatch->value) ?>"
                                      <?php endif; ?>
                                      data-tooltip="Edit Connection"><?= ViewEscape::name($name) ?></span>
                                <span class="connection-identity-type"><?= ViewEscape::escape(ConnectionTypeCatalog::label($type)) ?></span>
                            </span>
                        </span>
                    </td>
                    <td class="data-table__fill connections-list-address">
                        <span class="connection-address data-table__line data-table__mono"<?= ValueTitle::attribute($url) ?>><?= ViewEscape::escape($url) ?></span>
                        <?php if ($webUrl !== ''): ?>
                            <span class="connection-address-web" data-tooltip="Opened in a browser at <?= ViewEscape::escape($webUrl) ?>"><?= Icon::ConnectionWebUrl->html() ?> <?= ViewEscape::escape($webUrl) ?></span>
                        <?php endif; ?>
                    </td>
                    <td class="settings-col-wide data-table__muted connections-list-bound">
                        <?php if ($boundText !== ''): ?>
                            <?= ViewEscape::escape($boundText) ?>
                        <?php elseif ($followed !== []): ?>
                            <span class="connections-list-follows" data-tooltip="<?= ViewEscape::escape('Follows ' . ListWords::joined($followed)) ?>">
                                <?php foreach ($followed as $followedName): ?>
                                <span class="connections-list-follows__name"><?= ViewEscape::name($followedName) ?></span>
                                <?php endforeach; ?>
                            </span>
                        <?php elseif ($followsKinds !== [] && Connection::followsFrom($conn['follows'] ?? null, $type) === []): ?>
                            <?php // A subtitle manager that leaves every kind to its own settings follows what they name, which a test fills in.?>
                            <?= ViewEscape::escape('As set in ' . ConnectionTypeCatalog::label($type)) ?>
                        <?php elseif (in_array($type, $roles['processing']['types'], true) || $fixedBaseUrl !== null || $followsKinds !== []): ?>
                            <span class="data-table__none">—</span>
                        <?php elseif ($librariesUnread): ?>
                            <span data-tooltip="<?= ViewEscape::escape('Tabularr could not read the library paths. The ' . SettingsPath::Events->value . ' page shows why.') ?>"><?= Icon::StatusNotChecked->html() ?> Could not read</span>
                        <?php else: ?>
                            <span class="data-table__none">Not bound</span>
                        <?php endif; ?>
                    </td>
                    <td class="data-table__fit settings-col-wide">
                        <?php if ($fixedBaseUrl !== null): ?>
                            <span class="data-table__none">—</span>
                        <?php else: ?>
                            <button type="button" class="connection-mappings-link" data-manage-path-mappings data-tooltip="Manage the path mappings of this connection">
                                <span data-path-mapping-summary><?= $mappings === 0 ? 'None' : ViewEscape::escape($count($mappings, 'rule', 'rules')) ?></span>
                            </button>
                        <?php endif; ?>
                    </td>
                    <td class="data-table__fit settings-col-standard data-table__center">
                        <?php if ($supportsScanRequests): ?>
                            <?php // A server that misses changes says so in a muted line under the
                            // choice, rather than in a row of its own under the connection.?>
                            <span class="data-table__line" data-tooltip="Scan requests"><?= ViewEscape::escape($scanRequests->label()) ?></span>
                            <?php if ($watchTip !== ''): ?>
                                <span class="data-table__line data-table__muted" role="note" tabindex="0" data-tooltip="<?= ViewEscape::escape($watchTip) ?>"><span class="connection-update-note"><?= ViewEscape::escape($folderWatch->note($scanRequests)) ?></span></span>
                            <?php endif; ?>
                        <?php else: ?>
                            <span class="data-table__none">—</span>
                        <?php endif; ?>
                    </td>
                    <td class="data-table__fit settings-col-wide data-table__center">
                        <?php if (is_int($metadataIndex)): ?>
                            <a class="connection-rank" href="<?= ViewEscape::escape($priorityHref) ?>" data-tooltip="<?= ViewEscape::escape(ConnectionTypeCatalog::label($type)) ?> is #<?= (int) $metadataIndex + 1 ?> in Metadata Priority on <?= ViewEscape::escape(SettingsPath::Metadata->value) ?>, where you change the order.">#<?= (int) $metadataIndex + 1 ?></a>
                        <?php else: ?>
                            <span class="data-table__none">—</span>
                        <?php endif; ?>
                    </td>
                    <td class="data-table__fit">
                        <?php if ($clearing !== null): ?>
                            <?= Badge::html('Clearing ' . $clearing->percent() . '%', BadgeTone::Accent, attributes: ['data-connection-clearing' => '']) ?>
                        <?php elseif ($enabled && isset($outages[$id])): ?>
                            <?php // The monitor's confirmed state, which Settings → Status reports too. Badge::html()
                            // draws only the live dot, so the warning dot is placed by hand. The title is why.?>
                            <span class="data-table__line" data-connection-unavailable<?= $outages[$id]->failure !== '' ? ' data-tooltip="' . ViewEscape::escape($outages[$id]->failure) . '"' : '' ?>><?= Badge::open(BadgeTone::Warning) . StateDot::html(StateDotTone::Warning) ?>Unavailable<?= Badge::close() ?></span>
                            <?php if ($dateFormatter !== null): ?>
                                <span class="data-table__line data-table__muted">Since <?= $dateFormatter->eventHtml($outages[$id]->since) ?></span>
                            <?php endif; ?>
                        <?php elseif ($enabled): ?>
                            <?= Badge::html('Enabled', BadgeTone::Accent, dot: true) ?>
                        <?php else: ?>
                            <?= Badge::html('Disabled', BadgeTone::Muted) ?>
                        <?php endif; ?>
                        <?php if ($serverChanged && $clearing === null): ?>
                            <span class="data-table__line"><button type="button" class="connection-mappings-link" data-connection-server-changed data-tooltip="Another server answers here. Nothing syncs or changes until you choose."><?= Badge::html('Paused', BadgeTone::Warning) ?></button></span>
                            <span class="data-table__line data-table__muted" data-connection-paused>Waits for Clear Data or Keep Data</span>
                        <?php endif; ?>
                    </td>
                    <td class="data-table__actions">
                        <?php if ($clearing === null): ?>
                        <button type="button" class="btn btn--sm btn--ghost btn--icon" data-connection-edit data-tooltip="Edit Connection" aria-label="Edit Connection"><i class="<?= Icon::EditItem->classes() ?>" aria-hidden="true"></i></button>
                        <div id="connection-actions-<?= (int) $index ?>" class="connection-actions-combo"
                             data-tooltip="More actions for this connection"
                             data-connection-actions="<?= $actions ?>"></div>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php foreach ($missingByRole[$role] ?? [] as $missing):
                $lost = $missing->connection;
                $holds = (new ConnectionDataText($lost, $missing->counts))->holds();
                ?>
                <tr class="connection-row" data-connection-missing data-connection-id="<?= ViewEscape::escape($missing->configKey) ?>">
                    <td class="connections-list-identity">
                        <span class="connection-identity">
                            <?= $mark($lost->type) ?>
                            <span class="connection-identity-text">
                                <span data-missing-name
                                      data-conn-id="<?= ViewEscape::escape($missing->originalKey()) ?>"
                                      data-conn-name="<?= ViewEscape::escape($lost->name) ?>"
                                      data-conn-type="<?= ViewEscape::escape($lost->type) ?>"
                                      data-conn-enabled="<?= $lost->enabled ? '1' : '0' ?>"
                                      data-conn-address="<?= ViewEscape::escape($lost->address) ?>"
                                      data-conn-port="<?= (int) $lost->port ?>"
                                      data-conn-ssl="<?= $lost->ssl ? '1' : '0' ?>"
                                      data-conn-base-url="<?= ViewEscape::escape($lost->baseUrl) ?>"
                                      data-conn-web-url="<?= ViewEscape::escape($lost->webUrl) ?>"><?= ViewEscape::name($lost->name) ?></span>
                                <span class="connection-identity-type"><?= ViewEscape::escape(ConnectionTypeCatalog::label($lost->type)) ?></span>
                            </span>
                        </span>
                    </td>
                    <td class="data-table__fill data-table__wrap data-table__muted">Missing from config.json, so it is not used.<?= $holds === '' ? '' : ' Tabularr keeps what it supplied: ' . ViewEscape::escape($holds) . '.' ?></td>
                    <td class="settings-col-wide"></td>
                    <td class="settings-col-wide"></td>
                    <td class="settings-col-standard"></td>
                    <td class="settings-col-wide"></td>
                    <td class="data-table__fit"><?= Badge::html('Missing', BadgeTone::Warning) ?></td>
                    <td class="data-table__actions">
                        <div id="missing-connection-actions-<?= (int) $missing->connectionId ?>" class="connection-actions-combo"
                             data-tooltip="More actions for this connection"
                             data-connection-actions="<?= $missingActions ?>"></div>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php foreach ($deletingByRole[$role] ?? [] as $clear): ?>
                <tr class="is-disabled">
                    <td class="connections-list-identity">
                        <span class="connection-identity">
                            <?= $mark($clear->type) ?>
                            <span class="connection-identity-text">
                                <span><?= ViewEscape::name($clear->name) ?></span>
                                <span class="connection-identity-type"><?= ViewEscape::escape(ConnectionTypeCatalog::label($clear->type)) ?></span>
                            </span>
                        </span>
                    </td>
                    <td class="data-table__fill"></td>
                    <td class="settings-col-wide"></td>
                    <td class="settings-col-wide"></td>
                    <td class="settings-col-standard"></td>
                    <td class="settings-col-wide"></td>
                    <td class="data-table__fit"><?= Badge::html('Deleting ' . $clear->percent() . '%', BadgeTone::Accent, attributes: ['data-connection-clearing' => '']) ?></td>
                    <td class="data-table__actions"></td>
                </tr>
            <?php endforeach; ?>
        <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>
<?php $scanExampleTypes = array_values(array_map(static fn(array $connection): string => Cast::toString($connection['type'] ?? ''), $connections)); ?>
<?php include __DIR__ . '/scan-example.php'; ?>
