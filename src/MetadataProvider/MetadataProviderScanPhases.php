<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\ScanFence;
use App\Library\Scanner\ScanPaths;
use App\MetadataProvider\Models\MetadataProviderPassKind;
use App\MetadataProvider\Repositories\MetadataProviderOwedFetchRepository;
use App\MetadataProvider\Repositories\MetadataProviderSourceIdRepository;

/**
 * Runs one metadata provider type's scan phase over each of its usable connections, with the
 * scope its pass kind names. See docs/LIBRARY_SCAN_CONTRACT.md "Metadata providers".
 *
 * A `Changed` pass covers the scan's changed titles and nothing wider, so a plain scan that
 * found nothing new fetches only what the owed list holds. Every pass but the refresh owes each
 * changed title it could not answer for, so the next scan that covers it takes it up again. A scan
 * whose enrichment runs in lanes runs each provider as a lane of its own, which takes its scope
 * from {@see scopeOf()}. A scan without lanes runs the phase here, after every media manager and
 * media server phase and before the scan's final merge.
 */
class MetadataProviderScanPhases
{
    public function __construct(
        private readonly ProviderAvailability $availability,
        private readonly MetadataProviderTitleSync $sync,
        private readonly MetadataProviderSourceIdRepository $sourceIds,
        private readonly MediaIdentityRepository $identities,
        private readonly TitlePathResolver $titlePaths,
        private readonly ResultHandler $resultHandler,
        private readonly MetadataProviderOwedFetchRepository $owed,
        private readonly ConnectionRepository $connections,
    ) {}

    /**
     * The stats of each connection's pass, keyed by connection config key.
     *
     * Inside a fence over selected paths the pass works only the titles the fence holds, the
     * owed list among them, as docs/LIBRARY_SCAN_CONTRACT.md "A scan over selected paths stays
     * inside them" says. A `Refresh` pass belongs to Get Recent Changes from Metadata Providers
     * alone, which reads each provider's change feed for the whole library whatever paths its run
     * names, so the fence changes nothing it does.
     *
     * @param ScanPaths $changedTitlePaths The scan's changed-title ledger.
     * @param bool $recheck Whether the pass writes only what differs, as Deep Scan & Update's does.
     * @return array<string, MetadataProviderSyncStats>
     */
    public function run(
        string $type,
        MetadataProviderPassKind $kind,
        ScanPaths $changedTitlePaths,
        ScanFence $fence,
        WorkProgressListener $progress,
        bool $recheck = false,
    ): array {
        $connections = $this->availability->usableConnections($type);
        if ($connections === []) {
            return [];
        }

        ['scope' => $scope, 'found' => $found, 'wholeLibrary' => $wholeLibrary, 'inside' => $inside] = $this->scopeOf($kind, $changedTitlePaths, $fence);
        $out = [];
        foreach ($connections as $connection) {
            $result = $kind === MetadataProviderPassKind::Refresh
                ? $this->sync->refreshChanged($connection, $progress)
                : $this->sync->syncTitles($connection, $scope, $kind === MetadataProviderPassKind::Every, $wholeLibrary, $progress, $kind->searches(), $found, $inside, $recheck);
            $result->log($this->resultHandler, __METHOD__);
            if ($result->isSuccess()) {
                $out[$connection->id] = $result->getValue();
            }
        }

        return $out;
    }

    /**
     * The titles a pass of the kind works, the titles the scan found among them, whether the
     * scope is the whole library, and the titles inside the fence, which are null when the
     * fence holds every library or the pass is a `Refresh`, which reads the whole library.
     *
     * @param ScanPaths $changedTitlePaths The scan's changed-title ledger.
     * @return array{scope: list<int>, found: list<int>, wholeLibrary: bool, inside: list<int>|null}
     */
    public function scopeOf(MetadataProviderPassKind $kind, ScanPaths $changedTitlePaths, ScanFence $fence): array
    {
        $wholeLibrary = $fence->coversEveryLibrary();
        $directories = $fence->paths() ?? [];
        $inside = $wholeLibrary || $kind === MetadataProviderPassKind::Refresh ? null : $this->scope($directories, false);
        $found = $kind === MetadataProviderPassKind::Refresh ? [] : $this->idsAtPaths($changedTitlePaths->paths);
        $scope = match (true) {
            $kind === MetadataProviderPassKind::Refresh, $kind === MetadataProviderPassKind::Owed => [],
            $kind === MetadataProviderPassKind::Changed => $found,
            default => $inside ?? $this->scope($directories, true),
        };

        return ['scope' => $scope, 'found' => $found, 'wholeLibrary' => $wholeLibrary, 'inside' => $inside];
    }

    /**
     * The movie and series titles at the given title paths, which a provider lane adds to its
     * pass as the scan finds them.
     *
     * @param list<string> $titlePaths
     * @return list<int>
     */
    public function titleIdsAt(array $titlePaths): array
    {
        return $this->idsAtPaths($titlePaths);
    }

    /**
     * Owes each usable connection of the type a fetch of the movie and series titles at the
     * given paths, for a scan whose provider lane ended before it answered for them.
     *
     * @param list<string> $titlePaths
     */
    public function oweFound(string $type, array $titlePaths): void
    {
        $titleIds = $this->idsAtPaths($titlePaths);
        if ($titleIds === []) {
            return;
        }
        $connectionIds = [];
        foreach ($this->availability->usableConnections($type) as $connection) {
            $id = $this->connections->getIdByConfigKey($connection->id)->log($this->resultHandler, __METHOD__);
            if ($id->isSuccess()) {
                $connectionIds[] = $id->getValue();
            }
        }
        $this->owed->owe($connectionIds, $titleIds)->log($this->resultHandler, __METHOD__);
    }

    /**
     * The title ids a `Missing` or `Every` pass covers.
     *
     * @param list<string> $directories
     * @return list<int>
     */
    private function scope(array $directories, bool $wholeLibrary): array
    {
        if ($wholeLibrary) {
            $all = $this->sourceIds->allTitleIds()->log($this->resultHandler, __METHOD__);

            return $all->isSuccess() ? $all->getValue() : [];
        }

        $under = $this->identities->findTitleIdsUnderPaths($directories)->log($this->resultHandler, __METHOD__);
        $ids = $under->isSuccess() ? array_map(intval(...), $under->getValue()) : [];
        // A directory below a title, such as a season folder, does not contain the title's own
        // path, so its title is added by path, as the final merge adds it.
        $titlePaths = [];
        foreach ($directories as $directory) {
            $titlePath = $this->titlePaths->getTitlePath($directory);
            if ($titlePath !== '') {
                $titlePaths[] = $titlePath;
            }
        }

        return array_values(array_unique([...$ids, ...$this->idsAtPaths($titlePaths)]));
    }

    /**
     * @param list<string> $titlePaths
     * @return list<int>
     */
    private function idsAtPaths(array $titlePaths): array
    {
        if ($titlePaths === []) {
            return [];
        }
        $identities = $this->identities->findTitleIdentitiesByPaths(array_values(array_unique($titlePaths)))->log($this->resultHandler, __METHOD__);
        if ($identities->isFailure()) {
            return [];
        }
        $ids = [];
        foreach ($identities->getValue() as $identity) {
            if (!$identity['music']) {
                $ids[] = $identity['id'];
            }
        }

        return $ids;
    }
}
