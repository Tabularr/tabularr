<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Services;

use App\Config\Model\PathMapper;
use App\Connections\Registry\ConnectionRunWatch;
use App\Connections\Servarr\Clients\LidarrAlbumClient;
use App\Connections\Servarr\Clients\ServarrFileRecordClient;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\FileRecords\DroppedFileRecord;
use App\Connections\Servarr\FileRecords\FileRecordPlan;
use App\Connections\Servarr\FileRecords\FileRecordPlanner;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Resolution\ServarrRunTitleReads;
use App\Connections\Servarr\Resolution\ServarrTitleResolver;
use App\Connections\Servarr\Updates\ServarrCommandProcessor;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\NameTrades;
use App\MediaManager\FileRecords\FileRecordDetails;
use App\MediaManager\FileRecords\ManagedFileRecord;
use App\MediaManager\FileRecords\MediaManagerFileRecords;
use App\MediaManager\FileRecords\OwedFileRecord;
use App\MediaManager\FileRecords\RecordBeforeRename;
use App\MediaManager\FileRecords\TitleFileRecords;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;

/**
 * Reads what Sonarr, Radarr, and Lidarr record for the files of a title, and gives renamed files their
 * records again, as {@see \App\MediaManager\FileRecords\KeptFileRecords} asks.
 *
 * A file whose record is for other episodes, another movie, or other tracks than it is to be, and a file
 * without a record, go through one Manual Import command for the whole title, which leaves each file where it
 * is with its name. Every other record is corrected by one write for the whole title, which changes the
 * details alone. A Manual Import deletes the subtitles and the NFO files that Sonarr recorded beside the
 * files it takes, so they are put aside for it, see {@see NameTrades::hold()}, and it does not take every
 * detail, so the records are read once more after it.
 *
 * None of these asks for a library scan or a metadata refresh.
 */
final class ServarrFileRecords implements MediaManagerFileRecords
{
    public function __construct(
        private readonly ServarrContextProcessor $contexts,
        private readonly ServarrTitleResolver $titles,
        private readonly MediaManagerSatelliteRepository $satellites,
        private readonly ServarrFileRecordClient $client,
        private readonly FileRecordPlanner $planner,
        private readonly LidarrAlbumClient $albums,
        private readonly ServarrCommandProcessor $commands,
        private readonly ServarrFilesClient $files,
        private readonly NameTrades $nameTrades,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        /**
         * The open run over files, which asks a connection that did not answer nothing more. Optional for the
         * tests that build the service without one, and the container names it.
         */
        private readonly ?ConnectionRunWatch $runWatch = null,
        /**
         * Keeps the series or the movie read before the files move for the library scan, and the one read after
         * it for the read into the library. Optional for the tests that build the service without one, and the
         * container names it.
         */
        private readonly ?ServarrRunTitleReads $runReads = null,
    ) {}

    public function types(): array
    {
        return ['sonarr', 'radarr', 'lidarr'];
    }

    public function read(string $titlePath): Result
    {
        $title = $this->titleAt($titlePath);
        if ($title->isFailureOrNoOp()) {
            return $title;
        }
        $read = $this->recordsOf($title->getValue()['context'], $title->getValue()['id'], $title->getValue()['item']);

        return $read->isFailure() ? $read : Result::successWithObject($read->getValue()['records'], 'The records of the files are read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    public function putBack(string $titlePath, array $files): Result
    {
        // The library scan gave the renamed files new IDs, and Radarr names the file it shows by its ID.
        $title = $this->titleAt($titlePath, again: true);
        if ($title->isNoOp()) {
            return Result::successWithArray([], 'The media manager holds no such title any more.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        if ($title->isFailure()) {
            return $title;
        }
        ['context' => $context, 'id' => $titleId, 'item' => $item] = $title->getValue();
        $read = $this->recordsOf($context, $titleId, $item);
        if ($read->isFailure()) {
            return $read;
        }
        $files = $this->withLaterReadRecords($context, $titleId, $read->getValue()['records'], $files);
        if ($files->isFailure()) {
            return $files;
        }
        $planned = $this->planner->plan($context, $titleId, $item, $read->getValue()['records'], $read->getValue()['entries'], $files->getValue());
        if ($planned->isFailure()) {
            return $planned;
        }
        $written = 0;
        $imports = [];
        $edits = [];
        foreach ($planned->getValue() as $plan) {
            $plan->needsImport() ? $imports[] = $plan : $edits[] = $plan;
        }
        if ($imports !== []) {
            // Radarr shows the file of a movie that it imported last.
            usort($imports, static fn(FileRecordPlan $a, FileRecordPlan $b): int => $a->isMain <=> $b->isMain);
            $imported = $this->import($context, $titleId, $imports);
            if ($imported->isFailure()) {
                return $imported;
            }
            $written = count($imports);
            $again = $this->read($titlePath);
            if (!$again->isSuccess()) {
                return self::notYet($context->label() . ' did not answer');
            }
            foreach ($imports as $plan) {
                $record = $again->getValue()->at($plan->path);
                if ($record === null || $record->on !== $plan->on) {
                    return self::notYet($context->label() . ' did not take the details of ' . basename($plan->path));
                }
                $edits[] = new FileRecordPlan($plan->path, $record, $plan->details, $plan->on);
            }
        }
        $bodies = [];
        foreach ($edits as $plan) {
            if ($plan->record !== null && !$plan->record->details->isSameAs($plan->details)) {
                $bodies[] = ['id' => $plan->record->id] + self::body($context, $plan->details);
            }
        }
        if ($bodies !== []) {
            $done = $this->client->write($context, $bodies);
            if ($done->isFailure()) {
                return $done;
            }
            $written = max($written, count($bodies));
        }
        if ($written > 0) {
            $this->files->invalidate($context, $titleId);
            $this->logger->info(sprintf(
                '%s keeps the details of %s of %s.',
                LogText::name($context->label()),
                CountFormatter::withNoun($written, 'renamed file', 'renamed files'),
                LogText::name(basename($titlePath)),
            ), LogCategory::forClass(self::class));
        }

        return Result::successWithArray(self::keptOf($files->getValue(), $read->getValue()['records'], $planned->getValue()), 'The renamed files have their records.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What each file's record was before its rename and what it is now, by the file's path, for the files whose
     * record is the one this rename gave them. A file whose record a person or the media manager changed since
     * is left out, and so is one whose earlier record nobody could read.
     *
     * @param non-empty-list<OwedFileRecord> $files
     * @param list<FileRecordPlan> $plans
     * @return array<string, RecordBeforeRename>
     */
    private static function keptOf(array $files, TitleFileRecords $records, array $plans): array
    {
        $planned = [];
        foreach ($plans as $plan) {
            $planned[$plan->path] = $plan->details;
        }
        $kept = [];
        foreach ($files as $file) {
            if ($file->own === null) {
                continue;
            }
            $record = $records->at($file->newPath, $file->own->id);
            $after = $planned[$file->newPath] ?? ($record?->id === $file->own->id ? $record->details : null);
            if ($after !== null) {
                $kept[$file->newPath] = new RecordBeforeRename($file->own->details, $after);
            }
        }

        return $kept;
    }

    /**
     * The files with the records that could not be read before the rename: the one the media manager still holds
     * under the same ID, or the one it dropped since, as its history holds it. Its history is asked for nothing
     * else, and a file it says nothing of keeps what Tabularr last read.
     *
     * @param non-empty-list<OwedFileRecord> $files
     * @return Result<non-empty-list<OwedFileRecord>>
     */
    private function withLaterReadRecords(ServarrContext $context, int $titleId, TitleFileRecords $records, array $files): Result
    {
        $dropped = null;
        foreach ($files as $index => $file) {
            $known = $file->own === null ? $file->known : null;
            if ($known === null) {
                continue;
            }
            $own = array_find($records->all(), static fn(ManagedFileRecord $record): bool => $record->id === $known['id']);
            if ($own === null) {
                $dropped ??= $this->client->dropped($context, $titleId);
                if ($dropped->isFailure()) {
                    return $dropped;
                }
                $mapper = (new PathMapper($context->getPathMappings()))->withRefusalLog($this->resultHandler, __METHOD__);
                $own = DroppedFileRecord::of($dropped->getValue(), $known, static fn(string $path): bool => array_any(
                    $mapper->toLocalCandidates($path),
                    static fn(string $local): bool => PathNormalizer::equalsOnDisk($local, $file->oldPath),
                ), $context->isRadarr() ? $titleId : 0);
            }
            if ($own !== null) {
                // The title holds the record or held it, which the rename could not know.
                $files[$index] = $file->with(['own' => $own, 'itemId' => $titleId, 'connectionId' => $records->connectionId]);
            }
        }

        return Result::successWithArray($files, 'The records read later are known.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** The resolution a library scan of the media manager reads from the size of a picture, such as "1920x800". */
    private static function resolutionOf(string $size): int
    {
        if (preg_match('/^(\d+)x(\d+)$/', $size, $found) !== 1) {
            return 0;
        }
        [$width, $height] = [(int) $found[1], (int) $found[2]];

        return match (true) {
            $width < 1 || $height < 1          => 0,
            $width > 3200 || $height > 2100    => 2160,
            $width > 1800 || $height > 1000    => 1080,
            $width > 1200 || $height > 700     => 720,
            default                            => 480,
        };
    }

    /**
     * The title the folder belongs to, a no-op when the media manager holds none there, or a failure when it
     * did not answer.
     *
     * @return Result<array{context: ServarrContext, id: int, item: array<string, mixed>}>
     */
    private function titleAt(string $titlePath, bool $again = false): Result
    {
        $context = $this->contexts->create($titlePath);
        if ($context === null) {
            return self::none($titlePath);
        }
        if ($again) {
            $this->runReads?->forget($context, $titlePath);
        }
        if ($this->runWatch?->mayAsk($context->getConnectionKey(), basename($titlePath)) === false) {
            $why = rtrim($this->runWatch->briefly($context->getConnectionKey()), '.');

            return self::notYet($why !== '' ? $why : $context->label() . ' did not answer');
        }
        $item = [];
        if ($context->isLidarr()) {
            $found = $this->satellites->findTitleByPath($titlePath, $context->getDbId())->log($this->resultHandler, __METHOD__);
            if ($found->isFailure()) {
                return self::notYet('the database did not answer');
            }
            $id = $found->getValue()['servarr_title_id'] ?? 0;
        } else {
            $read = $this->titles->resolve($context, $titlePath, sendOwedFolder: false)->log($this->resultHandler, __METHOD__);
            if ($read->isNoOp() || $read->isInvalidArgumentFailure()) {
                return self::none($titlePath);
            }
            if ($read->isFailure()) {
                return self::notYet($context->label() . ' did not answer');
            }
            $item = $read->getValue();
            $id = Cast::toInt($item['id'] ?? 0);
            $this->runReads?->remember($context, $titlePath, $item);
        }

        return $id < 1 ? self::none($titlePath)
            : Result::successWithArray(['context' => $context, 'id' => $id, 'item' => $item], 'The title is found.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<never> */
    private static function none(string $titlePath): Result
    {
        return Result::noOp('No media manager holds ' . LogText::path($titlePath) . ', so it records none of its files.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<never> Why the records wait, as it reads after "because". */
    private static function notYet(string $why): Result
    {
        return Result::dependencyFailure($why, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The records of the title's files, with the episodes or tracks they were read with.
     *
     * @param array<string, mixed> $item
     * @return Result<array{records: TitleFileRecords, entries: list<array<string, mixed>>}>
     */
    private function recordsOf(ServarrContext $context, int $titleId, array $item): Result
    {
        $files = $this->client->files($context, $titleId);
        if ($files->isFailure()) {
            return $files;
        }
        $entries = [];
        $on = [];
        $shown = 0;
        if ($context->isRadarr()) {
            // Every file Radarr records of a movie is on it, and it shows the one it names here.
            $shown = Cast::toInt($item['movieFileId'] ?? 0);
        } else {
            $read = $this->client->entries($context, $titleId);
            if ($read->isFailure()) {
                return $read;
            }
            $entries = $read->getValue();
            $fileKey = $context->isLidarr() ? 'trackFileId' : 'episodeFileId';
            foreach ($entries as $entry) {
                $on[Cast::toInt($entry[$fileKey] ?? 0)][] = Cast::toInt($entry['id'] ?? 0);
            }
        }
        $mapper = (new PathMapper($context->getPathMappings()))->withRefusalLog($this->resultHandler, __METHOD__);
        $byPath = [];
        $paths = [];
        foreach ($files->getValue() as $file) {
            $id = Cast::toInt($file['id'] ?? 0);
            $places = $context->isRadarr() ? [$titleId] : $on[$id] ?? [];
            sort($places);
            $media = is_array($file['mediaInfo'] ?? null) ? $file['mediaInfo'] : [];
            $record = new ManagedFileRecord($id, $places, FileRecordDetails::from($file), Cast::toString($media['audioLanguages'] ?? ''), $shown < 1 || $id === $shown, Cast::toInt($file['size'] ?? 0), self::resolutionOf(Cast::toString($media['resolution'] ?? '')));
            foreach ($mapper->toLocalCandidates(Cast::toString($file['path'] ?? '')) as $path) {
                $path = PathNormalizer::normalize($path);
                $key = PathNormalizer::onDiskKey($path);
                $byPath[$key][] = $record;
                $paths[$key] = $path;
            }
        }
        $records = new TitleFileRecords($context->getDbId() ?? 0, $titleId, $context->label(), $byPath, $paths, $context->isLidarr() || ($context->isRadarr() && count($files->getValue()) > 1));

        return Result::successWithArray(['records' => $records, 'entries' => $entries], 'The records of the files are read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Puts the files on their episodes, movie, or tracks with one Manual Import command, while the files beside
     * them wait in a hidden folder. Lidarr leaves the files beside a track alone.
     *
     * @param non-empty-list<FileRecordPlan> $plans
     * @return Result<null>
     */
    private function import(ServarrContext $context, int $titleId, array $plans): Result
    {
        $title = match ($context->getType()) {
            'sonarr' => ['seriesId' => $titleId],
            'radarr' => ['movieId' => $titleId],
            default  => $this->albumOf($context, $titleId),
        };
        if ($title === null) {
            return self::notYet($context->label() . ' did not answer');
        }
        $mapper = (new PathMapper($context->getPathMappings()))->withRefusalLog($this->resultHandler, __METHOD__);
        $bodies = [];
        foreach ($plans as $plan) {
            $path = $mapper->toUniqueRemote($plan->path);
            if ($path === null) {
                return self::notYet('more than one path mapping of ' . $context->label() . ' names the folder of ' . basename($plan->path));
            }
            $bodies[] = ['path' => $path] + $title + self::body($context, $plan->details) + match ($context->getType()) {
                'sonarr' => ['episodeIds' => $plan->on, 'releaseType' => count($plan->on) > 1 ? 'multiEpisode' : 'singleEpisode'],
                'radarr' => [],
                default  => ['trackIds' => $plan->on],
            };
        }
        $held = $context->isLidarr() ? null : $this->nameTrades->hold(array_map(static fn(FileRecordPlan $plan): string => $plan->path, $plans))->log($this->resultHandler, __METHOD__);
        if ($held?->isFailure() === true) {
            return self::notYet('the subtitles and other files beside the videos could not be put aside for it');
        }
        $waiting = $held === null ? null : $held->getValue();
        try {
            $imported = $this->commands->manualImportAndWait($context, $titleId, $bodies)->log($this->resultHandler, __METHOD__);
        } finally {
            if ($waiting !== null) {
                $this->nameTrades->releaseRest($waiting);
            }
        }

        return $imported->isFailure() ? self::notYet($context->label() . ' did not finish with the files') : Result::success();
    }

    /** @return array<string, mixed>|null What a Manual Import of Lidarr names an album by, or null when Lidarr did not answer. */
    private function albumOf(ServarrContext $context, int $albumId): ?array
    {
        $album = $this->albums->findAlbum($context, $albumId)->log($this->resultHandler, __METHOD__);
        if (!$album->isSuccess()) {
            return null;
        }
        $releases = is_array($album->getValue()['releases'] ?? null) ? $album->getValue()['releases'] : [];
        $release = array_find($releases, static fn(mixed $release): bool => is_array($release) && Cast::toBool($release['monitored'] ?? false));

        return [
            'artistId'                => Cast::toInt($album->getValue()['artistId'] ?? 0),
            'albumId'                 => $albumId,
            'albumReleaseId'          => is_array($release) ? Cast::toInt($release['id'] ?? 0) : 0,
            'disableReleaseSwitching' => true,
        ];
    }

    /** @return array<string, mixed> The details as a request holds them, with only what the record has. */
    private static function body(ServarrContext $context, FileRecordDetails $details): array
    {
        $body = ['quality' => $details->quality, 'releaseGroup' => $details->releaseGroup, 'indexerFlags' => $details->indexerFlags];
        if (!$context->isLidarr()) {
            $body['languages'] = $details->languages;
        }
        if ($context->isRadarr()) {
            $body['edition'] = $details->edition;
        }
        if ($context->isSonarr() && $details->releaseType !== '') {
            $body['releaseType'] = $details->releaseType;
        }
        if ($details->sceneName !== '') {
            $body['sceneName'] = $details->sceneName;
        }

        return $body;
    }
}
