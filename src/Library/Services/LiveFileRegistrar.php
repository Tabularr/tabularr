<?php

declare(strict_types=1);

namespace App\Library\Services;

use App\Config\Model\MediaKind;
use App\Core\Files\FileTypeService;
use App\Core\Files\TempDirectoryNames;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\DbClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\FilmExtraKeyFollower;
use App\Library\Identity\LooseSideFileTitles;
use App\Library\Identity\MediaItemIdentityResolver;
use App\Library\Identity\MovedTitleClaims;
use App\Library\Identity\TitleMakingFileRule;
use App\Library\Identity\UntitledFileAdopter;
use App\Library\Release\MediaFileReleaseRepository;
use App\Library\Scanner\EdgeHashReader;
use App\Library\Scanner\ScannedFile;
use App\Library\Scanner\TitleMetadataParser;
use App\Library\ValueObjects\RegisteredFileRow;
use App\Library\ValueObjects\TitleResolution;
use Throwable;

/**
 * The single home for inserting a new media_files row with its durable identity.
 *
 * {@see insertNewFileRow()} is the one place the resolve-title, resolve-item and insert logic
 * lives. Both the library scanner and the registration path below call it, so a file lands on
 * the same identity chain whichever sees it first.
 *
 * {@see register()} is the front door for a file discovered outside a library scan, when a
 * task is handed a path it produced or was pointed at that media_files does not track yet. It
 * gathers the file's stat, parsed title and edge hash and delegates the insert to the core,
 * reusing the scanner's collaborators:
 *
 *  - {@see TitleMetadataParser} parses the tvdb id, tmdb id and year from the title path.
 *  - {@see MediaItemIdentityResolver} resolves the media_item with episode awareness.
 *  - {@see EdgeHashReader} stamps the edge hash, because leaving it NULL breaks later rename
 *    and move detection.
 *
 * MediaInfo population and live-row publishing are left to the next scan's self-heal phases,
 * because the file is usually about to be processed by the task. Only the durable identity and
 * the edge hash are established here. The scanner defers those to its own
 * {@see \App\Library\Scanner\ScanState} queues, and the shared core touches neither.
 */
class LiveFileRegistrar
{
    public function __construct(
        private readonly MediaFileRepository        $mediaFileRepository,
        private readonly MediaFileLifecycleRepository $mediaFileLifecycleRepository,
        private readonly MediaItemIdentityResolver  $mediaItemIdentityResolver,
        private readonly TitleMetadataParser        $titleMetadataParser,
        private readonly EdgeHashReader             $edgeHashReader,
        private readonly MediaWriteTransaction      $mediaWriteTransaction,
        private readonly LoggerInterface            $logger,
        private readonly ResultHandler              $resultHandler,
        private readonly FilmExtraKeyFollower       $filmExtraKeyFollower,
        private readonly TitleMakingFileRule        $titleMakingFileRule,
        private readonly UntitledFileAdopter        $untitledFileAdopter,
        private readonly ?MediaFileReleaseRepository $mediaFileReleaseRepository = null,
        private readonly ?LooseSideFileTitles        $looseSideFileTitles = null,
        private readonly ?MovedTitleClaims           $movedTitleClaims = null,
    ) {}

    /**
     * Inserts a new media_files row for an already-parsed {@see ScannedFile}, resolving its
     * durable identity, the title and the episode-aware item, first.
     *
     * It opens no transaction of its own and runs inside an already-open
     * {@see MediaWriteTransaction}. The scanner wraps several inserts and mediainfo relinks in
     * one transaction, and {@see register()} opens its own around a single call.
     *
     * A set $knownTitleId is a per-scan cache hit for an already-committed title and skips
     * title resolution. Otherwise the returned {@see RegisteredFileRow::$titleExistedBefore}
     * tells the caller whether the id is safe to cache.
     *
     * A title that does not resolve, such as the refusal of an empty title path, inserts
     * nothing and returns a database failure. A file that may not make a title, where none is,
     * is inserted with no item. A title this call creates first takes the files without a title
     * waiting in its folder, through {@see UntitledFileAdopter}.
     *
     * A set $relocatedFileId names the row a rename or move superseded, and a film extra then
     * keeps that row's item, whose key follows the new path. See
     * {@see MediaItemIdentityResolver::extraItemKeptByRelocation()} and {@see FilmExtraKeyFollower}.
     * A set $replacedFileId names the row of the file this one replaced under the same name. An episode
     * file then stays on that file's episodes, see {@see keptByReplacement()}, and any other file
     * continues that file's line where it is a line of the same kind, see
     * {@see MediaItemIdentityResolver::resolveItemIdForEntries()}.
     *
     * @return Result<RegisteredFileRow>
     */
    public function insertNewFileRow(ScannedFile $scanned, ?int $knownTitleId = null, ?int $relocatedFileId = null, ?int $replacedFileId = null, bool $startsLine = false): Result
    {
        \assert($scanned->titleMetadata !== null);
        \assert($scanned->now !== null);

        $title = $knownTitleId !== null
            ? new TitleResolution($knownTitleId, true)
            : $this->mediaItemIdentityResolver->resolveTitleId(
                $scanned->titlePath,
                $scanned->titleMetadata,
                $scanned->now,
                $this->titleMakingFileRule->makesTitle($scanned->mediaKind, $scanned->fileExtension, $scanned->filePath, $scanned->titlePath),
            );
        if ($title->id < 1 && !$title->withheld) {
            return Result::databaseFailure('Could not resolve a title for file registration.');
        }

        $adoptedFileIds = [];
        if ($title->isNew()) {
            $adopted = $this->untitledFileAdopter->adopt($title->id, $scanned->titlePath, $scanned->now);
            if ($adopted->isFailure()) {
                return $adopted;
            }
            $adoptedFileIds = $adopted->getValue();
        }

        [$mediaItemId, $keptItemId] = $title->withheld ? [0, null] : $this->resolveItem($scanned, $title->id, $relocatedFileId, $replacedFileId, $startsLine);
        if ($mediaItemId < 1 && !$title->withheld) {
            return Result::databaseFailure('Could not resolve an item for file registration.');
        }

        $inserted = $this->mediaFileLifecycleRepository->insertMediaFile(
            $mediaItemId > 0 ? $mediaItemId : null,
            $scanned->filePath,
            $scanned->filename,
            $scanned->fileExtension,
            $scanned->fileSize,
            $scanned->edgeHash,
            $scanned->fileMtime,
            $scanned->now,
        );

        $this->resultHandler->log($inserted, __METHOD__);
        if ($inserted->isFailure()) {
            return $inserted;
        }
        $mediaFileId = $inserted->getValue();
        if ($keptItemId !== null) {
            $this->filmExtraKeyFollower->follow($mediaFileId, $scanned->filePath, $scanned->now);
        }
        if ($this->mediaFileReleaseRepository !== null) {
            $releaseResult = $this->mediaFileReleaseRepository->parseAndStoreNew(
                $mediaFileId,
                $scanned->filename,
                $scanned->now,
            );
            $this->resultHandler->log($releaseResult, __METHOD__);
        }

        return Result::successWithObject(new RegisteredFileRow($mediaFileId, $mediaItemId, $title->id, $title->existedBefore, $adoptedFileIds));
    }

    /**
     * The item a task's move gives the file it moved from row $relocatedFileId to $filePath.
     *
     * A move into a title the library already holds at $titlePath, other than the source item's
     * own, resolves the item there by the scan's rules in {@see resolveItem()}. So does a rename
     * inside the title that takes the file to other episodes, as
     * {@see MediaItemIdentityResolver::takesOtherEpisodes()} decides, because the item would keep
     * the file on the episode its old name gave. Every other move keeps $sourceItemId, so a rename
     * or a move inside a title stays one history timeline.
     *
     * A title is found here and never created. A task that renames a whole title folder moves
     * its files one by one and re-points the title at the new folder once the run ends, so a
     * title minted for the first file would split the title in two. A file moved into a folder
     * no title owns yet keeps its item until a scan registers the folder. A film kept loose, whose
     * title is its file, and renamed to a new name that is still a title of its own takes its
     * title along through {@see MediaItemIdentityResolver::followLooseFile()}.
     *
     * It runs inside the move's {@see MediaWriteTransaction}.
     */
    public function itemForRelocation(int $relocatedFileId, int $sourceItemId, string $filePath, string $titlePath, string $oldFilePath): int
    {
        $titleRead = $this->mediaItemIdentityResolver->findTitleId($titlePath)->log($this->resultHandler, __METHOD__);
        if ($titleRead->isFailure()) {
            return $sourceItemId;
        }
        $titleId = $titleRead->getValue();
        if ($titleId < 1) {
            if ($titlePath !== '' && $titlePath === PathNormalizer::normalize($filePath)) {
                $this->mediaItemIdentityResolver->followLooseFile($sourceItemId, PathNormalizer::normalize($oldFilePath), $titlePath, DbClock::now())
                    ->log($this->resultHandler, __METHOD__);
            }
            return $sourceItemId;
        }
        $sourceTitle = $this->mediaItemIdentityResolver->titleIdOfItem($sourceItemId)->log($this->resultHandler, __METHOD__);
        if ($sourceTitle->isFailure()) {
            return $sourceItemId;
        }
        if ($titleId === $sourceTitle->getValue()) {
            $moves = $this->mediaItemIdentityResolver->takesOtherEpisodes($sourceItemId, $oldFilePath, $filePath)->log($this->resultHandler, __METHOD__);
            if ($moves->isFailure() || !$moves->getValue()) {
                return $sourceItemId;
            }
        }

        $scanned = $this->buildScannedFile($filePath, $titlePath, false);
        [$mediaItemId] = $scanned === null ? [0] : $this->resolveItem($scanned, $titleId, $relocatedFileId);
        if ($mediaItemId < 1) {
            $this->logger->warning('Kept the source item of a moved file, because no item resolved at its new place: ' . LogText::path($filePath), LogCategory::forClass(self::class));
            return $sourceItemId;
        }
        $this->logger->verbose(sprintf('A moved file joins title %d as item %d: %s', $titleId, $mediaItemId, LogText::path($filePath)), LogCategory::forClass(self::class));

        return $mediaItemId;
    }

    /**
     * The item $scanned resolves to in title $titleId, and the extra item it kept across a
     * relocation, or null when it kept none.
     *
     * An episode file renamed or moved inside its title keeps its item too while its new name takes
     * it to no other episode, see {@see keptByName()}, and so does one that replaces another at its path,
     * see {@see keptByReplacement()}.
     *
     * @return array{int, ?int}
     */
    private function resolveItem(ScannedFile $scanned, int $titleId, ?int $relocatedFileId, ?int $replacedFileId = null, bool $startsLine = false): array
    {
        \assert($scanned->now !== null);

        $keptItemId = $relocatedFileId === null
            ? null
            : $this->mediaItemIdentityResolver->extraItemKeptByRelocation($titleId, $relocatedFileId, $scanned->filePath, $scanned->titlePath);
        $stays = match (true) {
            $keptItemId !== null      => null,
            $relocatedFileId !== null => $this->keptByName($scanned, $titleId, $relocatedFileId),
            $replacedFileId !== null  => $this->keptByReplacement($scanned, $titleId, $replacedFileId),
            default                   => null,
        };
        $placed = $keptItemId === null && $stays === null && $relocatedFileId !== null
            ? $this->placedInRenamedFolder($scanned, $relocatedFileId)->log($this->resultHandler, __METHOD__)
            : Result::success();
        if ($placed->isFailure()) {
            return [0, null];
        }
        $numbers = $placed->getValue();
        $mediaItemId = $keptItemId ?? $stays ?? $this->mediaItemIdentityResolver->resolveItemIdForEntries(
            $titleId,
            $scanned->mediaKind,
            $numbers['season'] ?? $scanned->volumeNumber,
            $numbers['episodes'] ?? $scanned->entryNumbers,
            $scanned->now,
            $scanned->fileExtension,
            $numbers === null ? $scanned->absoluteNumbers : [],
            $scanned->filePath,
            $scanned->titlePath,
            $this->itemOfRow($relocatedFileId ?? $replacedFileId),
            $startsLine,
        );

        return [$mediaItemId, $keptItemId];
    }

    /**
     * The line of the file row `$mediaFileId` this file renamed or replaced, which the file
     * continues where it is a line of the same episodes, or null where there is none or the database
     * did not answer, which is logged, because the file then goes by its episodes alone.
     */
    private function itemOfRow(?int $mediaFileId): ?int
    {
        if ($mediaFileId === null) {
            return null;
        }
        $read = $this->mediaFileRepository->findFileById($mediaFileId)->log($this->resultHandler, __METHOD__);

        return $read->isSuccess() ? $read->getValue()?->mediaItemId : null;
    }

    /**
     * The item of the file an episode file replaced at its own path, or null when its name decides the
     * item, and 0 when the database did not answer.
     *
     * An upgrade under the same name is a new version of the same episode, also where Sonarr or a person
     * had put the file on an episode its name never gave, so it stays there until Sonarr says otherwise.
     * Two files that swapped their names are found at each other's path too, and there the bytes came
     * from another path, so each goes by its new name, as any rename does. A path that still holds the
     * same bytes on the disk is another copy, which came from nowhere, so it is passed over.
     */
    private function keptByReplacement(ScannedFile $scanned, int $titleId, int $replacedFileId): ?int
    {
        if ($scanned->mediaKind !== MediaKind::Series) {
            return null;
        }
        $paths = $this->mediaItemIdentityResolver->pathsThatHeld($titleId, $scanned->filePath, $scanned->edgeHash, $scanned->fileSize)->log($this->resultHandler, __METHOD__);
        if ($paths->isFailure()) {
            return 0;
        }
        foreach (array_unique($paths->getValue()) as $path) {
            if ($path === $scanned->filePath) {
                break;
            }
            if (!$this->stillHolds($path, $scanned)) {
                return null;
            }
        }

        return $this->keptByName($scanned, $titleId, $replacedFileId);
    }

    /** Whether the file at `$path` has the bytes of `$scanned` on the disk now. */
    private function stillHolds(string $path, ScannedFile $scanned): bool
    {
        $phpPath = WindowsLongPath::forPhp($path);

        return is_file($phpPath) && @filesize($phpPath) === $scanned->fileSize && $this->edgeHashReader->forFile($path) === $scanned->edgeHash;
    }

    /**
     * The episodes Sonarr or a person put a video on, where the scan finds it at the same place in a
     * renamed title folder, or null where its name decides, as {@see MediaItemIdentityResolver::placedNumbers()}
     * says. The folder it was in is gone then, while a file moved alone into another series leaves its
     * folder there and goes by its name, because it is an episode of that series now.
     *
     * @return Result<array{season: int, episodes: non-empty-list<int>}|null>
     */
    private function placedInRenamedFolder(ScannedFile $scanned, int $relocatedFileId): Result
    {
        $read = $this->mediaFileRepository->findFileById($relocatedFileId);
        if ($read->isFailure()) {
            return Result::databaseFailure($read->getMessage());
        }
        $oldPath = PathNormalizer::normalize($read->getValue()->filePath ?? '');
        $inside = substr(PathNormalizer::normalize($scanned->filePath), strlen($scanned->titlePath));
        $oldFolder = substr($oldPath, 0, -strlen($inside));
        if ($inside === '' || !str_ends_with($oldPath, $inside) || $oldFolder === $scanned->titlePath || is_dir(WindowsLongPath::forPhp($oldFolder))) {
            return Result::success();
        }

        return $this->mediaItemIdentityResolver->placedNumbers($read->getValue()->mediaItemId ?? 0, $scanned->filePath);
    }

    /**
     * The item an episode file keeps across a rename or move inside its title, or null when its
     * name decides the item. 0 says the database did not answer, so the file is not registered now.
     *
     * A name whose numbers stay the same, or that holds none any more, says nothing new about the
     * episode, and Sonarr or a person may have placed the file on an episode its name never gave.
     * The name still decides where it gives the very episodes the file is on, because the part is
     * read from the folder then, and for a side file whose name holds no number, which belongs to
     * the series.
     */
    private function keptByName(ScannedFile $scanned, int $titleId, int $earlierFileId): ?int
    {
        if ($scanned->mediaKind !== MediaKind::Series) {
            return null;
        }
        $read = $this->mediaFileRepository->findFileById($earlierFileId)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return 0;
        }
        $itemId = $read->getValue()->mediaItemId ?? 0;
        $title = $this->mediaItemIdentityResolver->titleIdOfItem($itemId)->log($this->resultHandler, __METHOD__);
        if ($title->isFailure()) {
            return 0;
        }
        if ($itemId < 1 || $title->getValue() !== $titleId) {
            return null;
        }
        $numbered = $scanned->volumeNumber !== null && $scanned->entryNumbers !== [];
        if (!$numbered && $scanned->fileExtension !== '' && !FileTypeService::isPrimaryMediaExtension($scanned->fileExtension)) {
            return null;
        }
        $moves = $this->mediaItemIdentityResolver->takesOtherEpisodes($itemId, $read->getValue()->filePath ?? '', $scanned->filePath)->log($this->resultHandler, __METHOD__);
        if ($moves->isFailure()) {
            return 0;
        }
        $isOnThem = $numbered ? $this->mediaItemIdentityResolver->isOnEpisodes($itemId, $scanned->volumeNumber, $scanned->entryNumbers)->log($this->resultHandler, __METHOD__) : null;
        if ($isOnThem?->isFailure() === true) {
            return 0;
        }

        return $moves->getValue() || $isOnThem?->getValue() === true ? null : $itemId;
    }

    /**
     * Returns the database identity row for $filePath, registering it when it is not tracked
     * yet. $titlePath is the authoritative title directory, which the caller derives through
     * TitlePathResolver. An empty $titlePath means the file is outside every library, and it is
     * refused before anything is read or written, as a file in the output temp folder is, because
     * such a file is a task's output that waits in Staged Files, which no scan reads. A title that moved to $titlePath with its folder
     * follows first, through {@see MovedTitleClaims::follow()}.
     *
     * $onInserted receives the new id after the commit and is not called for a tracked file.
     *
     * @param (\Closure(int): void)|null $onInserted
     * @return array<string, mixed>|null null on a fatal DB error, an empty title path, or a file in the output temp folder
     */
    public function register(string $filePath, string $titlePath, ?\Closure $onInserted = null, bool $startsLine = false): ?array
    {
        if ($titlePath === '') {
            $this->logger->notice('Not registered, outside every library: ' . LogText::path($filePath), LogCategory::forClass(self::class));
            return null;
        }
        if (TempDirectoryNames::isInsideOutputTemp($filePath)) {
            $this->logger->verbose(NameMark::fromStars('Not registered, an output that waits in *Staged Files*: ') . LogText::path($filePath), LogCategory::forClass(self::class));
            return null;
        }

        // A read the database did not answer registers nothing, because a second live row would
        // list the path twice.
        $read = $this->mediaFileRepository->findLiveFileByPath($filePath)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return null;
        }
        $row = $read->getValue();
        if ($row !== null) {
            return $row;
        }

        // A title whose folder its media manager moved here follows with its files, before this file
        // would make a second title. The check can ask the media manager, so it runs outside the write.
        if ($this->movedTitleClaims?->follow($titlePath, $filePath, DbClock::now()) === true) {
            $followed = $this->mediaFileRepository->findLiveFileByPath($filePath)->log($this->resultHandler, __METHOD__);
            if ($followed->isFailure() || $followed->getValue() !== null) {
                return $followed->isFailure() ? null : $followed->getValue();
            }
        }

        $this->logger->verbose('Auto-registering untracked file: ' . LogText::path($filePath), LogCategory::forClass(self::class));

        try {
            $result = $this->mediaWriteTransaction->run(function () use ($filePath, $titlePath, $startsLine): array|Result {
                $scanned = $this->buildScannedFile($filePath, $titlePath);
                $inserted = $scanned === null
                    ? Result::databaseFailure('The film of the side file was not answered, so the file is not registered now.')->withCategory(LogCategory::forClass(self::class))
                    : $this->insertNewFileRow($scanned, startsLine: $startsLine);
                $this->resultHandler->log($inserted, __METHOD__);
                if ($inserted->isFailure()) {
                    return $inserted;
                }
                $registered = $inserted->getValue();

                // Re-fetch the full joined row, falling back to a minimal one, which a read the
                // database did not answer gets too, because the row is written either way.
                $refetched = $this->mediaFileRepository->findLiveFileByPath($filePath)->log($this->resultHandler, __METHOD__);

                return ($refetched->isSuccess() ? $refetched->getValue() : null) ?? [
                    'media_file_id'         => $registered->mediaFileId,
                    'media_item_id'         => $registered->mediaItemId,
                    'media_entry_ids'       => [],
                    'primary_media_entry_id' => null,
                    'library_id'            => null,
                    'title_path'            => $titlePath,
                ];
            });
        } catch (Throwable $e) {
            $this->logger->error('Failed to auto-register file: ' . LogText::path($filePath) . ': ' . $e->getMessage(), LogCategory::forClass(self::class));
            return null;
        }

        if ($result instanceof Result) {
            $this->resultHandler->log($result, __METHOD__);
            return null;
        }
        if (!is_array($result)) {
            return null;
        }
        $mediaFileId = RowCast::int($result['media_file_id'] ?? null);
        if ($onInserted !== null && $mediaFileId > 0) {
            $onInserted($mediaFileId);
        }

        return $result;
    }

    /**
     * The identity row of a path whose file is gone: its live row, or else the last one it
     * had, or null when the library never held the path or the database did not answer, which
     * is logged. It registers nothing, because a live row for a file that is not there would
     * name a file no scan can find.
     *
     * @return array<string, mixed>|null
     */
    public function lastKnown(string $filePath): ?array
    {
        $live = $this->mediaFileRepository->findLiveFileByPath($filePath)->log($this->resultHandler, __METHOD__);
        if ($live->isFailure()) {
            return null;
        }
        if ($live->getValue() !== null) {
            return $live->getValue();
        }
        $identity = $this->mediaFileRepository->findMediaFileIdentityByPath($filePath)->log($this->resultHandler, __METHOD__);
        $row = $identity->isSuccess() ? $identity->getValue() : null;

        return $row === null ? null : ['media_file_id' => $row['id'], 'media_item_id' => $row['media_item_id']];
    }

    /**
     * Gathers the file's on-disk and parsed metadata into the {@see ScannedFile} the shared
     * insert core consumes.
     *
     * It uses the scanner's collaborators, {@see TitleMetadataParser} for title metadata and
     * {@see MediaItemIdentityResolver::parseFileEntries()} for the volume and entries a name
     * carries. The timestamp comes from {@see DbClock::now()} in the canonical format the
     * scanner stamps, so a row created here is indistinguishable from a scan's. A caller that
     * resolves identity and inserts no row passes false for $withEdgeHash, which skips the read.
     * A side file of a film kept loose whose film the database did not answer about gives null,
     * because the caller would otherwise write it as a file of no film.
     */
    private function buildScannedFile(string $filePath, string $titlePath, bool $withEdgeHash = true): ?ScannedFile
    {
        $now = DbClock::now();
        // A side file of a film kept loose takes the film's title, as a scan gives it.
        if ($this->looseSideFileTitles !== null) {
            $joined = $this->looseSideFileTitles->titlePathFor($filePath, $titlePath)->log($this->resultHandler, __METHOD__);
            if ($joined->isFailure()) {
                return null;
            }
            $titlePath = $joined->getValue();
        }

        [$mediaKind, $volumeNumber, $entryNumbers] = $this->mediaItemIdentityResolver->parseFileEntries($filePath);

        $stat = @stat(WindowsLongPath::forPhp($filePath));
        $fileSize = $stat !== false ? (int) ($stat['size'] ?? 0) : 0;
        $fileMtime = $stat !== false ? (int) ($stat['mtime'] ?? time()) : 0;
        $filename = basename($filePath);
        $extension = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));

        $scanned = new ScannedFile(
            $filePath,
            $fileSize,
            $fileMtime,
            $filename,
            $extension,
            $titlePath,
            $withEdgeHash ? $this->edgeHashReader->forFile($filePath) : null,
        );

        return $scanned->withParsedMetadata(
            $this->titleMetadataParser->parse($titlePath, $filePath),
            $mediaKind,
            $volumeNumber,
            $entryNumbers,
            $now,
            [],
        );
    }
}
