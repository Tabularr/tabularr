<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Updates;

use App\Config\Model\PathMapper;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Servarr\Clients\ServarrMonitorClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Services\ServarrConnectionContextFactory;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\MediaManager\MediaManagerTrashUnmonitor;
use App\MediaManager\Models\MonitorTarget;
use App\MediaManager\Models\TrashUnmonitorPlan;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\Repositories\TrashUnmonitorRepository;

/**
 * Unmonitors what a trash removes, so Sonarr, Radarr or Lidarr does not download it again.
 *
 * {@see \App\Tasks\User\Manage\MoveToTrash} plans one title's files before any of them moves,
 * applies the plan, and only then trashes them. Unmonitoring after the move would leave a
 * window in which the application sees the file missing and still monitored.
 *
 * Sonarr unmonitors exactly the episodes in each trashed file, never the season or series.
 * Radarr unmonitors the movie when the trashed file is the one it tracks. Lidarr monitors
 * whole albums, so it unmonitors an album only when every track file of that album is in the
 * same trash, and refuses the album's files otherwise. A file the application does not track
 * needs nothing.
 *
 * Every read is live. A read or write that fails refuses the files it covers, because the
 * user asked for a trash that does not come back and a trash without the unmonitor would
 * break that silently.
 *
 * A restore hands the file back through {@see \App\MediaManager\TrashUnmonitorCoordinator},
 * which asks {@see monitorAgain()} for only what the trash switched off, and for an album only
 * once none of its files is still trashed.
 */
class ServarrTrashUnmonitorProcessor implements MediaManagerTrashUnmonitor
{
    public function __construct(
        private readonly ResultHandler $resultHandler,
        private readonly ServarrContextProcessor $contextProcessor,
        private readonly MediaManagerSatelliteRepository $satellites,
        private readonly ServarrMonitorClient $monitorClient,
        private readonly TrashUnmonitorRepository $unmonitored,
        private readonly ServarrConnectionContextFactory $contexts,
    ) {}

    public function types(): array
    {
        return ['radarr', 'sonarr', 'lidarr'];
    }

    /**
     * Decides what trashing these files of one title unmonitors.
     *
     * @param array<int, array{mediaFileId: int|null, path: string}> $files Every file of the title in this trash, by the caller's key.
     */
    public function plan(string $titlePath, array $files): TrashUnmonitorPlan
    {
        $mediaFileIds = array_map(static fn(array $file): ?int => $file['mediaFileId'], $files);

        $context = $this->contextProcessor->create($titlePath);
        if ($context === null) {
            return TrashUnmonitorPlan::nothing($titlePath, $mediaFileIds, 'No media manager covers "' . $titlePath . '", so nothing was unmonitored.');
        }
        $target = self::monitorTargetFor($context->getType());
        if ($target === null) {
            return TrashUnmonitorPlan::nothing($titlePath, $mediaFileIds, ConnectionTypeCatalog::label($context->getType()) . ' has nothing to unmonitor.');
        }

        $connection = self::describeConnection($context);
        if (!$context->notifiesOnChanges()) {
            return TrashUnmonitorPlan::refuseAll(
                $titlePath,
                $mediaFileIds,
                $connection . NameMark::fromStars(' has *Scan Requests* set to *Off* (') . NameMark::of(SettingsPath::Connections->value) . '), so it cannot be asked to unmonitor this file.',
            );
        }
        $connectionId = $context->getDbId();
        if ($connectionId === null || $connectionId < 1) {
            return TrashUnmonitorPlan::refuseAll($titlePath, $mediaFileIds, $connection . NameMark::fromStars(' has not been synced yet, so this file cannot be unmonitored. Run *Scan & Update* first.'));
        }

        $title = $this->satellites->findTitleByPath($titlePath, $connectionId)->log($this->resultHandler, __METHOD__);
        if ($title->isFailure()) {
            return TrashUnmonitorPlan::refuseAll($titlePath, $mediaFileIds, 'Could not read which ' . $context->getEntityLabel() . ' this file belongs to: ' . $title->getMessage());
        }
        $row = $title->getValue();
        if ($row !== null && $row['servarr_title_id'] > 0 && $row['connection_id'] !== $connectionId) {
            return TrashUnmonitorPlan::refuseAll($titlePath, $mediaFileIds, 'Unmonitoring was refused because the title ID belongs to a different connection.');
        }
        $itemId = $row['servarr_title_id'] ?? 0;
        if ($itemId < 1) {
            return TrashUnmonitorPlan::refuseAll(
                $titlePath,
                $mediaFileIds,
                $connection . ' had no ' . $context->getEntityLabel() . NameMark::fromStars(' for this folder at the last sync, so this file cannot be unmonitored. Run *Scan & Update*, or trash it without unmonitoring.'),
            );
        }

        $paths = array_map(static fn(array $file): string => $file['path'], $files);
        $planned = match ($target) {
            MonitorTarget::Episode => $this->planEpisodes($context, $itemId, $paths),
            MonitorTarget::Movie => $this->planMovie($context, $itemId, $paths),
            MonitorTarget::Album => $this->planAlbum($context, $itemId, $paths),
        };
        $planned->log($this->resultHandler, __METHOD__);
        if ($planned->isFailure()) {
            return TrashUnmonitorPlan::refuseAll($titlePath, $mediaFileIds, $planned->getMessage());
        }

        /** @var array{unmonitor: list<int>, items: array<int, list<int>>, refusals: array<int, string>, note: string} $value */
        $value = $planned->getValue();

        return new TrashUnmonitorPlan(
            $titlePath,
            $target,
            $value['unmonitor'],
            $value['items'],
            $mediaFileIds,
            $value['refusals'],
            [$value['note']],
            $connectionId,
        );
    }

    /**
     * Switches off what the plan names and records it against each file, before any file
     * moves. A failure means nothing was unmonitored and the plan's files must stay put.
     *
     * A record that fails after the remote unmonitor would leave an item no restore can
     * monitor again, so the plan's items are monitored again and the records already
     * written are released. When monitoring again fails too, the message names the items
     * that remain unmonitored.
     *
     * @return Result<null>
     */
    public function apply(TrashUnmonitorPlan $plan): Result
    {
        if ($plan->target === null || $plan->unmonitor === []) {
            return Result::noOp('Nothing to unmonitor.');
        }
        $context = $this->contextProcessor->create($plan->titlePath);
        $connectionId = $context?->getDbId() ?? 0;
        if ($context === null || $connectionId < 1) {
            return Result::runtimeFailure('The media manager connection for "' . LogText::path($plan->titlePath) . '" went away before the unmonitor. The file stays in place.');
        }

        if ($plan->connectionId !== $connectionId) {
            return Result::runtimeFailure('Unmonitoring was refused because the title uses a different connection than its plan. The files stay in place.');
        }

        $set = $this->monitorClient->setMonitored($context, $plan->target, $plan->unmonitor, false)
            ->log($this->resultHandler, __METHOD__);
        if ($set->isFailure()) {
            return Result::runtimeFailure($set->getMessage() . ' The file stays in place, so it is not downloaded again.')->withCause($set);
        }

        // A file this app has no row for cannot be restored through it, so there is nothing to
        // monitor again later and no row to write.
        $attemptedFileIds = [];
        foreach ($plan->itemsByKey as $key => $items) {
            $mediaFileId = $plan->mediaFileIds[$key] ?? null;
            if ($mediaFileId === null || $mediaFileId < 1 || $items === []) {
                continue;
            }
            $attemptedFileIds[] = $mediaFileId;
            $record = $this->unmonitored->record($mediaFileId, $connectionId, $plan->target, $items)
                ->log($this->resultHandler, __METHOD__);
            if (!$record->isFailure()) {
                continue;
            }

            $recovered = $this->monitorClient->setMonitored($context, $plan->target, $plan->unmonitor, true)
                ->log($this->resultHandler, __METHOD__);
            $message = 'Could not record the unmonitor for media file ' . $mediaFileId . ': ' . $record->getMessage()
                . ' The files stay in place.';
            if ($recovered->isFailure()) {
                return Result::runtimeFailure($message . ' ' . self::describeConnection($context) . ' '
                    . $plan->target->value . ' IDs ' . implode(', ', $plan->unmonitor) . ' remain unmonitored. '
                    . $recovered->getMessage())->withCause($record);
            }

            foreach (array_unique($attemptedFileIds) as $attemptedFileId) {
                $released = $this->unmonitored->release($attemptedFileId)->log($this->resultHandler, __METHOD__);
                if ($released->isFailure()) {
                    $message .= ' Could not clear the unmonitor record for media file ' . $attemptedFileId . ': ' . $released->getMessage();
                }
            }

            return Result::runtimeFailure($message . ' ' . $recovered->getMessage())->withCause($record);
        }

        return $set;
    }

    public function monitorAgain(Connection $connection, int $connectionId, MonitorTarget $target, array $remoteIds, ?string $restoredPath): ?string
    {
        $context = $this->contexts->fromConnection($connection, $connectionId);
        if ($context === null || !$context->notifiesOnChanges()) {
            return null;
        }
        $notes = [];
        $ids = $restoredPath === null ? $remoteIds : $this->stillOfThePath($context, $target, $remoteIds, $restoredPath, $notes);
        if ($ids === []) {
            return implode(' ', $notes);
        }
        $set = $this->monitorClient->setMonitored($context, $target, $ids, true)->log($this->resultHandler, __METHOD__);
        $notes[] = $set->isFailure() ? $set->getMessage() . ' It stays unmonitored.' : $set->getMessage();

        return implode(' ', $notes);
    }

    /**
     * The recorded ids whose item the media manager still holds in a folder that holds the
     * restored file, with a note for each id left out.
     *
     * @param list<int> $remoteIds
     * @param list<string> $notes
     * @return list<int>
     */
    private function stillOfThePath(ServarrContext $context, MonitorTarget $target, array $remoteIds, string $restoredPath, array &$notes): array
    {
        $mapper = (new PathMapper($context->getPathMappings()))->withRefusalLog($this->resultHandler, __METHOD__);
        $kept = [];
        foreach ($remoteIds as $remoteId) {
            $folder = $this->monitorClient->folderOf($context, $target, $remoteId)->log($this->resultHandler, __METHOD__);
            if ($folder->isFailure()) {
                $notes[] = rtrim($folder->getMessage()) . ' It stays unmonitored.';
                continue;
            }
            $holds = false;
            foreach ($mapper->toLocalCandidates($folder->getValue()) as $candidate) {
                $holds = $holds || PathNormalizer::isAncestorOrEqualOnDisk($candidate, $restoredPath);
            }
            if ($holds) {
                $kept[] = $remoteId;
                continue;
            }
            $notes[] = sprintf(
                '%s holds %s %d in "%s" now, which is not the folder of the restored file, so it stays unmonitored.',
                trim($context->getConnectionName()) !== '' ? $context->getConnectionName() : ConnectionTypeCatalog::label($context->getType()),
                $target->value,
                $remoteId,
                $folder->getValue(),
            );
        }

        return $kept;
    }

    /** The item the given type monitors: Sonarr episodes, Radarr movies and Lidarr albums. Null for any other type. */
    public static function monitorTargetFor(string $type): ?MonitorTarget
    {
        return match ($type) {
            'sonarr' => MonitorTarget::Episode,
            'radarr' => MonitorTarget::Movie,
            'lidarr' => MonitorTarget::Album,
            default => null,
        };
    }

    /**
     * Sonarr: the monitored episodes of every trashed file Sonarr tracks.
     *
     * @param array<int, string> $paths
     * @return Result<array{unmonitor: list<int>, items: array<int, list<int>>, refusals: array<int, string>, note: string}>
     */
    private function planEpisodes(ServarrContext $context, int $seriesId, array $paths): Result
    {
        $files = $this->monitorClient->episodeFiles($context, $seriesId);
        if ($files->isFailure()) {
            return $files;
        }
        $episodes = $this->monitorClient->episodes($context, $seriesId);
        if ($episodes->isFailure()) {
            return $episodes;
        }

        $matched = $this->matchFiles($context, $files->getValue(), $paths);
        /** @var array<int, list<array{id: int, monitored: bool}>> $byFile */
        $byFile = [];
        foreach ($episodes->getValue() as $episode) {
            if ($episode['episodeFileId'] > 0) {
                $byFile[$episode['episodeFileId']][] = ['id' => $episode['id'], 'monitored' => $episode['monitored']];
            }
        }

        $items = [];
        foreach ($matched as $key => $remoteFileId) {
            $monitored = array_values(array_map(
                static fn(array $episode): int => $episode['id'],
                array_filter($byFile[$remoteFileId] ?? [], static fn(array $episode): bool => $episode['monitored']),
            ));
            if ($monitored !== []) {
                $items[$key] = $monitored;
            }
        }
        $unmonitor = array_values(array_unique(array_merge([], ...array_values($items))));

        return Result::successWithArray([
            'unmonitor' => $unmonitor,
            'items' => $items,
            'refusals' => [],
            'note' => sprintf(
                'Sonarr tracks %s of the %s trashed files; %s monitored episodes to unmonitor.',
                CountFormatter::format(count($matched)),
                CountFormatter::format(count($paths)),
                CountFormatter::format(count($unmonitor)),
            ),
        ]);
    }

    /**
     * Radarr: the movie, when its tracked file is among the trashed ones and it is monitored.
     *
     * @param array<int, string> $paths
     * @return Result<array{unmonitor: list<int>, items: array<int, list<int>>, refusals: array<int, string>, note: string}>
     */
    private function planMovie(ServarrContext $context, int $movieId, array $paths): Result
    {
        $movie = $this->monitorClient->movie($context, $movieId);
        if ($movie->isFailure()) {
            return $movie;
        }
        $value = $movie->getValue();
        $remote = $value['fileId'] > 0 ? [['id' => $value['fileId'], 'path' => $value['filePath']]] : [];
        $matched = $this->matchFiles($context, $remote, $paths);

        $items = [];
        if ($matched !== [] && $value['monitored']) {
            foreach (array_keys($matched) as $key) {
                $items[$key] = [$movieId];
            }
        }

        return Result::successWithArray([
            'unmonitor' => $items === [] ? [] : [$movieId],
            'items' => $items,
            'refusals' => [],
            'note' => match (true) {
                $matched === [] => 'Radarr tracks none of the trashed files, so the movie stays as it is.',
                !$value['monitored'] => 'Radarr already leaves this movie unmonitored.',
                default => 'Radarr movie ' . $movieId . ' to unmonitor.',
            },
        ]);
    }

    /**
     * Lidarr: the album, only when every track file it holds is in this trash.
     *
     * @param array<int, string> $paths
     * @return Result<array{unmonitor: list<int>, items: array<int, list<int>>, refusals: array<int, string>, note: string}>
     */
    private function planAlbum(ServarrContext $context, int $albumId, array $paths): Result
    {
        $trackFiles = $this->monitorClient->albumTrackFiles($context, $albumId);
        if ($trackFiles->isFailure()) {
            return $trackFiles;
        }
        $remote = $trackFiles->getValue();
        $matched = $this->matchFiles($context, $remote, $paths);
        if ($matched === []) {
            return Result::successWithArray([
                'unmonitor' => [],
                'items' => [],
                'refusals' => [],
                'note' => 'Lidarr tracks none of the trashed files, so the album stays as it is.',
            ]);
        }

        $missing = count($remote) - count(array_unique($matched));
        if ($missing > 0) {
            $reason = sprintf(
                'Lidarr unmonitors whole albums, and %s of this album %s not in this trash. Trash the whole album, or'
                . ' trash it without unmonitoring.',
                CountFormatter::withNoun($missing, 'track', 'tracks'),
                $missing === 1 ? 'is' : 'are',
            );

            return Result::successWithArray([
                'unmonitor' => [],
                'items' => [],
                'refusals' => array_fill_keys(array_keys($matched), $reason),
                'note' => $reason,
            ]);
        }

        $monitored = $this->monitorClient->albumMonitored($context, $albumId);
        if ($monitored->isFailure()) {
            return $monitored;
        }
        if (!$monitored->getValue()) {
            return Result::successWithArray([
                'unmonitor' => [],
                'items' => [],
                'refusals' => [],
                'note' => 'Lidarr already leaves this album unmonitored.',
            ]);
        }

        return Result::successWithArray([
            'unmonitor' => [$albumId],
            'items' => array_map(static fn(): array => [$albumId], $matched),
            'refusals' => [],
            'note' => 'Lidarr album ' . $albumId . ' to unmonitor.',
        ]);
    }

    /**
     * The media manager's file id for each local path it tracks, through the connection's
     * path mappings.
     *
     * @param list<array{id: int, path: string}> $remoteFiles
     * @param array<int, string> $paths
     * @return array<int, int> Remote file id by the caller's key.
     */
    private function matchFiles(ServarrContext $context, array $remoteFiles, array $paths): array
    {
        $mapper = (new PathMapper($context->getPathMappings()))->withRefusalLog($this->resultHandler, __METHOD__);
        /** @var array<string, int> $byLocal */
        $byLocal = [];
        foreach ($remoteFiles as $file) {
            foreach ($mapper->toLocalCandidates($file['path']) as $candidate) {
                $byLocal[PathNormalizer::onDiskKey($candidate)] = $file['id'];
            }
        }

        $matched = [];
        foreach ($paths as $key => $path) {
            $remoteId = $byLocal[PathNormalizer::onDiskKey($path)] ?? null;
            if ($remoteId !== null) {
                $matched[$key] = $remoteId;
            }
        }

        return $matched;
    }

    /** Names one connection the way its card does, as `Sonarr (Main)`. */
    private static function describeConnection(ServarrContext $context): string
    {
        $product = ConnectionTypeCatalog::label($context->getType());
        $name = trim($context->getConnectionName());

        return $name !== '' ? $product . ' (' . $name . ')' : $product;
    }
}
