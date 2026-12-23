<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Sync;

use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Models\ServarrApiFile;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Services\ServarrFileReleaseMapper;
use App\Connections\Servarr\Services\ServarrSyncService;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\MediaWriteTransaction;
use App\MediaManager\Models\TitleFileSpellings;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use Closure;

/**
 * Writes the `mediamanager_files` rows of the file records a media manager lists, for every
 * adapter of the sync, matching each record to a file Tabularr indexed by its mapped path. It
 * logs under the sync's own category, so a person who filters the log by it sees every line of a
 * sync.
 */
final class ServarrFileSync
{
    private readonly HostPlatform $hostPlatform;

    public function __construct(
        private readonly LoggerInterface         $logger,
        private readonly MediaManagerSatelliteRepository  $mediaManagerSatelliteRepository,
        private readonly MediaWriteTransaction   $mediaWriteTransaction,
        private readonly ResultHandler           $resultHandler,
        private readonly ServarrFetchFailureTracker $fetchFailures,
        private readonly ScanExclusionPolicyFactory $exclusionPolicyFactory,
        ?HostPlatform $hostPlatform = null,
    ) {
        $this->hostPlatform = $hostPlatform ?? HostPlatform::current();
    }

    /**
     * Writes the file records `$read` returns, matching files by mapped paths. A fetch failure
     * while `$read` runs answers null, as a failed write does.
     *
     * A file row that changed is recorded in `$stats` and marks its title updated. The title is
     * `$titleIdByRemoteFileId` for the record's remote id, else `$mediaTitleId`.
     *
     * @param Closure(): array<int, ServarrApiFile> $read Reads the file records, from the app or from rows already fetched.
     * @param array<int, int> $titleIdByRemoteFileId remote file id to media_title_id, for Lidarr's artist-wide files.
     * @param list<int> $spellingTitleIds the titles a letter-case lookup searches, the artist's for Lidarr, else the record's own.
     * @param array<string, TitleFileSpellings> $spellings title files the caller already read for that lookup.
     * @param (Closure(list<array{id: int, size: int, title_id: int, data: array<string, mixed>}>): (list<array{id: int, size: int, title_id: int, data: array<string, mixed>}>|null))|null $keep
     *        Leaves out the writes the app's adapter says must not be made, null when it could not tell.
     * @return array{files: list<int>, records: list<string>, whole: bool}|null The media file ids of the
     *         files the service listed and the ids of every file record it listed, or null when the read
     *         or the write failed. `whole` is false when a file record was not looked up, as an excluded
     *         one is not, so the list may lack a file. A record Tabularr has no live file at the path of, as one Sonarr
     *         renamed or moved since the last library scan, is among the records, so the file row it
     *         has under its old path stays.
     */
    public function syncFiles(
        ServarrSyncPass  $pass,
        ServarrContext   $context,
        Closure          $read,
        int              $mediaTitleId = 0,
        array            $titleIdByRemoteFileId = [],
        array            $spellingTitleIds = [],
        array            $spellings = [],
        ?Closure         $keep = null,
    ): ?array {
        $stats = $pass->stats;
        $failuresBefore = $this->fetchFailures->count();
        $files = $read();
        if ($this->fetchFailures->count() !== $failuresBefore) {
            return null;
        }
        $records = array_values(array_unique(array_map(static fn(ServarrApiFile $file): string => (string) $file->id, $files)));
        if ($files === []) {
            return ['files' => [], 'records' => [], 'whole' => true];
        }

        // Collect and bulk-upsert the custom format definitions.
        $customFormatsToUpsert = [];
        foreach ($files as $file) {
            foreach ($file->customFormats as $cf) {
                $cfId = (int) ($cf['id'] ?? 0);
                $cfName = (string) ($cf['name'] ?? '');
                if ($cfId > 0 && $cfName !== '') {
                    $customFormatsToUpsert[$cfId] = ['id' => $cfId, 'name' => $cfName];
                }
            }
        }
        // Targets are resolved and payloads built, reading only, before the write
        // transaction.
        $pathMapper = $pass->pathMapper($context);
        $now = DbClock::now();
        /** @var list<array{id: int, size: int, title_id: int, data: array<string, mixed>}> $fileWrites */
        $fileWrites = [];
        $whole = true;
        foreach ($files as $file) {
            $filePath = $file->path;
            if ($filePath === '') {
                continue;
            }

            // The service's own path, translated into every local path it could name here.
            // Computed before the exclusion test, because that test is written against local
            // paths, and matching an exclusion rule against the remote path asks the question
            // in the wrong vocabulary, so a mapped setup answers not-excluded to every rule
            // the user wrote.
            $mapped = $pathMapper->localCandidatesOf($filePath)->log($this->resultHandler, __METHOD__);
            if ($mapped->isFailure()) {
                $whole = false;
                continue;
            }
            $localCandidates = $mapped->getValue();

            // Tier B, meaning index but never enrich, is checked before the lookup rather
            // than after, because the point is that this file gets no mediamanager_files row and
            // asking the database for its id first buys a query to throw away.
            $suppressedPath = null;
            foreach ($localCandidates as $candidate) {
                if ($this->exclusionPolicyFactory->current()->suppressesEnrichment($candidate)) {
                    $suppressedPath = $candidate;
                    break;
                }
            }
            if ($suppressedPath !== null) {
                $this->logger->debug('Enrichment suppressed by library exclusion rule: ' . LogText::path($suppressedPath), LogCategory::forClass(ServarrSyncService::class));
                // The file is never looked up, so the list of listed files may lack a file that has a row.
                $whole = false;
                continue;
            }

            $stats->incrementFilesFetched();
            $result = $this->mediaManagerSatelliteRepository->findMediaFileIdAmongPaths($localCandidates);
            $whole = $whole && $result->isSuccess();
            $mediaFileId = $result->isSuccess() ? $result->getValue() : 0;
            // Before the retired-file test, because a retired row at the old spelling would
            // otherwise mark the live file under the new spelling as stale.
            if ($mediaFileId === 0 && $result->isSuccess()) {
                $titleIds = $spellingTitleIds !== [] ? $spellingTitleIds : [$titleIdByRemoteFileId[$file->id] ?? $mediaTitleId];
                $spelled = $this->findFileBySpelling($filePath, $localCandidates, $titleIds, $spellings);
                $mediaFileId = $spelled['media_file_id'] ?? 0;
            }
            if ($mediaFileId === 0 && $result->isSuccess() && $this->namesRetiredFile($localCandidates)) {
                $stats->incrementFilesStale();
                $this->logger->debug(
                    'File record ' . LogText::path($filePath) . ' names a file Tabularr indexed and saw leave. The media manager updates it at its next rescan.',
                    LogCategory::forClass(ServarrSyncService::class),
                );
                continue;
            }
            if ($mediaFileId === 0) {
                $stats->recordUnmatchedFile($localCandidates);
                // Both halves of the question, because the remote path alone does not show a path
                // mapping that is missing or wrong: it looks reasonable, and so does the library.
                $this->logger->debug(sprintf(
                    'No media_file match for %s — looked for %s.',
                    LogText::path($filePath),
                    implode(', ', $localCandidates),
                ), LogCategory::forClass(ServarrSyncService::class));
                continue;
            }

            // Only the language names are stored.
            $languageNames = [];
            foreach ($file->languages as $lang) {
                $name = (string) ($lang['name'] ?? '');
                if ($name !== '') {
                    $languageNames[] = $name;
                }
            }

            // Only the custom format ids are stored.
            $customFormatIds = [];
            foreach ($file->customFormats as $cf) {
                $cfId = (int) ($cf['id'] ?? 0);
                if ($cfId > 0) {
                    $customFormatIds[] = $cfId;
                }
            }

            $fileWrites[] = ['id' => $mediaFileId, 'size' => $file->size, 'title_id' => $titleIdByRemoteFileId[$file->id] ?? $mediaTitleId, 'data' => [
                'remote_file_id'         => (string) $file->id,
                'remote_added_at'        => ServarrProviderInstant::normalize(
                    $this->logger,
                    $file->dateAdded ?: null,
                    'mediamanager_files.remote_added_at',
                ),
                'languages'              => $languageNames,
                'custom_formats'         => $customFormatIds,
                'custom_format_score'    => $file->customFormatScore,
                'quality_cutoff_not_met' => $file->qualityCutoffNotMet,
                ...ServarrFileReleaseMapper::map($file),
            ]];
        }

        $fileWrites = $keep === null ? $fileWrites : $keep($fileWrites);
        if ($fileWrites === null) {
            return null;
        }
        $listed = ['files' => array_values(array_unique(array_column($fileWrites, 'id'))), 'records' => $records, 'whole' => $whole];
        if ($customFormatsToUpsert === [] && $fileWrites === []) {
            return $listed;
        }

        $connectionId = $context->getDbId() ?? 0;
        if ($connectionId < 1) {
            return null;
        }

        // One transaction for this title's custom-format definitions and all its
        // mediamanager_files rows. A retried transaction starts its change list again.
        /** @var array<int, int> $changedFiles media_file_id to the media_title_id it is counted under */
        $changedFiles = [];
        $written = $this->mediaWriteTransaction->run(function () use ($connectionId, $customFormatsToUpsert, $fileWrites, $now, &$changedFiles): bool {
            $changedFiles = [];
            if ($customFormatsToUpsert !== []) {
                $this->mediaManagerSatelliteRepository->upsertServarrCustomFormats(
                    $connectionId,
                    array_values($customFormatsToUpsert),
                );
            }
            foreach ($fileWrites as $fileWrite) {
                if ($this->mediaManagerSatelliteRepository->upsertFile($fileWrite['id'], $connectionId, $fileWrite['data'], $now)) {
                    $changedFiles[$fileWrite['id']] = $fileWrite['title_id'];
                }
            }
            return true;
        });
        if ($written !== true) {
            $this->logger->error(
                'File metadata write failed for connection ' . $connectionId . '. No files are recorded as upserted.',
                LogCategory::forClass(ServarrSyncService::class),
            );
            $stats->incrementFailed();
            return null;
        }

        // Stats are recorded after the commit, so a retry on a locked database cannot
        // double-count.
        foreach ($fileWrites as $fileWrite) {
            $stats->recordUpsertedFile($fileWrite['id']);
        }
        foreach ($changedFiles as $changedFileId => $changedTitleId) {
            $stats->recordChangedFile($changedFileId, $changedTitleId);
        }
        foreach ($fileWrites as $fileWrite) {
            if ($stats->carriesRenamedCustomFormat($connectionId, Cast::toPositiveIntList($fileWrite['data']['custom_formats'] ?? null))) {
                $stats->changedRows()->file($fileWrite['id']);
            }
        }

        return $listed;
    }

    /**
     * Whether a path a file record maps to is a file this app indexed and has since seen leave.
     *
     * Such a record is stale rather than mismapped. The mapping found the place the app
     * indexed, the file moved, was renamed or was removed there, and the media manager has
     * not rescanned the title since. A failed read answers false, so the record counts toward
     * the path mapping warning.
     *
     * @param list<string> $localCandidates
     */
    public function namesRetiredFile(array $localCandidates): bool
    {
        $retired = $this->mediaManagerSatelliteRepository->holdsRetiredFileAmongPaths($localCandidates);
        $this->resultHandler->log($retired, __METHOD__);

        return $retired->isSuccess() && $retired->getValue() === true;
    }

    /**
     * The live file of the given titles that a file record names in another letter case or
     * another Unicode form, for a record whose exact path matched nothing.
     *
     * Another letter case names the file only on a case-insensitive host. Another Unicode
     * form names it on every host, because a service builds a series folder from its composed
     * title while the disk may hold it decomposed. `$spellings` keeps each title set's files
     * for the rest of one sync call.
     *
     * @param list<string> $localCandidates
     * @param list<int> $titleIds
     * @param array<string, TitleFileSpellings> $spellings
     * @return array{media_file_id: int, media_title_id: int, file_path: string}|null
     */
    public function findFileBySpelling(string $remotePath, array $localCandidates, array $titleIds, array &$spellings): ?array
    {
        $titleIds = array_values(array_filter($titleIds, static fn(int $id): bool => $id > 0));
        if ($titleIds === []) {
            return null;
        }

        $setKey = implode(',', $titleIds);
        if (!isset($spellings[$setKey])) {
            $files = $this->mediaManagerSatelliteRepository->liveFilesOfTitles($titleIds);
            $this->resultHandler->log($files, __METHOD__);
            $spellings[$setKey] = TitleFileSpellings::fromFiles($files->isSuccess() ? $files->getValue() : [], $this->hostPlatform);
        }

        $found = $spellings[$setKey]->find($localCandidates);
        if ($found !== null) {
            $this->logger->debug(
                'File record ' . LogText::path($remotePath) . ' matches ' . LogText::path($found['file_path']) . ' in another spelling.',
                LogCategory::forClass(ServarrSyncService::class),
            );
        }

        return $found;
    }
}
