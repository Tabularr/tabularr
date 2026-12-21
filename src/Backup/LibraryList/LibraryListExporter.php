<?php

declare(strict_types=1);

namespace App\Backup\LibraryList;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CsvWriter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\EpisodeCode;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\History\FileHistoryStatus;
use App\Library\History\FileRemoval;
use App\Library\History\FileRemovalWording;
use App\Library\History\HistoryFile;
use App\Library\History\HistoryScope;
use App\Library\History\HistoryTitle;
use App\Library\History\LibraryHistoryRepository;
use App\Library\History\TitleHistoryStatus;
use App\Tasks\Execution\TaskRegistry;

/**
 * Writes a library list: a CSV of every title, a gzipped CSV of every file, and the import
 * list files Radarr, Sonarr and Lidarr read, so a person who loses their media can add it all
 * again.
 *
 * Everything is written into a hidden staging folder beside the exports and moved into place
 * with one rename, so a reader never meets half an export. Older exports beyond
 * `backups.library_list_retention_count` are then deleted. The lists read the history, so a
 * past day lists what was there then, each file marked by whether it is still here.
 */
class LibraryListExporter
{
    /** The prefix of a staging folder, which the next export deletes when a run left one. */
    private const string STAGING_PREFIX = '.library-list-partial-';

    /** The suffix of the lock file beside a staging folder, held while its export writes. */
    private const string LOCK_SUFFIX = AppDataRoot::LOCK_SUFFIX;

    /** The file Radarr's Custom Lists reads, each item's `id` a TMDB id. */
    public const string RADARR_LIST = 'radarr-list.json';

    /** The file Sonarr's Custom List reads, by TheTVDB id. */
    public const string SONARR_LIST = 'sonarr-list.json';

    /** The file Lidarr's Custom List reads, by MusicBrainz artist id. */
    public const string LIDARR_LIST = 'lidarr-list.json';

    private const array ID_COLUMNS = ['TMDB', 'TheTVDB', 'IMDb', 'MusicBrainz Artist', 'MusicBrainz Release Group'];

    public function __construct(
        private readonly LibraryHistoryRepository $history,
        private readonly LibraryListTitleFacts $titleFacts,
        private readonly LibraryListFolder $folder,
        private readonly LibraryListArchive $archive,
        private readonly DateFormatterFactory $dateFormatterFactory,
        private readonly TaskRegistry $taskRegistry,
        private readonly Config $config,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** The titles CSV's name for a day. */
    public static function titlesFileName(string $forDate): string
    {
        return 'tabularr-titles-' . $forDate . '.csv';
    }

    /** The files CSV's name for a day, gzipped. */
    public static function filesFileName(string $forDate): string
    {
        return 'tabularr-files-' . $forDate . '.csv.gz';
    }

    /** The configured time zone, which the request's day and every date in the files use. */
    public function timezone(): \DateTimeZone
    {
        return $this->dateFormatterFactory->create()->timezone();
    }

    /**
     * Writes one export and prunes the oldest beyond the retention count.
     *
     * A failure leaves no export behind, and its caller says what failed where a person reads it.
     *
     * @param (callable(int, string): void)|null $progress Called with a percentage and a sentence.
     * @return Result<LibraryListExport>
     */
    public function export(LibraryListRequest $request, ?callable $progress = null): Result
    {
        $progress ??= static function (int $percent, string $message): void {};
        $dir = $this->folder->path();
        $this->logger->info('Writing a library list for ' . $request->forDate . ' into ' . LogText::path($dir) . '.', LogCategory::forClass(self::class));

        $ready = $this->prepareFolder($dir, $request);
        if ($ready->isFailure()) {
            return $ready;
        }

        // The lock comes before the folder, so a staging folder another export is still writing
        // always has a held lock beside it, and {@see clearAbandonedStaging()} leaves it alone.
        $staging = $dir . '/' . self::STAGING_PREFIX . bin2hex(random_bytes(4));
        $lock = self::holdLock($staging);
        if ($lock === null || !@mkdir($staging, 0775)) {
            self::releaseLock($staging, $lock);
            return $this->failure('The Library List Folder ' . $dir . ' could not be written to.');
        }

        $written = $this->writeFiles($staging, $request, $progress);
        $export = $written->isFailure() ? $written : $this->place($dir, $staging, $written->getValue());
        if ($export->isFailure()) {
            $this->removeStaging($staging);
        }
        self::releaseLock($staging, $lock);
        if ($export->isFailure()) {
            return $export;
        }

        $this->archive->prune($this->config->settingInt('backups.library_list_retention_count'));

        return $export;
    }

    /**
     * Refuses a folder inside a library or one that is not there, and clears staging folders a
     * killed run left behind. The data root's own folder is made on first use.
     *
     * @return Result<null>
     */
    private function prepareFolder(string $dir, LibraryListRequest $request): Result
    {
        $refusal = $this->folder->refusal($dir);
        if ($refusal !== null) {
            return $this->failure($refusal);
        }
        if (!is_dir($dir) && $this->folder->isDefault()) {
            @mkdir($dir, 0775, true);
        }
        if (!is_dir($dir)) {
            return $this->failure('The Library List Folder ' . $dir . ' does not exist.');
        }

        $first = $this->history->firstIndexedAt()->log($this->resultHandler, __METHOD__);
        if ($first->isFailure()) {
            return $first;
        }
        $firstAt = $first->getValue();
        if ($firstAt === null) {
            return $this->failure('No library has been scanned yet, so there is nothing to list. Scan a library first.');
        }
        if ($request->at < $firstAt) {
            $earliest = (new \DateTimeImmutable('@' . $firstAt))->setTimezone($this->timezone())->format('Y-m-d');
            return $this->failure('The library holds nothing on ' . $request->forDate . '. The earliest date is ' . $earliest . ', when this database first scanned the library.');
        }

        $this->clearAbandonedStaging($dir);

        return Result::success(NameMark::fromStars('*Library List Folder* ready.'), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param callable(int, string): void $progress
     * @return Result<LibraryListExport> An export whose path is the staging folder.
     */
    private function writeFiles(string $staging, LibraryListRequest $request, callable $progress): Result
    {
        $dates = $this->dateFormatterFactory->create();
        $facts = $this->titleFacts->load()->log($this->resultHandler, __METHOD__);
        if ($facts->isFailure()) {
            return $facts;
        }

        $progress(10, 'Listing every file the library held on ' . $request->forDate . '.');
        $filesName = self::filesFileName($request->forDate);
        $titleRemovals = [];
        $files = $this->writeFilesCsv($staging . '/' . $filesName, $request, $dates, $titleRemovals);
        if ($files->isFailure()) {
            return $files;
        }

        $progress(70, 'Listing every title with its IDs.');
        $titlesName = self::titlesFileName($request->forDate);
        $lists = ['movies' => [], 'series' => [], 'artists' => []];
        $titles = $this->writeTitlesCsv($staging . '/' . $titlesName, $request, $dates, $titleRemovals, $lists);
        if ($titles->isFailure()) {
            return $titles;
        }

        $progress(90, 'Writing the Radarr, Sonarr, and Lidarr list files.');
        foreach ([self::RADARR_LIST => $lists['movies'], self::SONARR_LIST => $lists['series'], self::LIDARR_LIST => $lists['artists']] as $name => $items) {
            $wrote = $this->writeJson($staging . '/' . $name, array_values($items));
            if ($wrote->isFailure()) {
                return $wrote;
            }
        }

        $fileNames = [$titlesName, $filesName, self::RADARR_LIST, self::SONARR_LIST, self::LIDARR_LIST];
        $size = 0;
        foreach ($fileNames as $name) {
            $size += (int) @filesize($staging . '/' . $name);
        }

        return Result::successWithObject(new LibraryListExport(
            basename($staging),
            $staging,
            time(),
            $request->forDate,
            $request->removedOnly,
            $request->trigger,
            $titles->getValue(),
            $files->getValue(),
            $size,
            $fileNames,
        ), 'Library list files written.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Streams every file into the gzipped files CSV, and keeps each title's latest removal for
     * the titles CSV's Why column.
     *
     * @param array<int, FileRemoval> $titleRemovals
     * @return Result<int> The files listed.
     */
    private function writeFilesCsv(string $path, LibraryListRequest $request, DateFormatter $dates, array &$titleRemovals): Result
    {
        $stream = @gzopen($path, 'wb' . SettingsRegistry::ARCHIVE_COMPRESSION_LEVEL);
        if ($stream === false) {
            return $this->failure('The files list ' . $path . ' could not be created.');
        }

        $csv = new CsvWriter($stream);
        $csv->writeRow(['Status', 'Kind', 'Title', 'Year', ...self::ID_COLUMNS, 'Season', 'Episode', 'Disc', 'Track', 'Path', 'Size', 'Added', 'Indexed', 'Removed', 'Why']);
        $streamed = $this->history->streamFilesAt(
            $request->at,
            HistoryScope::everyLibrary(),
            $request->removedOnly,
            function (HistoryFile $file) use ($csv, $dates, &$titleRemovals): bool {
                $csv->writeRow($this->fileRow($file, $dates));
                $removal = $file->removal;
                $titleId = $file->title->id;
                if ($removal !== null && (!isset($titleRemovals[$titleId]) || $removal->removedAt > $titleRemovals[$titleId]->removedAt)) {
                    $titleRemovals[$titleId] = $removal;
                }
                return true;
            },
        )->log($this->resultHandler, __METHOD__);

        $finished = $csv->finish()->log($this->resultHandler, __METHOD__);
        $closed = gzclose($stream);
        if ($streamed->isFailure()) {
            return $streamed;
        }
        if ($finished->isFailure() || !$closed) {
            return $this->failure('The files list ' . $path . ' could not be written. The disk may be full.');
        }

        return $streamed;
    }

    /**
     * Streams every title into the titles CSV, and gathers the import list items as it goes.
     *
     * @param array<int, FileRemoval> $titleRemovals
     * @param array{movies: array<string, array<string, int|string>>, series: array<string, array<string, int|string>>, artists: array<string, array<string, int|string>>} $lists
     * @return Result<int> The titles listed.
     */
    private function writeTitlesCsv(string $path, LibraryListRequest $request, DateFormatter $dates, array $titleRemovals, array &$lists): Result
    {
        $stream = @fopen($path, 'wb');
        if ($stream === false) {
            return $this->failure('The titles list ' . $path . ' could not be created.');
        }

        $csv = new CsvWriter($stream);
        $csv->writeRow([
            'Status', 'Kind', 'Title', 'Year', ...self::ID_COLUMNS, 'Library', 'Root Folder', 'Title Folder',
            'Quality Profile', 'Monitored', 'Files Then', 'Files Now', 'Size Then', 'Removed', 'Why',
        ]);
        $streamed = $this->history->streamTitlesAt(
            $request->at,
            HistoryScope::everyLibrary(),
            $request->removedOnly,
            function (HistoryTitle $title) use ($csv, $dates, $titleRemovals, &$lists): bool {
                $csv->writeRow($this->titleRow($title, $dates, $titleRemovals[$title->title->id] ?? null));
                self::addToLists($title, $lists);
                return true;
            },
        )->log($this->resultHandler, __METHOD__);

        $finished = $csv->finish()->log($this->resultHandler, __METHOD__);
        $closed = fclose($stream);
        if ($streamed->isFailure()) {
            return $streamed;
        }
        if ($finished->isFailure() || !$closed) {
            return $this->failure('The titles list ' . $path . ' could not be written. The disk may be full.');
        }

        return $streamed;
    }

    /** @return list<string|int|null> */
    private function fileRow(HistoryFile $file, DateFormatter $dates): array
    {
        $title = $file->title;
        $kind = $title->kind;
        [$volume, $entry] = self::episodeCells($file->episodes);
        $isSeries = $kind === MediaKind::Series;
        $isMusic = $kind === MediaKind::Music;

        return [
            self::fileStatusLabel($file->status),
            $kind === null ? '' : ucfirst($kind->titleKind()),
            $title->title,
            $title->year,
            ...self::idCells($file->title->tmdbId, $file->title->tvdbId, $file->title->imdbId, $file->title->musicbrainzArtistId, $file->title->musicbrainzReleaseGroupId),
            $isSeries ? $volume : null,
            $isSeries ? $entry : null,
            $isMusic ? $volume : null,
            $isMusic ? $entry : null,
            $file->path,
            $file->size,
            $file->mtime === null ? '' : $dates->logLine($file->mtime, ''),
            $dates->logLine($file->indexedAt, ''),
            $file->removal === null ? '' : $dates->logLine($file->removal->removedAt, ''),
            $file->removal === null ? '' : FileRemovalWording::whyOf($file, $this->taskLabel($file->removal)),
        ];
    }

    /**
     * The season and the episode of a file, or the disc and the track. Episodes that follow each other
     * are "3-4", others are "3, 5", and the episodes of a file that holds two seasons are written
     * with their seasons, as "S01E24, S02E01".
     *
     * @param list<array{int|null, int}> $episodes
     * @return array{string|null, string|null}
     */
    private static function episodeCells(array $episodes): array
    {
        if ($episodes === []) {
            return [null, null];
        }
        $volumes = array_values(array_unique(array_column($episodes, 0)));
        if (count($volumes) > 1) {
            return [implode(', ', $volumes), EpisodeCode::ofFile($episodes)];
        }

        return [$volumes[0] === null ? null : (string) $volumes[0], EpisodeCode::ofFile(array_map(static fn(array $episode): array => [null, $episode[1]], $episodes), 'x_plain')];
    }

    /** @return list<string|int|null> */
    private function titleRow(HistoryTitle $title, DateFormatter $dates, ?FileRemoval $latestRemoval): array
    {
        $identity = $title->title;
        $folder = rtrim($identity->titlePath, '/');
        $slash = strrpos($folder, '/');

        return [
            self::titleStatusLabel($title->status),
            $identity->kind === null ? '' : ucfirst($identity->kind->titleKind()),
            $identity->title,
            $identity->year,
            ...self::idCells($identity->tmdbId, $identity->tvdbId, $identity->imdbId, $identity->musicbrainzArtistId, $identity->musicbrainzReleaseGroupId),
            $this->titleFacts->libraryName($title->libraryId),
            $slash === false ? '' : substr($folder, 0, $slash),
            $slash === false ? $folder : substr($folder, $slash + 1),
            $this->titleFacts->qualityProfile($identity->id),
            $this->titleFacts->monitored($identity->id),
            $title->filesThen,
            $title->filesNow,
            $title->sizeThen,
            $title->filesRemoved > 0 && $title->removedAt !== null ? $dates->logLine($title->removedAt, '') : '',
            $title->filesRemoved > 0 && $latestRemoval !== null ? FileRemovalWording::why($latestRemoval, $this->taskLabel($latestRemoval)) : '',
        ];
    }

    /** @return list<string|int|null> */
    private static function idCells(?int $tmdb, ?int $tvdb, ?string $imdb, ?string $artist, ?string $releaseGroup): array
    {
        return [$tmdb, $tvdb, $imdb, $artist, $releaseGroup];
    }

    /**
     * Adds a title to the list its media manager reads, once per id.
     *
     * @param array{movies: array<string, array<string, int|string>>, series: array<string, array<string, int|string>>, artists: array<string, array<string, int|string>>} $lists
     */
    private static function addToLists(HistoryTitle $title, array &$lists): void
    {
        $identity = $title->title;
        if ($identity->kind === MediaKind::Movie && $identity->tmdbId !== null) {
            $lists['movies']['t' . $identity->tmdbId] = ['id' => $identity->tmdbId];
            return;
        }
        if ($identity->kind === MediaKind::Series && $identity->tvdbId !== null) {
            $series = ['title' => $identity->title, 'tvdbId' => $identity->tvdbId];
            if ($identity->tmdbId !== null) {
                $series['tmdbId'] = $identity->tmdbId;
            }
            if ($identity->imdbId !== null && $identity->imdbId !== '') {
                $series['imdbId'] = $identity->imdbId;
            }
            $lists['series']['t' . $identity->tvdbId] ??= $series;
            return;
        }
        $artist = strtolower((string) $identity->musicbrainzArtistId);
        if ($identity->kind === MediaKind::Music && $artist !== '') {
            $lists['artists'][$artist] = ['MusicBrainzId' => $artist];
        }
    }

    private function taskLabel(FileRemoval $removal): string
    {
        return $removal->taskKey === null ? '' : $this->taskRegistry->labelFor($removal->taskKey);
    }

    private static function fileStatusLabel(FileHistoryStatus $status): string
    {
        return match ($status) {
            FileHistoryStatus::Here => 'Current',
            FileHistoryStatus::Removed => 'Removed',
            FileHistoryStatus::LibraryRemoved => 'Library Removed',
        };
    }

    private static function titleStatusLabel(TitleHistoryStatus $status): string
    {
        return match ($status) {
            TitleHistoryStatus::Here => 'Current',
            TitleHistoryStatus::PartlyRemoved => 'Partly Removed',
            TitleHistoryStatus::Removed => 'Removed',
            TitleHistoryStatus::LibraryRemoved => 'Library Removed',
        };
    }

    /**
     * @param list<array<string, int|string>> $items
     * @return Result<null>
     */
    private function writeJson(string $path, array $items): Result
    {
        $json = Json::encodeDisplayValue($items);
        if ($json === null || @file_put_contents($path, $json . "\n") === false) {
            return $this->failure('The list file ' . $path . ' could not be written.');
        }

        return Result::success('List file written.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes the manifest and renames the staging folder to the export's own name.
     *
     * Two exports finishing in the same second race for one name, so a rename that loses to a
     * folder that appeared meanwhile tries the next counter rather than failing.
     *
     * @return Result<LibraryListExport>
     */
    private function place(string $dir, string $staging, LibraryListExport $staged): Result
    {
        $manifest = Json::encodeValue($staged->toManifest(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($manifest === null || @file_put_contents($staging . '/' . LibraryListExport::MANIFEST, $manifest . "
") === false) {
            return $this->failure('The library list manifest could not be written in ' . $staging . '.');
        }

        $base = $dir . '/' . LibraryListArchive::FOLDER_PREFIX . gmdate('Ymd-His', $staged->writtenAt);
        $target = null;
        for ($n = 1; $n < 1000 && $target === null; $n++) {
            $candidate = $n === 1 ? $base : $base . '-' . $n;
            if (!file_exists($candidate) && @rename($staging, $candidate)) {
                $target = $candidate;
            }
        }
        if ($target === null) {
            return $this->failure('The library list could not be moved into place at ' . $base . '.');
        }

        $export = new LibraryListExport(
            basename($target),
            $target,
            $staged->writtenAt,
            $staged->forDate,
            $staged->removedOnly,
            $staged->trigger,
            $staged->titles,
            $staged->files,
            $staged->sizeBytes,
            $staged->fileNames,
        );
        $this->logger->info(sprintf('Wrote a library list for %s to %s: %d titles and %d files.', $export->forDate, $target, $export->titles, $export->files), LogCategory::forClass(self::class));

        return Result::successWithObject($export, 'Library list written to ' . $target . '.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes the staging folders no running export holds, which a killed run leaves behind.
     *
     * A running export holds the lock beside its staging folder for as long as it writes, so a
     * lock this process can take belongs to a run that has ended. A folder from before the
     * locks has none, and is abandoned for the same reason.
     */
    private function clearAbandonedStaging(string $dir): void
    {
        foreach (glob($dir . '/' . self::STAGING_PREFIX . '*', GLOB_ONLYDIR) ?: [] as $staging) {
            $lock = self::tryLock($staging);
            if ($lock === null) {
                continue;
            }
            $this->removeStaging($staging);
            self::releaseLock($staging, $lock);
        }
        // A run killed between taking its lock and making its folder leaves the lock alone.
        foreach (glob($dir . '/' . self::STAGING_PREFIX . '*' . self::LOCK_SUFFIX) ?: [] as $lockFile) {
            $staging = substr($lockFile, 0, -strlen(self::LOCK_SUFFIX));
            if (is_dir($staging)) {
                continue;
            }
            $lock = self::tryLock($staging);
            if ($lock !== null) {
                self::releaseLock($staging, $lock);
            }
        }
    }

    /**
     * Opens the lock beside `$staging` and waits for it, or null when it cannot be made.
     *
     * @return resource|null
     */
    private static function holdLock(string $staging): mixed
    {
        $handle = @fopen($staging . self::LOCK_SUFFIX, 'c');
        if ($handle === false) {
            return null;
        }
        if (!flock($handle, LOCK_EX)) {
            fclose($handle);
            return null;
        }

        return $handle;
    }

    /**
     * The lock beside `$staging` when no other run holds it, or null while one does.
     *
     * @return resource|null
     */
    private static function tryLock(string $staging): mixed
    {
        $handle = @fopen($staging . self::LOCK_SUFFIX, 'c');
        if ($handle === false) {
            return null;
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return null;
        }

        return $handle;
    }

    /**
     * Releases and deletes the lock beside `$staging`. The file is deleted only after its handle
     * closes, because Windows refuses to delete an open file.
     *
     * @param resource|null $lock
     */
    private static function releaseLock(string $staging, mixed $lock): void
    {
        if (!is_resource($lock)) {
            return;
        }
        flock($lock, LOCK_UN);
        fclose($lock);
        @unlink($staging . self::LOCK_SUFFIX);
    }

    private function removeStaging(string $staging): void
    {
        foreach (glob($staging . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($staging);
    }

    /** @return Result<never> */
    private function failure(string $message): Result
    {
        return Result::fileSystemFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }
}
