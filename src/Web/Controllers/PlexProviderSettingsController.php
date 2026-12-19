<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Utils\NameMark;
use App\Config\Config;
use App\Config\Writing\ConfigJsonStore;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryFirstScans;
use App\MediaServer\ProviderSetup\ProviderAddress;
use App\MediaServer\ProviderSetup\ProviderAgentLibraries;
use App\MediaServer\ProviderSetup\ProviderPrimaryLibraries;
use App\MediaServer\ProviderSetup\ProviderRequestLog;
use App\MediaServer\ProviderSetup\ProviderRequestOutcome;
use App\MediaServer\ProviderSetup\ProviderSetupFailure;
use App\MetadataProvider\EpisodeText\SeriesTexts;
use App\Web\Http\ApiResponder;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\PlexProvider\PlexProviderActivity;
use App\Web\PlexProvider\PlexProviderGate;
use App\Web\PlexProvider\PlexProviderKey;
use App\Web\PlexProvider\PlexProviderKeyFile;
use App\Web\PlexProvider\PlexProviderNeeds;
use App\Web\PlexProvider\PlexProviderServers;
use App\Web\PlexProvider\PlexProviderStatus;
use App\Web\Templating\ViewRenderer;

/**
 * The Custom Metadata Provider for Plex section of Settings, Metadata: the switch, the address, who asked,
 * and adding the provider to a Plex server.
 *
 * A page never holds the address. Show and Copy ask for it one at a time, as the section's other
 * secrets are asked for.
 */
final class PlexProviderSettingsController
{
    /** The requests one page of Recent Requests shows. */
    private const int REQUESTS_PER_PAGE = 25;

    /** The Server filter's value for the requests of one connected Plex, followed by the connection's key. */
    private const string CONNECTION_FILTER = 'connection:';

    /** The Server filter's value for the requests of every caller that is no connected Plex. */
    private const string OTHERS_FILTER = 'others';

    /** How many characters of another caller's ID its option in the Server filter shows. */
    private const int CALLER_ID_SHOWN = 8;

    public function __construct(
        private readonly ViewRenderer $viewRenderer,
        private readonly Config $config,
        private readonly ConfigJsonStore $configJsonStore,
        private readonly PlexProviderGate $gate,
        private readonly PlexProviderKeyFile $keyFile,
        private readonly PlexProviderActivity $activity,
        private readonly PlexProviderServers $servers,
        private readonly SeriesTexts $texts,
        private readonly ProviderPrimaryLibraries $providerPrimary,
        private readonly ProviderAgentLibraries $providerAgent,
        private readonly ProviderRequestLog $requests,
        private readonly PlexProviderNeeds $needs,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
        private readonly LibraryFirstScans $firstScans,
    ) {}

    /** POST /settings/connections/plex-provider/switch turns the address on or off and answers the section's rows. */
    public function switch(Request $request): Response
    {
        $on = $request->getBoolInput('enabled');
        $key = $on ? $this->keyFile->readOrMake()->log($this->resultHandler, __METHOD__) : null;
        if ($key !== null && $key->isFailure()) {
            return $this->refused('The address could not be made, so it stays off. ' . ReaderMessage::of($key), 500, 'write_failed');
        }
        $saved = $this->configJsonStore->mutate($this->config->getConfigJsonPath(), static function (array $document) use ($on): array {
            $global = (array) ($document['global_config'] ?? []);
            $global[PlexProviderGate::SETTING] = $on;
            $document['global_config'] = $global;

            return $document;
        })->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            return $this->refused('The setting was not saved. ' . ReaderMessage::of($saved), 500, 'write_failed');
        }

        return Response::html($this->viewRenderer->render('partials/settings/metadata/plex-provider-rows.php', [
            'plexProviderOn'      => $on,
            'plexProviderHost'    => $this->config->fileSettingString(PlexProviderGate::HOST_SETTING),
            'plexProviderMissing' => $this->needs->missing(),
        ]));
    }

    /**
     * The libraries whose first scan has not started or has not finished, named in one phrase, or
     * empty when every first scan has finished or the read failed.
     */
    private function unscannedLibraries(): string
    {
        $libraries = [];
        foreach ([$this->firstScans->notStartedPaths(), $this->firstScans->unfinishedPaths()] as $paths) {
            $paths = $paths->log($this->resultHandler, __METHOD__);
            foreach ($paths->isSuccess() ? $paths->getValue() : [] as $path) {
                $libraries[$path['library_id']] = ['id' => $path['library_id'], 'name' => $path['name']];
            }
        }

        return LibraryFirstScans::namesOf(array_values($libraries));
    }

    /** POST /settings/connections/plex-provider/reveal answers the path of the address. */
    public function reveal(Request $request): Response
    {
        $key = $this->key();

        return $key === null ? $this->off() : ApiResponder::ok(['path' => $key->path()])->withHeader('Cache-Control', 'no-store');
    }

    /** POST /settings/connections/plex-provider/replace ends the address and answers the path of the new one. */
    public function replace(Request $request): Response
    {
        if (!$this->gate->isOn()) {
            return $this->off();
        }
        $replaced = $this->keyFile->replace()->log($this->resultHandler, __METHOD__);
        if ($replaced->isFailure()) {
            return $this->refused('The address was not replaced, and the old one still answers. ' . ReaderMessage::of($replaced), 500, 'write_failed');
        }
        $this->activity->forgetAsked();

        return ApiResponder::ok(['path' => $replaced->getValue()->path()])->withHeader('Cache-Control', 'no-store');
    }

    /** GET /partials/settings/plex-provider/status, the Last Asked and Left Out rows. */
    public function status(Request $request): Response
    {
        $key = $this->key();
        if ($key === null) {
            return Response::html('');
        }
        $listings = $this->servers->listings($key)->log($this->resultHandler, __METHOD__);
        $recent = $this->requests->recentOutcomes()->log($this->resultHandler, __METHOD__);

        return Response::html($this->viewRenderer->render('partials/settings/metadata/plex-provider-status.php', [
            'lines' => PlexProviderStatus::lines(
                $this->activity->servers(),
                $listings->isSuccess() ? $listings->getValue() : [],
                $this->activity->seasons(),
                time(),
                $recent->isSuccess() ? $recent->getValue() : [],
                $this->unscannedLibraries(),
            ),
            'leftOut' => PlexProviderStatus::leftOut($this->texts->withoutOwnKey(), $this->texts->seriesFetchedBeforeTheKey()->log($this->resultHandler, __METHOD__)),
        ]));
    }

    /**
     * GET /partials/settings/plex-provider/requests, the Recent Requests list: one page of what Plex
     * asked, newest first, filtered by `server` and `outcome`.
     *
     * The Server filter offers each connected Plex first, whose requests are known by the address they
     * came from, then every other caller together, then the names other callers gave, which anyone can
     * give. A name filters only the other callers' requests, so a caller that gives a connected Plex's
     * name finds none of that Plex's rows under it.
     */
    public function requests(Request $request): Response
    {
        if ($this->key() === null) {
            return Response::html('');
        }
        $server = $request->getStringQuery('server');
        [$connection, $serverId] = match (true) {
            $server === ''                                    => [null, ''],
            $server === self::OTHERS_FILTER                   => ['', ''],
            str_starts_with($server, self::CONNECTION_FILTER) => [substr($server, strlen(self::CONNECTION_FILTER)), ''],
            default                                           => ['', $server],
        };
        $outcome = ProviderRequestOutcome::tryFrom($request->getStringQuery('outcome'));
        $page = max(1, (int) $request->getStringQuery('page'));
        $found = $this->requests->page($serverId, $outcome, $page, self::REQUESTS_PER_PAGE, $connection)->log($this->resultHandler, __METHOD__);
        $servers = $this->requests->servers()->log($this->resultHandler, __METHOD__);
        $connections = [];
        foreach ($this->servers->all() as $connected) {
            $connections[$connected->id] = PlexProviderStatus::connectionName($connected);
        }

        return Response::html($this->viewRenderer->render('partials/settings/metadata/plex-provider-requests.php', [
            'rows' => $found->isSuccess() ? $found->getValue()['rows'] : [],
            'total' => $found->isSuccess() ? $found->getValue()['total'] : 0,
            'page' => $page,
            'perPage' => self::REQUESTS_PER_PAGE,
            'server' => $server,
            'outcome' => $outcome->value ?? '',
            'connections' => $connections,
            'serverOptions' => [
                ['value' => '', 'label' => 'Every Server'],
                ...array_map(
                    static fn(string $key, string $name): array => ['value' => self::CONNECTION_FILTER . $key, 'label' => $name],
                    array_keys($connections),
                    $connections,
                ),
                ...($connections === [] ? [] : [['value' => self::OTHERS_FILTER, 'label' => 'Every Other Caller']]),
                ...self::callerOptions($servers->isSuccess() ? $servers->getValue() : []),
            ],
            'outcomeOptions' => [['value' => '', 'label' => 'Every Answer'], ...array_map(
                static fn(ProviderRequestOutcome $case): array => ['value' => $case->value, 'label' => $case->label()],
                ProviderRequestOutcome::cases(),
            )],
            'problem' => $found->isFailure() ? ReaderMessage::of($found) : '',
        ]));
    }

    /**
     * The Server filter's option of each other caller, named by the name it gave and the first
     * {@see CALLER_ID_SHOWN} characters of its ID, because several callers can send no name or
     * the same one.
     *
     * @param array<array-key, mixed> $callers The names by the ID each caller gave.
     * @return list<array{value: string, label: string}>
     */
    private static function callerOptions(array $callers): array
    {
        $options = [];
        foreach ($callers as $id => $name) {
            $id = Cast::toString($id);
            $name = Cast::toString($name);
            $label = $name !== '' ? $name : 'A server with no name';
            $options[] = ['value' => $id, 'label' => $id === '' ? $label : $label . ' (ID ' . mb_substr($id, 0, self::CALLER_ID_SHOWN) . ')'];
        }

        return $options;
    }

    /** GET /partials/settings/plex-provider/dialog, the content of Add to Plex. */
    public function dialog(Request $request): Response
    {
        return Response::html($this->viewRenderer->render('partials/settings/metadata/plex-provider-dialog.php', [
            'servers' => array_map(
                static fn(Connection $connection): array => ['value' => $connection->id, 'label' => ConnectionTypeCatalog::displayName($connection->name, $connection->type)],
                $this->servers->all(),
            ),
            'steps' => $request->getBoolQuery('steps'),
        ]));
    }

    /**
     * GET /partials/settings/plex-provider/libraries, a Plex server's libraries of TV shows and movies,
     * read from it now. It only reads, so it keeps no verdict on which libraries have Tabularr as their
     * primary provider: the sync and {@see add()} keep that.
     */
    public function libraries(Request $request): Response
    {
        $connection = $this->servers->find($request->getStringQuery('connection'));
        $setup = $connection === null ? null : $this->servers->setup($connection);
        $key = $this->key();
        if ($connection === null || $setup === null || $key === null) {
            return Response::html('');
        }
        $libraries = $setup->libraries($connection, $this->servers->baseUrl($connection), self::address($key, ''))->log($this->resultHandler, __METHOD__);

        return Response::html($this->viewRenderer->render('partials/settings/metadata/plex-provider-libraries.php', [
            'libraries' => $libraries->isSuccess() ? $libraries->getValue() : [],
            'problem' => $libraries->isFailure() ? ReaderMessage::of($libraries) : '',
            'refusal' => $connection->allows(ConnectionChange::LibraryAgents) ? '' : self::permissionNeeded($connection),
        ]));
    }

    /**
     * POST /settings/connections/plex-provider/add adds the provider to a Plex server and gives
     * libraries its agent. The address starts with the saved Address for Plex, and with
     * the posted `base`, the address the page is open at, only while none is saved.
     */
    public function add(Request $request): Response
    {
        $key = $this->key();
        $connection = $this->servers->find($request->getStringInput('connection'));
        $setup = $connection === null ? null : $this->servers->setup($connection);
        if ($key === null) {
            return $this->off();
        }
        if ($connection === null || $setup === null) {
            return $this->refused('That Plex server is off or no longer connected.', 404, 'not_found');
        }
        if (!$connection->allows(ConnectionChange::LibraryAgents)) {
            return $this->refused(self::permissionNeeded($connection), 403, 'permission_needed');
        }
        $saved = $this->gate->host();
        $base = $saved !== '' ? $saved : rtrim(trim($request->getStringInput('base')), '/');

        $problem = self::baseProblem($base);
        if ($problem !== null) {
            return $this->refused($problem, 422, 'invalid_argument');
        }
        $libraries = Cast::toUniqueTrimmedNonEmptyStringList($request->getBodyParam('libraries'));
        $added = $setup->add($connection, $this->servers->baseUrl($connection), self::address($key, $base), $libraries)->log($this->resultHandler, __METHOD__);
        // Keeps which libraries now have Tabularr as their primary provider, and which hold it in their
        // agent, so a Confirm on Metadata Matches asks Plex for a metadata refresh of the one title there before Plex's next
        // sync. Both are read from Plex after the change, and after a refusal only when Plex was asked
        // to change a library before it refused, so a Plex that cannot be reached is not waited for
        // a second time.
        if ($added->isSuccess() || $added->getFailureReason() === ProviderSetupFailure::LibrariesChangedFirst) {
            $this->providerPrimary->read($connection)->log($this->resultHandler, __METHOD__);
            $this->providerAgent->read($connection)->log($this->resultHandler, __METHOD__);
        }
        if ($added->isFailure()) {
            return $this->refused(ReaderMessage::of($added), 502, 'plex_refused');
        }
        $report = $added->getValue();

        return ApiResponder::ok([
            'changed' => $report->changed,
            'failed'  => array_map(static fn(string $library, string $reason): array => ['library' => $library, 'reason' => $reason], array_keys($report->failed), $report->failed),
            'renamed' => $report->renamed,
        ]);
    }

    /** Why a host cannot be where Plex asks, or null when it can. */
    public static function baseProblem(string $base): ?string
    {
        $parts = parse_url($base);
        if (!is_array($parts) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || ($parts['host'] ?? '') === '') {
            return 'The address must start with http:// or https:// and name a host.';
        }

        return isset($parts['user']) || isset($parts['query']) || isset($parts['fragment']) || ($parts['path'] ?? '') !== ''
            ? 'The address takes a host and a port, and nothing after them.'
            : null;
    }

    /** The key while the provider is on. */
    private function key(): ?PlexProviderKey
    {
        return $this->gate->isOn() ? $this->keyFile->read() : null;
    }

    private static function address(PlexProviderKey $key, string $base): ProviderAddress
    {
        return new ProviderAddress($base . $key->path(), $key->identifier(), $key->formerIdentifiers());
    }

    private static function permissionNeeded(Connection $connection): string
    {
        return ConnectionChange::LibraryAgents->isOffIn($connection) . NameMark::fromStars(' Or add the provider in Plex yourself with the steps of *Add It Manually*.');
    }

    private function off(): Response
    {
        return $this->refused(NameMark::fromStars('The *Tabularr Metadata Provider* is off.'), 409, 'off');
    }

    private function refused(string $message, int $status, string $code): Response
    {
        $this->logger->notice(NameMark::fromStars('The *Tabularr Metadata Provider*: ') . $message, LogCategory::forClass(self::class));

        return ApiResponder::error($message, $status, $code);
    }
}
