<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Backup\ConnectionServingSave;
use App\Connections\Registry\ConnectionRole;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryConnectionServing;
use App\Library\Libraries\ServedConnection;
use App\Library\ValueObjects\ScanGates;
use App\MetadataProvider\ProvidersTurnedOn;
use App\Tasks\System\RebuildFileAddedDatesLauncher;

/**
 * Starts a connection's own Update the moment it starts serving its first library, and Get Latest
 * from a metadata provider the moment it is turned on.
 *
 * A settings save that adds a Plex, Jellyfin or Emby server to library paths, or binds a
 * Sonarr, Radarr or Lidarr connection to its first path, queues Get Latest from that server or
 * Get Latest from Media Managers over the libraries it now serves. The run waits in the task queue,
 * where the user may cancel it, and the fill record is what catches up if they do: the
 * connection starts every library it newly serves unfilled, see {@see LibraryConnectionServing}.
 * A restore and a settings bundle import reach it through {@see ConnectionServingSave}.
 *
 * A save that adds a metadata provider, turns one back on, or gives it the key it lacked owes it
 * every movie and series title it holds no answer for, through {@see ProvidersTurnedOn}, and queues
 * Get Latest from it. The owed titles are what catches up when the user cancels that run, because
 * the next plain scan that covers each asks the provider and searches by name for one no source
 * names.
 *
 * A save that turned a connection on or off, or that a restore brought, left the titles that
 * connection holds waiting for a merge, and the files of a media server so changed waiting for their
 * File Added date, so the bracket also queues Rebuild File Added Dates and then Rebuild Title
 * Metadata over those titles alone when it closes, whichever way the save came.
 */
class ConnectionFirstFill implements ConnectionServingSave
{
    public function __construct(
        private readonly LibraryConnectionServing $serving,
        private readonly LibraryScanService       $libraryScanService,
        private readonly ResultHandler            $resultHandler,
        private readonly LoggerInterface          $logger,
        private readonly RebuildTitleMetadataTaskLauncher $rebuildTitleMetadata,
        private readonly ProvidersTurnedOn        $providersTurnedOn,
        private readonly MetadataProviderBackfill $metadataProviderBackfill,
        private readonly RebuildFileAddedDatesLauncher $rebuildFileAddedDates,
    ) {}

    /**
     * What each connection serves before a save, and each metadata provider that can answer, for
     * {@see afterSave()}.
     *
     * @return list<ServedConnection>|null
     */
    public function beforeSave(): ?array
    {
        $served = $this->serving->snapshot();

        return $served === null ? null : [...$served, ...$this->providersTurnedOn->usable()];
    }

    /**
     * Queues the dating of the files and the merge of the titles a save left waiting, as
     * {@see afterSave()} does at its end. The dating is queued first, and the merge waits for it,
     * because the two tasks conflict.
     */
    public function queueConnectionUseRuns(): void
    {
        $this->rebuildFileAddedDates->launchWhenOwed()->log($this->resultHandler, __METHOD__);
        $this->rebuildTitleMetadata->launchForTitlesWaiting()->log($this->resultHandler, __METHOD__);
    }

    /**
     * Starts each connection unfilled on the libraries the save made it serve, queues the Update
     * of each connection that served no library before, owes each metadata provider the save turned
     * on its unanswered titles and queues Get Latest from it, and queues the dating of the files and
     * the merge of the titles the save left waiting.
     *
     * @param list<ServedConnection>|null $before
     * @return list<string> the names of the queued tasks
     */
    public function afterSave(?array $before): array
    {
        $queued = $this->queueUpdates($before);
        foreach ($before === null ? [] : $this->providersTurnedOn->oweTurnedOn($before) as $type) {
            $queued[] = $this->metadataProviderBackfill->queue($type);
        }
        $this->queueConnectionUseRuns();

        return $queued;
    }

    /**
     * @param list<ServedConnection>|null $before
     * @return list<string>
     */
    private function queueUpdates(?array $before): array
    {
        $libraryIdsByUpdate = [];
        foreach ($this->serving->startServing($before) as $started) {
            $role = ConnectionRole::forType($started['type']);
            $preset = match ($role) {
                ConnectionRole::MediaServer  => $started['type'],
                ConnectionRole::MediaManager => '',
                default                      => null,
            };
            if ($preset === null) {
                continue;
            }
            $libraryIdsByUpdate[$preset] = array_values(array_unique([...($libraryIdsByUpdate[$preset] ?? []), ...$started['library_ids']]));
        }
        $queued = [];
        foreach ($libraryIdsByUpdate as $type => $libraryIds) {
            $gates = $type === '' ? ScanGates::forcePopulateServarr() : ScanGates::forcePopulateMediaServer((string) $type);
            $this->logger->info(self::queuedLine(count($libraryIds), $gates->presetName()), LogCategory::forClass(self::class));
            $launched = $this->libraryScanService->launchForLibraries($libraryIds, $gates, null, 'auto')
                ->log($this->resultHandler, __METHOD__);
            if ($launched->isSuccess()) {
                $queued[] = $launched->getValue()->taskName;
            }
        }

        return $queued;
    }

    /** The line of the libraries a connection started serving, which a scan is queued over. */
    private static function queuedLine(int $libraries, string $scan): string
    {
        return sprintf(
            'A connection started serving %s, so %s is queued over %s.',
            CountFormatter::withNoun($libraries, 'library', 'libraries'),
            LogText::name($scan),
            CountFormatter::noun($libraries, 'it', 'them'),
        );
    }
}
