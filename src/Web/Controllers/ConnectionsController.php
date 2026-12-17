<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\Loading\ConfigNormalizer;
use App\Config\Registry\ProviderAvailability;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionFolderTimes;
use App\Connections\Registry\ConnectionHealthLedger;
use App\Connections\Registry\ConnectionOutage;
use App\Connections\Registry\ConnectionProbe;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTarget;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\DetailsKept;
use App\Connections\Registry\MissingConnection;
use App\Connections\Registry\MissingConnections;
use App\Connections\Registry\ScanRequests;
use App\Connections\Registry\SignIn\ConnectionPasswordSignInRegistry;
use App\Connections\Registry\SignIn\ConnectionSignInRegistry;
use App\Connections\Registry\WebUrlIdentityVerdict;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\Services\LibraryConfigSyncService;
use App\Library\Statistics\LibraryStatisticsCache;
use App\MediaManager\MediaManagerFilenameLayoutSources;
use App\MediaManager\MediaManagerLibraryRescans;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerFollowsRegistry;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\System\ConnectionDataClearLauncher;
use App\Web\Config\Icon;
use App\Web\Http\CheckboxValue;
use App\Web\Http\JsonResponseHeader;
use App\Web\Http\QueuedReadEvent;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\ConnectionDataStates;
use App\Web\Services\ConnectionFirstFill;
use App\Web\Services\ConnectionSignInSessions;
use App\Web\Services\MediaServerFolderCheck;
use App\Web\Services\ProviderDetailsChange;
use App\Web\Services\WebUrlIdentityProbe;
use App\Web\Services\WebUrlValidator;
use App\Web\Templating\ViewRenderer;

/**
 * The Connections settings page, and the dialog that adds, edits, tests and deletes a
 * connection.
 */
final class ConnectionsController
{
    /** The query parameter that opens one connection's dialog on Settings → Connections. */
    public const string OPEN_PARAMETER = 'edit_connection';

    public function __construct(
        private readonly LibraryRepository                     $libraryRepository,
        private readonly ViewRenderer                          $viewRenderer,
        private readonly ResultHandler                         $resultHandler,
        private readonly LibraryConfigSyncService              $libraryConfigSyncService,
        private readonly ConnectionProbe                       $connectionProbe,
        private readonly LoggerInterface                        $logger,
        private readonly ConnectionRegistry                    $connectionRegistry,
        private readonly \App\Realtime\Mercure\MercureSettings $mercureSettings,
        private readonly MetadataSourcePrecedence              $metadataSourcePrecedence,
        private readonly WebUrlIdentityProbe                   $webUrlIdentityProbe,
        private readonly ProviderAvailability                  $providerAvailability,
        private readonly ConnectionHealthLedger                $connectionHealthLedger,
        private readonly MediaManagerFilenameLayoutSources     $layoutSources,
        private readonly MediaManagerLibraryRescans            $libraryRescans,
        private readonly \App\MediaServer\FolderWatchStatusStore $folderWatchStatus,
        private readonly MediaServerFolderCheck                $mediaServerFolderCheck,
        private readonly ConnectionFirstFill                   $connectionFirstFill,
        private readonly ConnectionSignInSessions              $signInSessions,
        private readonly ConnectionSignInRegistry              $signInRegistry,
        private readonly ConnectionPasswordSignInRegistry      $passwordSignIns,
        private readonly ConnectionDataStates                  $dataStates,
        private readonly ConnectionDataClearLauncher           $dataClearLauncher,
        private readonly MissingConnections                    $missingConnections,
        private readonly ProviderDetailsChange                 $detailsChange,
        private readonly SubtitleManagerFollowsRegistry        $subtitleManagerFollows,
        private readonly LibraryStatisticsCache                $libraryStatisticsCache,
        private readonly \App\Web\Setup\ConnectionStartingPermissions $startingPermissions,
    ) {}

    public function connections(Request $request): Response
    {
        $result = $this->libraryRepository->listLibrariesWithPaths()->log($this->resultHandler, __METHOD__);
        $libraries = [];
        if ($result->isSuccess()) {
            $libraries = $result->getValue();
        }

        $payload = [
            'libraries'              => $libraries,
            'libraries_unread'       => $result->isFailure(),
            'connections'            => array_map(Connection::browserArrayOf(...), $this->connectionArrays()),
            'folder_watch_statuses'  => $this->folderWatchStatus->statuses(),
            'connection_outages'     => $this->outages(),
            'rescan_types'           => $this->libraryRescans->types(),
            'connection_data_states' => $this->dataStates->states(),
            'metadata_precedence'    => $this->metadataSourcePrecedence->resolve(),
            'metadata_source_counts' => $this->providerAvailability->counts(),
            'connection_sign_ins'    => $this->signInRegistry->dialogChoices(),
            'connection_login_types' => $this->passwordSignIns->types(),
            'startingChanges'        => $this->startingPermissions->onValues(),
        ];

        $content = $this->viewRenderer->render('pages/settings/connections.php', $payload);
        $html = $this->viewRenderer->render('layout.php', [
            'pageTitle'  => 'Connection Settings',
            'activeNav'  => 'connections',
            'contentHtml'    => $content,
            'mercureUrl' => $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem()]),
        ]);

        return Response::html($html);
    }


    /**
     * Upsert a single connection and return the re-rendered list partial.
     *
     * POST /settings/connections/upsert
     *
     * A save that queues a full read says so in {@see QueuedReadEvent}, which the page shows.
     * A new media server's answer also carries an `HX-Trigger` naming it, which turns the
     * dialog to its Library paths step.
     *
     * @return Response  HTML partial on success; JSON error on validation failure.
     */
    public function upsertConnection(Request $request): Response
    {
        $body = self::withFixedAddress($request->getBodyParams());

        $id = trim(Cast::toString($body['id'] ?? ''));
        $name = trim(Cast::toString($body['name'] ?? $id));
        $type = strtolower(trim(Cast::toString($body['type'] ?? '')));
        // It is read as a value rather than as presence. An unchecked checkbox posts
        // nothing, so `?? true` makes unchecking Enabled and saving turn the connection back
        // on, leaving no way through this dialog to disable one. The form posts a hidden
        // "0" alongside each box, and this reads whatever arrived.
        $enabled = CheckboxValue::from($body['enabled'] ?? null, true);
        $address = Cast::toString($body['address'] ?? '');
        $port = Cast::toInt($body['port'] ?? 0);
        $ssl = CheckboxValue::from($body['ssl'] ?? null, false);
        $baseUrl = Cast::toString($body['base_url'] ?? '');
        $webUrl = trim(Cast::toString($body['web_url'] ?? ''));
        // The dialog opens with the key field empty even when a key is stored, so a blank
        // field is "keep what you have" and only the Remove control clears one.
        $apiKey = $this->resolveApiKey($body);
        $scanRequests = ScanRequests::tryFrom(Cast::toString($body['scan_requests'] ?? ''))
            ?? ConnectionTypeCatalog::scanRequestsDefault($type);
        $changeOptions = ConnectionTypeCatalog::supportsScanRequests($type)
            ? ['scan_requests' => $scanRequests->value] : [];

        // Before the ID check, because a new connection's ID is its folded name and a blank
        // name posts a blank ID.
        if (self::foldName($name) === '') {
            return $this->nameRefusal('Enter a name.', 'blank name id=' . $id);
        }

        if ($id === '' || (ConnectionTypeCatalog::fixedBaseUrl($type) === null && ($address === '' || $port < 1))) {
            $this->logger->notice('upsertConnection missing required fields', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Connection ID, address, and port are required.'], 400);
        }

        if (ConfigNormalizer::sanitizeKey($id) !== $id) {
            $this->logger->notice('upsertConnection invalid connection ID id=' . $id, LogCategory::forClass(self::class));
            return Response::json([
                'ok'    => false,
                'error' => 'Connection ID must use lowercase letters, numbers, underscores, dots, or hyphens, with no spaces.',
            ], 400);
        }

        // The dialog opens with no type chosen, so an absent type is a real submission and
        // is refused rather than becoming Sonarr. A connection stamped with the wrong type
        // cannot be corrected afterwards, because the type is immutable below.
        if (!in_array($type, array_column(ConnectionTypeCatalog::all(), 'value'), true)) {
            $this->logger->notice('upsertConnection unknown or missing type type=' . $type, LogCategory::forClass(self::class));
            return Response::json([
                'ok'    => false,
                'error' => $type === '' ? 'Choose a connection type.' : 'Unknown connection type: ' . $type,
            ], 400);
        }

        $webUrlProblem = WebUrlValidator::problemWith($webUrl);
        if ($webUrlProblem !== null) {
            $this->logger->notice('upsertConnection invalid web URL url=' . UrlRedactor::redact($webUrl), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => $webUrlProblem], 400);
        }

        $connections = $this->connectionArrays();
        $isNew = true;
        $missing = null;
        // The connection as it was stored before this save, whose key a new sign-in may replace.
        $earlier = null;

        // Find existing connection by previous id (or current id for existing edits)
        $searchId = $body['_prev_id'] ?? $body['_orig_id'] ?? $id;
        foreach ($connections as $index => $c) {
            if (Cast::toString($c['id'] ?? '') === Cast::toString($searchId ?? '')) {
                $isNew = false;
                $earlier = $c;

                // A connection's type is immutable after creation. See docs/MEDIA_SERVERS.md
                // "The satellite tables". The satellites denormalize `service`
                // onto every row they write and each sync service hardwires its own
                // literal, so a connection that changed type leaves rows stamped with the
                // old service, invisible to the new one's connection-scoped sweeps and so
                // never cleaned up or refreshed. Re-typing means delete and recreate.
                $existingType = Cast::toString($c['type'] ?? '');
                if ($existingType !== '' && $existingType !== $type) {
                    $this->logger->notice('upsertConnection type change rejected id=' . $id
                        . ' from=' . $existingType . ' to=' . $type, LogCategory::forClass(self::class));
                    return Response::json([
                        'ok'    => false,
                        'error' => 'A connection type cannot be changed after it is created. Delete this connection and add a new one.',
                    ], 400);
                }

                // A rename keeps the ID, so nothing would collide, but two rows of one name
                // cannot be told apart in the table, the priority list or a title's links.
                $conflict = $this->nameConflict($connections, $index, $id, $name, $type);
                if ($conflict !== null) {
                    return $conflict;
                }
                $connections[$index] = [
                    'id'       => $id,
                    'name'     => $name,
                    'type'     => $type,
                    'enabled'  => $enabled,
                    'address'  => $address,
                    'port'     => $port,
                    'ssl'      => $ssl,
                    'base_url' => $baseUrl,
                    'web_url'  => $webUrl,
                    'api_key'  => $apiKey,
                    ...$changeOptions,
                    ...self::detailsKept($body, $type, $c['details_kept'] ?? null),
                    ...self::folderTimes($body, $type, $c[ConnectionFolderTimes::FIELD] ?? null),
                    ...self::allowedChanges($body, $type, $c['allowed_changes'] ?? null),
                    ...self::follows($body, $type, $c['follows'] ?? null),
                    // This is carried rather than re-read from the form. The dialog has no
                    // mapping fields, because they live in their own modal, and a rebuilt
                    // row drops every key it does not name. Without this line, renaming a
                    // connection deletes its path mappings, which is the loss that keeping
                    // them in a store the connection does not travel with also causes.
                    'path_mappings' => $c['path_mappings'] ?? [],
                    // The record of a key a sign-in created, and of the device that sign-in
                    // registered, stays while the connection keeps that key, and goes when
                    // another key takes its place.
                    ...(Connection::isSignedInKey($apiKey, $c['signed_in_key_sha256'] ?? '') && $apiKey === $c['api_key']
                        ? ['signed_in_key_sha256' => $c['signed_in_key_sha256'] ?? '', ...(($c['signed_in_device'] ?? '') !== '' ? ['signed_in_device' => $c['signed_in_device']] : [])] : []),
                ];
                break;
            }
        }

        if ($isNew) {
            $missing = $this->missingAddedAgain(Cast::toString($body['_missing_key'] ?? ''), $name, $type);
            // Its own key when config.json has it free. A key another service took stays there, and
            // the missing connection takes the new one.
            if ($missing !== null && !in_array($missing->originalKey(), array_column($connections, 'id'), true)) {
                $id = $missing->originalKey();
                $missing = null;
            } elseif ($missing !== null && $missing->configKey === $missing->originalKey()) {
                $missing = null;
            }
            $conflict = $this->nameConflict($connections, null, $id, $name, $type);
            if ($conflict !== null) {
                return $conflict;
            }
            $connections[] = [
                'id'      => $id, 'name' => $name, 'type' => $type,
                'enabled' => $enabled, 'address' => $address, 'port' => $port,
                'ssl'     => $ssl, 'base_url' => $baseUrl, 'web_url' => $webUrl, 'api_key' => $apiKey,
                ...$changeOptions,
                ...self::detailsKept($body, $type, null),
                ...self::folderTimes($body, $type, null),
                // A new connection starts with the permissions setup's Choices for Every Connection saved.
                ...self::allowedChanges($body, $type, array_map(static fn(ConnectionChange $change): string => $change->value, $this->startingPermissions->onFor($type))),
                ...self::follows($body, $type, null),
            ];
        }

        // A sign-in that creates its key at save does so only now, once nothing above refused
        // the save, and the key is deleted again when the save itself is refused.
        $created = $this->keyCreatedAtSave($body, $type)->log($this->resultHandler, __METHOD__);
        if ($created->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($created)], 400);
        }
        $createdKey = $created->getValue();
        // A key a sign-in on an account site granted is recorded with the device that sign-in
        // registered, so a later sign-in can remove that device.
        $grantedDevice = $this->grantedDevice($body, $apiKey);
        if ($grantedDevice !== '') {
            foreach ($connections as $index => $connection) {
                if ($connection['id'] === $id) {
                    $connections[$index]['signed_in_key_sha256'] = Connection::signedInKeyRecord($apiKey);
                    $connections[$index]['signed_in_device'] = $grantedDevice;
                }
            }
        }
        if ($createdKey !== '') {
            foreach ($connections as $index => $connection) {
                if ($connection['id'] === $id) {
                    $connections[$index]['api_key'] = $createdKey;
                    $connections[$index]['signed_in_key_sha256'] = Connection::signedInKeyRecord($createdKey);
                }
            }
        }

        // The save revives the row that holds the id, so a missing connection takes it just before.
        if ($missing !== null) {
            $taken = $this->missingConnections->takeKey($missing, $id)->log($this->resultHandler, __METHOD__);
            if ($taken->isFailure() || !$taken->getValue()) {
                $this->discardCreatedKey($body, $createdKey);

                return $this->nameRefusal('Choose another name. This one belonged to another connection, so the data of ' . $missing->connection->name . ' cannot go with it.', 'missing key not taken id=' . $id);
            }
        }
        $servingBefore = $this->connectionFirstFill->beforeSave();
        $result = $this->libraryConfigSyncService->saveConnections($connections)->asAnswer()
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice('upsertConnection saveConnections failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            $this->discardCreatedKey($body, $createdKey);
            if ($missing !== null) {
                $this->missingConnections->takeKey($missing, $missing->configKey)->log($this->resultHandler, __METHOD__);
            }
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }
        // A missing connection that is added again serves its library paths once they are synced.
        $this->libraryConfigSyncService->syncFromConfigIfNeeded()->log($this->resultHandler, __METHOD__);
        // A connection turned on or off, or a missing one added again, left its titles waiting for
        // a merge, which the bracket queues, with no request to any connection.
        $queued = $this->connectionFirstFill->afterSave($servingBefore);
        // The library statistics count a source only while its connection is in use, so a switch
        // that changed leaves them stale, as a change of the enrichment rules on Scanning does.
        if ($earlier !== null && CheckboxValue::from($earlier['enabled'] ?? null, true) !== $enabled) {
            $this->libraryStatisticsCache->markAllStale()->log($this->resultHandler, __METHOD__);
        }
        // The new key is stored, so the earlier one may go, while the session that created the
        // new key is still signed in to delete it.
        $earlierKey = $earlier !== null && $createdKey !== ''
            ? $this->deleteEarlierSignedInKey($body, $earlier, $connections, $name, $type)
            : null;
        $earlierKey ??= $earlier !== null && $grantedDevice !== ''
            ? $this->removeEarlierSignedInDevice($body, $earlier, $connections, $name, $type, $grantedDevice)
            : null;
        // The key is stored now, so the session no longer needs to hold it, and the device its
        // sign-in registered stays, because the connection records it.
        $this->signInSessions->forgetGrant(trim(Cast::toString($body['api_key_grant'] ?? '')), saved: true);
        // An edit that changed Details to Keep fetches the details over the spread, or queues their deletion.
        $detailsSaid = $earlier !== null && ConnectionTypeCatalog::keepsDetails($type)
            ? $this->detailsChange->afterSave(
                DetailsKept::fromStored($earlier['details_kept'] ?? null),
                DetailsKept::fromStored(self::detailsKept($body, $type, $earlier['details_kept'] ?? null)['details_kept'] ?? null),
                $id,
                $name,
            )
            : [];

        $layoutSource = $this->layoutSources->forType($type);
        if ($enabled && $layoutSource !== null) {
            $layoutSource->pullIfAutomatic($type)->log($this->resultHandler, __METHOD__);
        }

        $libraries = [];
        $libsResult = $this->libraryRepository->listLibrariesWithPaths()->log($this->resultHandler, __METHOD__);
        if ($libsResult->isSuccess()) {
            $libraries = $libsResult->getValue();
        }
        $events = QueuedReadEvent::of(
            $name . ($isNew ? ' is added' : ' is saved'),
            $queued,
            ConnectionRole::forType($type) === ConnectionRole::MetadataProvider ? QueuedReadEvent::FETCH_PROVIDER : QueuedReadEvent::READ_LIBRARIES,
            [...($earlierKey === null ? [] : [$earlierKey['said']]), ...$detailsSaid],
            $earlierKey['warns'] ?? false,
        );
        $response = Response::html($this->connectionListHtml($connections, $libsResult->isSuccess() ? $libraries : null));
        if (!$isNew || ConnectionRole::forType($type) !== ConnectionRole::MediaServer || self::servesAPath($libraries, $id)) {
            return $events === [] ? $response : JsonResponseHeader::apply($response, $events, $this->logger);
        }

        // A new media server joins no library path by itself, so the dialog goes on to its
        // Library paths step, which {@see libraryPaths()} fills. An edit never gets here, and
        // neither does one added again whose paths still name it.
        return JsonResponseHeader::apply($response, ['connection-library-paths' => ['id' => $id], ...$events], $this->logger);
    }

    /**
     * The library paths a new media server may join, each with what the server's folders say
     * about it.
     *
     * POST /settings/connections/library-paths
     *
     * The connection dialog asks after it saves a new media server, and checks the paths the
     * server holds or holds part of. The server is asked once for every path, and a server that
     * does not answer leaves every path `unknown` with its reason rather than failing.
     */
    public function libraryPaths(Request $request): Response
    {
        $id = trim($request->getStringInput('id'));
        $connection = $this->connectionRegistry->getConnection($id);
        if ($connection === null || ConnectionRole::forType($connection->type) !== ConnectionRole::MediaServer) {
            $this->logger->notice('libraryPaths unknown media server id=' . $id, LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'No media server has this ID.'], 404);
        }

        $librariesResult = $this->libraryRepository->listLibrariesWithPaths()->log($this->resultHandler, __METHOD__);
        if ($librariesResult->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($librariesResult)], 500);
        }
        $libraryNames = [];
        foreach ($librariesResult->getValue() as $library) {
            foreach ((array) ($library['paths'] ?? []) as $path) {
                $libraryNames[Cast::toString(is_array($path) ? ($path['path'] ?? '') : '')] = Cast::toString($library['name'] ?? '');
            }
        }
        unset($libraryNames['']);

        $result = $this->mediaServerFolderCheck->forConnection($connection, array_map('strval', array_keys($libraryNames)))
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 500);
        }

        $paths = [];
        foreach ($result->getValue() as $entry) {
            $paths[] = [...$entry, 'library' => $libraryNames[$entry['path']] ?? ''];
        }

        return Response::json(['ok' => true, 'id' => $connection->id, 'paths' => $paths]);
    }

    /**
     * Adds a media server to the library paths checked in its Library paths step, and returns
     * the re-rendered list.
     *
     * POST /settings/connections/library-paths/add
     *
     * Every checked path is written in one config.json save, so the step changes all of them or
     * none. Skip posts nothing, which is how it leaves every path as it was.
     */
    public function addToLibraryPaths(Request $request): Response
    {
        $body = $request->getBodyParams();
        $id = trim(Cast::toString($body['id'] ?? ''));
        $paths = [];
        $rawPaths = $body['paths'] ?? [];
        foreach (is_array($rawPaths) ? $rawPaths : [$rawPaths] as $rawPath) {
            $path = trim(Cast::toString($rawPath));
            if ($path !== '') {
                $paths[] = $path;
            }
        }

        $servingBefore = $this->connectionFirstFill->beforeSave();
        $result = $this->libraryConfigSyncService->addMediaServerToPaths($id, $paths)->asAnswer()->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice('addToLibraryPaths refused id=' . $id . ' error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }
        $queued = $this->connectionFirstFill->afterSave($servingBefore);

        $libraries = [];
        $librariesResult = $this->libraryRepository->listLibrariesWithPaths()->log($this->resultHandler, __METHOD__);
        if ($librariesResult->isSuccess()) {
            $libraries = $librariesResult->getValue();
        }
        $connections = $this->connectionArrays();
        $name = array_column($connections, 'name', 'id')[$id] ?? $id;
        $response = Response::html($this->connectionListHtml($connections, $librariesResult->isSuccess() ? $libraries : null));
        $events = QueuedReadEvent::of(Cast::toString($name) . ' is added', $queued, QueuedReadEvent::READ_LIBRARIES);

        return $events === [] ? $response : JsonResponseHeader::apply($response, $events, $this->logger);
    }

    /**
     * How many rows a TMDB or TheTVDB connection keeps in its Details group, and the sentence the
     * dialog asks with before a save turns its Details to Keep to Standard.
     *
     * GET /settings/connections/details-rows
     */
    public function detailsRows(Request $request): Response
    {
        $connection = $this->connectionRegistry->getConnection(trim($request->getStringQuery('id')));
        if ($connection === null || !ConnectionTypeCatalog::keepsDetails($connection->type)) {
            $this->logger->notice('detailsRows no TMDB or TVDB connection id=' . trim($request->getStringQuery('id')), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'No TMDB or TVDB connection has this ID.'], 404);
        }
        $rows = $this->detailsChange->keptRows($connection->id)->log($this->resultHandler, __METHOD__);
        if ($rows->isFailure()) {
            return Response::json(['ok' => false, 'error' => 'The details could not be counted. The log says why.'], 500);
        }

        return Response::json(['ok' => true, 'rows' => $rows->getValue(), 'message' => ProviderDetailsChange::deletionSentence($connection, $rows->getValue())]);
    }

    /**
     * Return one stored connection key after an explicit request from its edit dialog.
     *
     * POST /settings/connections/reveal-key
     */
    public function revealConnectionKey(Request $request): Response
    {
        $body = $request->getBodyParams();
        if (trim(Cast::toString($body['api_key_grant'] ?? '')) !== '') {
            if ($this->grantHoldsSignIn($body)) {
                $this->logger->notice('revealConnectionKey grant holds a sign-in whose key the save creates', LogCategory::forClass(self::class));
                return Response::json(['ok' => false, 'error' => 'The key is created when you save the connection, so there is none to show yet.'], 404);
            }
            $granted = $this->grantedKey($body);
            if ($granted === null) {
                $this->logger->notice('revealConnectionKey grant expired or names another address', LogCategory::forClass(self::class));
                return Response::json(['ok' => false, 'error' => 'The sign-in key has expired or belongs to another address. Sign in again.'], 404);
            }

            return Response::json(['ok' => true, 'api_key' => $granted]);
        }

        $id = trim($request->getStringInput('id'));
        if ($id === '') {
            $this->logger->notice('revealConnectionKey missing connection ID', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Connection ID is required.'], 400);
        }

        foreach ($this->connectionArrays() as $connection) {
            if (Cast::toString($connection['id'] ?? '') !== $id) {
                continue;
            }

            $apiKey = Cast::toString($connection['api_key'] ?? '');
            if ($apiKey === '') {
                $this->logger->notice('revealConnectionKey connection has no key id=' . $id, LogCategory::forClass(self::class));
                return Response::json(['ok' => false, 'error' => 'This connection has no stored API key.'], 404);
            }

            return Response::json(['ok' => true, 'id' => $id, 'api_key' => $apiKey]);
        }

        $this->logger->notice('revealConnectionKey unknown connection id=' . $id, LogCategory::forClass(self::class));
        return Response::json(['ok' => false, 'error' => 'No such connection.'], 404);
    }

    /**
     * Report, while the user types, whether a connection's Web URL is one a browser could
     * follow.
     *
     * POST /settings/connections/validate-web-url
     *
     * It runs the {@see WebUrlValidator} the save runs, so the dialog cannot invite a
     * value the save then refuses, which is the mistake the Libraries page's path field
     * makes and the reason its docblock says so at length. This reports only, and the save
     * is the enforcement.
     */
    public function validateWebUrl(Request $request): Response
    {
        // Released before the probe below, which talks to a server this app does not
        // control. This is a POST, so the kernel's own release, which covers GET and HEAD
        // only, does not cover it. It fires on a debounced keystroke, so holding the lock
        // across an unreachable host stalls every other request from the same browser, in
        // every tab, for as long as the probe takes. Nothing after this point touches the
        // session.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $body = $request->getBodyParams();
        $url = trim(Cast::toString($body['web_url'] ?? ''));
        if ($url === '') {
            return Response::html('');
        }

        $problem = WebUrlValidator::problemWith($url);
        if ($problem !== null) {
            return Response::html(
                '<span class="dir-status--error"><i class="' . Icon::StatusNegative->classes() . '"></i> '
                . ViewEscape::escape($problem) . '</span>',
            );
        }

        // Syntax is settled, and this is the advisory half. A mismatch is the one finding
        // worth interrupting for, because an Emby connection pointed at Jellyfin builds
        // links that open the wrong server and nothing else notices. Everything else,
        // including a failure to reach it, is reported without claiming anything is wrong,
        // because this field is the address the user reaches the service by and the server
        // may have no route to it.
        // Only the key in the request, never the stored one. This probe calls a URL the
        // request names, so resolving a stored key here would hand any caller a way to
        // post its own address and have the server deliver the credential to it. The
        // field is blank while editing an unchanged connection, and the probe already
        // reads the resulting 401 as "something is answering here".
        $identity = $this->webUrlIdentityProbe->check(
            $url,
            strtolower(trim(Cast::toString($body['type'] ?? ''))),
            trim(Cast::toString($body['api_key'] ?? '')),
        );

        if ($identity['verdict'] === WebUrlIdentityVerdict::Mismatch) {
            return Response::html(
                '<span class="dir-status--error"><i class="' . Icon::StatusNegative->classes() . '"></i> '
                . ViewEscape::escape($identity['message']) . '</span>',
            );
        }

        if ($identity['verdict'] === WebUrlIdentityVerdict::Confirmed) {
            return Response::html(
                '<span class="dir-status--ok"><i class="' . Icon::ActionSucceeded->classes() . '"></i> '
                . ViewEscape::escape($identity['message']) . '</span>',
            );
        }

        // Unknown: the URL is well-formed and that is all this can honestly say.
        $note = $identity['message'] !== '' ? ' ' . $identity['message'] : '';

        return Response::html(
            '<span class="dir-status--ok"><i class="' . Icon::ActionSucceeded->classes() . '"></i>'
            . ' Links will open here.' . ViewEscape::escape($note) . '</span>',
        );
    }

    /**
     * The connection list, with each row's rank among the metadata sources.
     *
     * @param array<int, array<string, mixed>> $connections
     * @param array<int, array<string, mixed>>|null $libraries Every library with its paths, for the Bound To column, or null when they could not be read.
     */
    private function connectionListHtml(array $connections, ?array $libraries): string
    {
        return $this->viewRenderer->render('partials/settings/connections/table.php', [
            'connections'         => array_map(Connection::browserArrayOf(...), $connections),
            'folder_watch_statuses' => $this->folderWatchStatus->statuses(),
            'libraries'           => $libraries ?? [],
            'libraries_unread'    => $libraries === null,
            'connection_outages'  => $this->outages(),
            'rescan_types'        => $this->libraryRescans->types(),
            'connection_data_states' => $this->dataStates->states(),
            'metadata_precedence' => $this->metadataSourcePrecedence->resolve(),
            'metadata_source_counts' => $this->providerAvailability->counts(),
        ]);
    }

    /**
     * The outage of each enabled connection the monitor holds unavailable, keyed by connection
     * id. A failed read shows no state rather than failing the page.
     *
     * @return array<string, ConnectionOutage>
     */
    private function outages(): array
    {
        $read = $this->connectionHealthLedger
            ->outages($this->connectionRegistry->getEnabledConnections())
            ->log($this->resultHandler, __METHOD__);

        return $read->isSuccess() ? $read->getValue() : [];
    }

    /**
     * The connection list, which the page reads again when a task that changes it ends.
     *
     * GET /settings/connections/list
     */
    public function list(Request $request): Response
    {
        $libraries = $this->libraryRepository->listLibrariesWithPaths()->log($this->resultHandler, __METHOD__);

        return Response::html($this->connectionListHtml($this->connectionArrays(), $libraries->isSuccess() ? $libraries->getValue() : null));
    }

    /**
     * Delete a connection, launch the task that deletes its data, and return the re-rendered
     * list partial.
     *
     * POST /settings/connections/delete
     */
    public function deleteConnection(Request $request): Response
    {
        $body = $request->getBodyParams();
        $deleteId = Cast::toString($body['_prev_id'] ?? $body['id'] ?? '');

        if ($deleteId === '') {
            $this->logger->notice('deleteConnection missing connection ID', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Connection ID is required.'], 400);
        }

        $connections = $this->connectionArrays();
        $libsResult = $this->libraryRepository->listLibrariesWithPaths()->log($this->resultHandler, __METHOD__);
        if ($libsResult->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($libsResult)], 500);
        }
        $libraries = $libsResult->getValue();

        // This guard rejects the delete if any library path references this connection,
        // either as its Servarr manager or in its media servers. Without the second check
        // the dangling key survives into config.json and every later library save fails
        // with a raw ConfigNormalizer complaint about an unknown media_servers entry rather
        // than this actionable message.
        /** @var array{paths?: array<int, array{connection_config_key?: string, media_servers?: list<string>}>} $lib */
        foreach ($libraries as $lib) {
            foreach (is_array($lib['paths'] ?? null) ? $lib['paths'] : [] as $path) {
                if (Cast::toString($path['connection_config_key'] ?? '') === $deleteId) {
                    $this->logger->notice('deleteConnection connection still assigned id=' . $deleteId, LogCategory::forClass(self::class));
                    return Response::json([
                        'ok'    => false,
                        'error' => 'This connection is still assigned to one or more library paths. Remove those assignments first.',
                    ], 400);
                }
                if (in_array($deleteId, array_map(Cast::toString(...), (array) ($path['media_servers'] ?? [])), true)) {
                    $this->logger->notice('deleteConnection connection still bound as a media server id=' . $deleteId, LogCategory::forClass(self::class));
                    return Response::json([
                        'ok'    => false,
                        'error' => 'This connection is still selected under Media Servers on one or more library paths. Uncheck it there first.',
                    ], 400);
                }
            }
        }

        $connections = array_values(array_filter($connections, function (array $c) use ($deleteId): bool {
            return Cast::toString($c['id'] ?? '') !== $deleteId;
        }));

        $result = $this->libraryConfigSyncService->saveConnections($connections, [$deleteId])->asAnswer()
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice('deleteConnection saveConnections failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }
        // A launch that fails is made again by ConnectionDataClearDuty.
        $this->dataClearLauncher->launchIfOwed('manual')->log($this->resultHandler, __METHOD__);
        // A deleted connection is no longer in use, so the statistics that counted its rows are stale.
        $this->libraryStatisticsCache->markAllStale()->log($this->resultHandler, __METHOD__);

        return Response::html($this->connectionListHtml($connections, $libraries));
    }

    /**
     * Asks a media manager connection to rescan every title it holds, and answers once the
     * command is accepted rather than when it finishes.
     *
     * POST /settings/connections/rescan
     */
    public function rescanConnection(Request $request): Response
    {
        $id = Cast::toString($request->getBodyParams()['id'] ?? '');
        $connection = $this->connectionRegistry->getConnection($id);
        $rescan = $connection === null ? null : $this->libraryRescans->forType($connection->type);
        if ($connection === null || $rescan === null) {
            $this->logger->notice('rescanConnection no media manager connection id=' . $id, LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'No Sonarr, Radarr, or Lidarr connection has this ID.'], 400);
        }
        if (!$connection->isUsable()) {
            return Response::json(['ok' => false, 'error' => $connection->name . ' is disabled or has no address or API key.'], 400);
        }

        $sent = $rescan->rescanLibrary($connection)->log($this->resultHandler, __METHOD__);
        if ($sent->isNoOp()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($sent)], 400);
        }
        if ($sent->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($sent)], 502);
        }

        return Response::json(['ok' => true, 'message' => sprintf(
            '%s was asked to rescan every %s.',
            $connection->name,
            $sent->getValue(),
        )]);
    }

    /**
     * Test a connection's reachability and API key validity.
     *
     * POST /settings/connections/test
     */
    public function testConnection(Request $request): Response
    {
        $body = self::withFixedAddress($request->getBodyParams());
        // Test on an unchanged connection posts a blank key, because the dialog never
        // received one. It tests what saving would store, which is the stored key. A sign-in
        // whose key the save creates is tested with its own session.
        $body['api_key'] = $this->resolveApiKey($body, true);
        $body['path_mappings'] = $this->storedConnectionFor($body)['path_mappings'] ?? [];

        // A person waits on the button, so the test gives up sooner than a scan's request does.
        $result = $this->connectionProbe->test($body, ['timeout' => SettingsRegistry::CONNECTION_TEST_TIMEOUT_SECONDS])
            ->asAnswer()->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $message = preg_replace('/^\[' . preg_quote(LogChannel::CONNECTION_TESTER, '/') . '\]\s*/', '', ReaderMessage::of($result));
            return Response::json(['ok' => false, 'error' => $message ?? 'Connection test failed.'], 400);
        }

        $key = Cast::toString($body['_prev_id'] ?? $body['_orig_id'] ?? $body['id'] ?? '');
        $watch = $this->folderWatchStatus->statuses()[$key] ?? \App\Connections\Registry\FolderWatchStatus::Unknown;
        $response = ['ok' => true, 'message' => $result->getValue()->message];
        if (ConnectionRole::forType(Cast::toString($body['type'] ?? '')) === ConnectionRole::MediaServer) {
            $response['watches_folders'] = $watch->value;
        }
        $followed = $this->followedByService($body);
        if ($followed !== null) {
            $response['follows'] = (object) $followed;
        }
        return Response::json($response);
    }

    /**
     * The media manager connections a subtitle manager follows as its own settings name them,
     * which the dialog fills into each kind left to those settings, or null for a type that
     * follows none or a service that did not answer.
     *
     * @param array<string, mixed> $body
     * @return array<string, string>|null
     */
    private function followedByService(array $body): ?array
    {
        $type = strtolower(trim(Cast::toString($body['type'] ?? '')));
        $reader = ConnectionTypeCatalog::followsKinds($type) === [] ? null : $this->subtitleManagerFollows->forType($type);
        if ($reader === null) {
            return null;
        }
        $connection = new Connection(
            Cast::toString($body['_prev_id'] ?? ''),
            ConnectionTypeCatalog::label($type),
            $type,
            true,
            trim(Cast::toString($body['address'] ?? '')),
            Cast::toInt($body['port'] ?? 0),
            CheckboxValue::from($body['ssl'] ?? null, false),
            trim(Cast::toString($body['base_url'] ?? '')),
            Cast::toString($body['api_key'] ?? ''),
            '',
        );
        $mediaManagers = array_values(array_filter(
            $this->connectionRegistry->getConnections(),
            static fn(Connection $candidate): bool => ConnectionRole::forType($candidate->type) === ConnectionRole::MediaManager,
        ));
        $followed = $reader->followed($connection, $mediaManagers)->log($this->resultHandler, __METHOD__);

        return $followed->isSuccess() ? $followed->getValue() : null;
    }

    /**
     * The stored connection a request names through `_prev_id`, or null.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>|null
     */
    private function storedConnectionFor(array $body): ?array
    {
        $searchId = Cast::toString($body['_prev_id'] ?? $body['_orig_id'] ?? $body['id'] ?? '');
        if ($searchId === '') {
            return null;
        }

        foreach ($this->connectionArrays() as $connection) {
            if (Cast::toString($connection['id'] ?? '') === $searchId) {
                return $connection;
            }
        }

        return null;
    }

    /**
     * The fields of a type with a fixed internet base URL, set to what config.json stores for
     * it, because its dialog sends no address, port or path.
     *
     * The stored key is then released to an edit as it is to any connection whose address did
     * not change, since a fixed API's address never does.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private static function withFixedAddress(array $body): array
    {
        $type = strtolower(trim(Cast::toString($body['type'] ?? '')));
        if (ConnectionTypeCatalog::fixedBaseUrl($type) === null) {
            return $body;
        }

        return [
            ...$body,
            'address'  => '',
            'port'     => ConnectionTypeCatalog::defaultPort($type),
            'ssl'      => '0',
            'base_url' => '',
            'web_url'  => '',
        ];
    }

    /**
     * The permissions of the posted connection. A box the form leaves out keeps what is stored.
     *
     * @param array<array-key, mixed> $body
     * @return array{allowed_changes?: list<string>}
     */
    private static function allowedChanges(array $body, string $type, mixed $stored): array
    {
        $offered = ConnectionTypeCatalog::changesOf($type);
        if ($offered === []) {
            return [];
        }
        $before = ConnectionChange::listFrom($stored, $type);
        $allowed = array_filter(
            $offered,
            static fn(ConnectionChange $change): bool => CheckboxValue::from($body[$change->field()] ?? null, in_array($change, $before, true)),
        );

        return ['allowed_changes' => array_values(array_map(static fn(ConnectionChange $change): string => $change->value, $allowed))];
    }

    /**
     * The media manager connection a subtitle manager follows for each kind, as the form posts
     * it, or as it was stored for a kind the form posts nothing for. A blank post leaves the kind
     * to the service's own settings, and {@see Connection::FOLLOWS_NONE} follows no connection.
     *
     * @param array<string, mixed> $body
     * @return array{follows?: array<string, string>}
     */
    private static function follows(array $body, string $type, mixed $stored): array
    {
        $follows = Connection::followsFrom($stored, $type);
        foreach (ConnectionTypeCatalog::followsKinds($type) as $kind) {
            $posted = $body['follows_' . $kind->value] ?? null;
            if (!is_string($posted)) {
                continue;
            }
            $posted = trim($posted);
            if ($posted === '') {
                unset($follows[$kind->value]);
            } else {
                $follows[$kind->value] = $posted === Connection::FOLLOWS_NONE ? '' : $posted;
            }
        }

        return $follows === [] ? [] : ['follows' => $follows];
    }

    /**
     * The connection's {@see DetailsKept::SETTING} as the form posts it, or as it was stored when
     * the form posts none, such as a save from an older page. A type that does not offer the
     * setting stores none.
     *
     * @param array<string, mixed> $body
     * @return array{details_kept?: string}
     */
    private static function detailsKept(array $body, string $type, mixed $stored): array
    {
        if (!ConnectionTypeCatalog::keepsDetails($type)) {
            return [];
        }
        $posted = $body['details_kept'] ?? null;

        return ['details_kept' => DetailsKept::fromStored(is_string($posted) && trim($posted) !== '' ? $posted : $stored)->value];
    }

    /**
     * Whether the connection sets the modified time of a folder Tabularr moved or renamed, from the
     * dialog's switch, or as stored when the form posts none, and on for a new one. A type that
     * does not offer the setting stores none.
     *
     * @param array<string, mixed> $body
     * @return array{folder_times?: bool}
     */
    private static function folderTimes(array $body, string $type, mixed $stored): array
    {
        if (!ConnectionTypeCatalog::setsFolderTimes($type)) {
            return [];
        }
        $posted = $body[ConnectionFolderTimes::FIELD] ?? null;

        return [ConnectionFolderTimes::FIELD => is_string($posted) && $posted !== '' ? $posted === '1' : $stored !== false];
    }

    /**
     * The API key a connection request means, given that a blank field means "keep what is
     * stored" rather than "store nothing".
     *
     * A value typed into the field is the key. A blank field with `api_key_cleared` set is
     * a deliberate removal and stays blank. A blank field with `api_key_grant` resolves to the
     * key a sign-in granted for this type and address. A blank field otherwise resolves to the
     * stored key, which is empty for a new connection, so a type that needs no key is still
     * saved without one.
     *
     * The stored key is released only when the request still points at the address that
     * key was stored for. Without that, a caller who cannot read the key can still post
     * the connection's id beside an address of its own and have the server carry the
     * credential there, which is the leak this work order closes wearing a different
     * shape. A genuine address change re-enters the key, because it is a credential for a
     * different server.
     *
     * A Test resolves a grant that holds a sign-in to that sign-in's session, and a save to
     * nothing here, because {@see keyCreatedAtSave()} creates its key.
     *
     * @param array<string, mixed> $body
     */
    private function resolveApiKey(array $body, bool $forTest = false): string
    {
        $submitted = Cast::toString($body['api_key'] ?? '');
        if ($submitted !== '') {
            return $submitted;
        }

        if (CheckboxValue::from($body['api_key_cleared'] ?? null, false)) {
            return '';
        }

        $granted = $this->grantedKey($body, $forTest);
        if ($granted !== null) {
            return $granted;
        }

        $stored = $this->storedConnectionFor($body);
        if ($stored === null) {
            return '';
        }

        if (ConnectionTarget::of($stored) !== ConnectionTarget::of($body)) {
            return '';
        }

        return Cast::toString($stored['api_key'] ?? '');
    }

    /**
     * The key the request's `api_key_grant` names, when a sign-in granted it for the posted
     * type and address, else null. With `$forTest`, a grant that holds a sign-in answers
     * that sign-in's session.
     *
     * @param array<string, mixed> $body
     */
    private function grantedKey(array $body, bool $forTest = false): ?string
    {
        $grant = trim(Cast::toString($body['api_key_grant'] ?? ''));
        if ($grant === '') {
            return null;
        }
        $type = strtolower(trim(Cast::toString($body['type'] ?? '')));

        return $forTest
            ? $this->signInSessions->testKey($grant, $type, ConnectionTarget::of($body), time())
            : $this->signInSessions->grantedKey($grant, $type, ConnectionTarget::of($body), time());
    }

    /**
     * Whether the request's `api_key_grant` holds a sign-in whose key the save creates.
     *
     * @param array<string, mixed> $body
     */
    private function grantHoldsSignIn(array $body): bool
    {
        $grant = trim(Cast::toString($body['api_key_grant'] ?? ''));

        return $grant !== '' && $this->signInSessions->holdsSignIn(
            $grant,
            strtolower(trim(Cast::toString($body['type'] ?? ''))),
            ConnectionTarget::of($body),
            time(),
        );
    }

    /**
     * The key a held sign-in creates for this save, or '' when the save stores another key.
     *
     * A typed key and a removed key both win over the grant, as {@see resolveApiKey()} reads
     * them, so neither creates a key the save would not store. A grant that has gone, or that is
     * for another address, refuses the save, because the dialog promised the key it named and
     * the save would store none.
     *
     * @param array<string, mixed> $body
     * @return Result<string>
     */
    private function keyCreatedAtSave(array $body, string $type): Result
    {
        $grant = trim(Cast::toString($body['api_key_grant'] ?? ''));
        if ($grant === ''
            || Cast::toString($body['api_key'] ?? '') !== ''
            || CheckboxValue::from($body['api_key_cleared'] ?? null, false)
            || $this->grantedKey($body) !== null) {
            return Result::successWithString('', '', LogLevel::Debug);
        }

        return $this->signInSessions->createKey($grant, $type, ConnectionTarget::of($body), time());
    }

    /**
     * The connections in the config.json shape, keys included, for the upsert and delete
     * merge logic and the reveal route. A list the page or a partial prints passes through
     * {@see Connection::browserArrayOf()} first, so no stored key reaches the HTML.
     *
     * @return list<array{
     *     id: string, name: string, type: string, enabled: bool,
     *     address: string, port: int, ssl: bool,
     *     base_url: string, api_key: string, web_url: string, signed_in_key_sha256?: string
     * }>
     */
    private function connectionArrays(): array
    {
        return array_map(
            static fn(Connection $connection): array => $connection->toArray(),
            $this->connectionRegistry->getConnections(),
        );
    }

    /**
     * Deletes on the server the key a connection held before a new sign-in replaced it, and
     * answers the sentence the save's message adds, or null when that key stays.
     *
     * The key goes only when the record the earlier save kept says that Tabularr created it by a
     * sign-in, because a key a person pasted is theirs even when it is named Tabularr, and a
     * connection saved before the record existed has none. It also stays when another
     * connection holds it, because that connection still uses it, and when the connection moved
     * to another address, because the key is on the earlier server and the new sign-in cannot
     * reach it. A server that refuses the deletion or does not answer leaves the save as it is,
     * and the person is told where to delete the key, on the page and on the Events page.
     *
     * @param array<string, mixed> $body
     * @param array<string, mixed> $earlier the connection as it was stored before this save
     * @param array<int, array<string, mixed>> $connections every connection as this save stored them
     * @return array{said: string, warns: bool}|null
     */
    private function deleteEarlierSignedInKey(array $body, array $earlier, array $connections, string $name, string $type): ?array
    {
        $key = Cast::toString($earlier['api_key'] ?? '');
        if (!Connection::isSignedInKey($key, Cast::toString($earlier['signed_in_key_sha256'] ?? ''))
            || ConnectionTarget::of($earlier) !== ConnectionTarget::of($body)) {
            return null;
        }
        foreach ($connections as $connection) {
            if (hash_equals($key, Cast::toString($connection['api_key'] ?? ''))) {
                return null;
            }
        }

        $label = ConnectionTypeCatalog::label($type);
        $deleted = $this->signInSessions->deleteEarlierKey(trim(Cast::toString($body['api_key_grant'] ?? '')), $key);
        if ($deleted->isSuccess()) {
            $this->logger->info('The earlier key of the connection ' . LogText::name($name) . ' is deleted from ' . LogText::name($label) . ', because Tabularr created it by a sign-in.', LogCategory::forClass(self::class));

            return ['said' => 'Its earlier key is deleted from ' . $label . "'s list of API keys, because Tabularr created that key when you signed in before.", 'warns' => false];
        }

        $steps = ConnectionTypeCatalog::apiKeyLocations()[$type]['steps'] ?? 'API Keys';
        $where = 'To delete it yourself, open ' . $steps . ' in ' . $label . ' and delete the older key named Tabularr, because the newest one is the key this connection uses now.';
        Result::dependencyFailure(
            'The earlier key of the connection ' . LogText::name($name) . ' is still in ' . LogText::name($label) . "'s list of API keys, because " . LogText::name($label) . ' did not delete it. ' . $where,
            LogLevel::Warning,
        )->withCause($deleted)->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);

        return ['said' => 'Its earlier key is still in ' . $label . "'s list of API keys, because " . $label . ' did not delete it. ' . $where, 'warns' => true];
    }

    /**
     * The client identifier of the device that registered the key this save stores, when that key
     * came from the request's grant of a sign-in on an account site, or ''.
     *
     * @param array<string, mixed> $body
     */
    private function grantedDevice(array $body, #[\SensitiveParameter] string $apiKey): string
    {
        $grant = trim(Cast::toString($body['api_key_grant'] ?? ''));
        if ($grant === '' || $apiKey === '' || $this->grantedKey($body) !== $apiKey) {
            return '';
        }

        return $this->signInSessions->grantedDevice($grant, strtolower(trim(Cast::toString($body['type'] ?? ''))), ConnectionTarget::of($body), time());
    }

    /**
     * Removes from the account site the device of the sign-in whose key the connection held before
     * a new sign-in replaced it, and answers the sentence the save's message adds, or null when the
     * device stays or the site no longer lists it.
     *
     * The device goes only when the record the earlier save kept says that Tabularr's own sign-in
     * created the earlier key and names the device it registered, because a key a person pasted
     * belongs to no device of Tabularr's. It stays when another connection holds the earlier key or
     * records the same device, because that connection may still sign in through it, and when the
     * new sign-in registered the same device. A site that refuses the removal or does not answer
     * leaves the save as it is, and the person is told where to remove the device, on the page and
     * on the Events page. A site that lists no such device, because it was removed by hand or
     * another account signed in, says nothing.
     *
     * @param array<string, mixed> $body
     * @param array<string, mixed> $earlier the connection as it was stored before this save
     * @param array<int, array<string, mixed>> $connections every connection as this save stored them
     * @return array{said: string, warns: bool}|null
     */
    private function removeEarlierSignedInDevice(array $body, array $earlier, array $connections, string $name, string $type, string $newDevice): ?array
    {
        $key = Cast::toString($earlier['api_key'] ?? '');
        $device = Cast::toString($earlier['signed_in_device'] ?? '');
        if ($device === '' || hash_equals($device, $newDevice)
            || !Connection::isSignedInKey($key, Cast::toString($earlier['signed_in_key_sha256'] ?? ''))) {
            return null;
        }
        foreach ($connections as $connection) {
            if (hash_equals($key, Cast::toString($connection['api_key'] ?? '')) || Cast::toString($connection['signed_in_device'] ?? '') === $device) {
                return null;
            }
        }

        $removed = $this->signInSessions->removeEarlierDevice(trim(Cast::toString($body['api_key_grant'] ?? '')), $device);
        if ($removed->isSuccess() && $removed->getValue() === true) {
            $this->logger->info('The earlier device of the connection ' . LogText::name($name) . ' is removed from Authorized Devices on plex.tv, because Tabularr created it by a sign-in.', LogCategory::forClass(self::class));

            return ['said' => 'Its earlier device named Tabularr is removed from Authorized Devices on plex.tv, because Tabularr created that device when you signed in before.', 'warns' => false];
        }
        if ($removed->isSuccess()) {
            $this->logger->info('plex.tv lists no device of the earlier sign-in of the connection ' . LogText::name($name) . ' under the account that signed in now, so nothing is removed.', LogCategory::forClass(self::class));

            return null;
        }

        $where = 'To remove it yourself, ' . $this->signInSessions->deviceRemovalSteps($type) . '.';
        Result::dependencyFailure(
            'The earlier device of the connection ' . LogText::name($name) . ' is still listed under Authorized Devices on plex.tv, because plex.tv did not remove it. ' . $where,
            LogLevel::Warning,
        )->withCause($removed)->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);

        return ['said' => 'Its earlier device named Tabularr is still listed under Authorized Devices on plex.tv, because plex.tv did not remove it. ' . $where, 'warns' => true];
    }

    /**
     * Deletes the key a sign-in created for a save that was refused.
     *
     * @param array<string, mixed> $body
     */
    private function discardCreatedKey(array $body, #[\SensitiveParameter] string $createdKey): void
    {
        if ($createdKey !== '') {
            $this->signInSessions->deleteKey(trim(Cast::toString($body['api_key_grant'] ?? '')), $createdKey);
        }
    }

    /** @param array<int, array<string, mixed>> $libraries */
    private static function servesAPath(array $libraries, string $id): bool
    {
        foreach ($libraries as $library) {
            foreach (is_array($library['paths'] ?? null) ? $library['paths'] : [] as $path) {
                if (is_array($path) && in_array($id, array_map(Cast::toString(...), (array) ($path['media_servers'] ?? [])), true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The missing connection a new one brings back with its data, or null when it is another one:
     * the one Add Again names, or the one of the same service and name.
     */
    private function missingAddedAgain(string $missingKey, string $name, string $type): ?MissingConnection
    {
        $missing = $this->missingConnections->list()->log($this->resultHandler, __METHOD__);

        return $missing->isFailure() ? null : array_find(
            $missing->getValue(),
            static fn(MissingConnection $candidate): bool => $candidate->connection->type === $type
                && ($missingKey !== '' ? $candidate->configKey === $missingKey : self::foldName($candidate->connection->name) === self::foldName($name)),
        );
    }

    /**
     * The refusal of a name another connection holds, or null when the name is free.
     *
     * Two names clash when they fold to one ID, and a posted ID another connection holds
     * clashes too. The message names that connection and suggests a free name.
     *
     * @param list<array<string, mixed>> $connections
     * @param int|null $self The index of the connection being edited, or null for a new one.
     */
    private function nameConflict(array $connections, ?int $self, string $id, string $name, string $type): ?Response
    {
        $folded = self::foldName($name);
        foreach ($connections as $index => $other) {
            $otherName = ConnectionTypeCatalog::displayName(Cast::toString($other['name'] ?? ''), Cast::toString($other['type'] ?? ''));
            if ($index === $self || (Cast::toString($other['id'] ?? '') !== $id && self::foldName($otherName) !== $folded)) {
                continue;
            }
            $suggestion = self::freeName($connections, ConnectionTypeCatalog::label($type));

            return $this->nameRefusal(
                $otherName === $name
                    ? 'Another connection is named ' . $otherName . '. Choose another name, such as ' . $suggestion . '.'
                    : 'This name is too close to ' . $otherName . ', another connection\'s name. Choose another, such as ' . $suggestion . '.',
                'name taken id=' . $id . ' other=' . Cast::toString($other['id'] ?? ''),
            );
        }

        return null;
    }

    /**
     * A name no connection's name or ID folds to, from the type's label: "Sonarr 4K", then
     * "Sonarr 2", "Sonarr 3" and on.
     *
     * @param list<array<string, mixed>> $connections
     */
    private static function freeName(array $connections, string $label): string
    {
        $taken = [];
        foreach ($connections as $connection) {
            $taken[Cast::toString($connection['id'] ?? '')] = true;
            $taken[self::foldName(Cast::toString($connection['name'] ?? ''))] = true;
        }
        $candidate = $label . ' 4K';
        for ($n = 2; isset($taken[self::foldName($candidate)]); $n++) {
            $candidate = $label . ' ' . $n;
        }

        return $candidate;
    }

    /** The ID a name folds to, as `connectionIdFromName()` in app/settings-connections folds it. */
    private static function foldName(string $name): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', '_', strtolower(trim($name))) ?? '', '_');
    }

    /** A save refused over Display Name, which the dialog marks. `$reason` goes to the log. */
    private function nameRefusal(string $message, string $reason): Response
    {
        $this->logger->notice('upsertConnection ' . $reason, LogCategory::forClass(self::class));

        return Response::json(['ok' => false, 'error' => $message, 'field' => 'name'], 409);
    }
}
