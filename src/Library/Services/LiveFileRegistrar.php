<?php

declare(strict_types=1);

namespace App\Library\Services;

use App\Config\Model\MediaKind;
use App\Core\Files\FileExtension;
use App\Core\Files\FileTypeService;
use App\Core\Files\TempDirectoryNames;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\DbClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\LeftTitleRepository;
use App\Library\Identity\LooseSideFileTitles;
use App\Library\Identity\MediaItemIdentityResolver;
use App\Library\Identity\MovedTitleClaims;
use App\Library\Identity\TitleMakingFileRule;
use App\Library\Identity\UntitledFileAdopter;
use App\Library\Models\MediaFile;
use App\Library\Release\MediaFileReleaseRepository;
use App\Library\Scanner\EdgeHashReader;
use App\Library\Scanner\FileChangeClassifier;
use App\Library\Scanner\ScannedFile;
use App\Library\Scanner\TitleMetadataParser;
use App\Library\ValueObjects\MovedEpisodes;
use App\Library\ValueObjects\RegisteredFileRow;
use App\Library\ValueObjects\TitleResolution;
use App\MediaInfo\Database\MediaInfoRepository;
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
        private readonly TitleMakingFileRule        $titleMakingFileRule,
        private readonly UntitledFileAdopter        $untitledFileAdopter,
        private readonly ?MediaFileReleaseRepository $mediaFileReleaseRepository = null,
        private readonly ?LooseSideFileTitles        $looseSideFileTitles = null,
        private readonly ?MovedTitleClaims           $movedTitleClaims = null,
        private readonly ?LeftTitleRepository        $leftTitles = null,
        private readonly ?FileChangeClassifier       $fileChanges = null,
        private readonly ?MediaInfoRepository        $mediaInfo = null,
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
     * A path the library lists already inserts nothing, and the row that lists it is returned, because a
     * library scan decides a file is new when it walks it and writes it later, while a task may register
     * the same file in between, as Write .plexmatch Files does for every file of a series Sonarr just
     * imported while the folder watcher's scan of the folder runs. The read runs inside the caller's
     * write, which holds the database's write lock, so the two writers land the file on its line once.
     *
     * A set $ownFileId names the row this file had before, live or removed, where a rename or a move is
     * known, or the row of the file it replaced under the same name. The file goes on with that row's
     * line, see {@see resolveItem()}.
     *
     * @return Result<RegisteredFileRow>
     */
    public function insertNewFileRow(ScannedFile $scanned, ?int $knownTitleId = null, ?int $ownFileId = null, bool $startsLine = false): Result
    {
        \assert($scanned->titleMetadata !== null);
        \assert($scanned->now !== null);

        $live = $this->liveRowAt($scanned->filePath);
        if ($live !== null) {
            return $live;
        }
        $titled = $this->titleOf($scanned, $knownTitleId);
        if ($titled->isFailure()) {
            return $titled;
        }
        [$title, $adoptedFileIds] = $titled->getValue();

        [$mediaItemId, $movedEpisodes, $leftTitleId] = $title->withheld ? [0, null, 0] : $this->resolveItem($scanned, $title->id, $ownFileId, $startsLine);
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
        if ($this->mediaFileReleaseRepository !== null) {
            $releaseResult = $this->mediaFileReleaseRepository->parseAndStoreNew(
                $mediaFileId,
                $scanned->filename,
                $scanned->now,
            );
            $this->resultHandler->log($releaseResult, __METHOD__);
        }

        return Result::successWithObject(new RegisteredFileRow($mediaFileId, $mediaItemId, $title->id, $title->existedBefore, $adoptedFileIds, $movedEpisodes, $leftTitleId));
    }

    /**
     * The live row that lists `$filePath` as {@see insertNewFileRow()} returns a row it wrote, or null
     * when none does. A read the database did not answer is a failure, so the caller writes nothing.
     *
     * @return Result<RegisteredFileRow>|null
     */
    private function liveRowAt(string $filePath): ?Result
    {
        $read = $this->mediaFileRepository->liveRowOfPath($filePath)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return $read;
        }
        $row = $read->getValue();
        if ($row === null) {
            return null;
        }
        $this->logger->verbose('Not written again, the library lists the file already: ' . LogText::path($filePath), LogCategory::forClass(self::class));

        return Result::successWithObject(new RegisteredFileRow(
            RowCast::int($row['media_file_id'] ?? null),
            RowCast::int($row['media_item_id'] ?? null),
            RowCast::int($row['media_title_id'] ?? null),
            true,
        ));
    }

    /**
     * The line of a file a task moved or renamed from row $oldFile to $filePath, with the episodes it
     * left where it went to others of its series.
     *
     * The line is the file's own in every case, see {@see resolveItem()}. A move into a title the
     * library already holds at $titlePath, other than the file's own, takes the line to that title. A
     * rename inside the title takes it to other episodes where
     * {@see MediaItemIdentityResolver::takesOtherEpisodes()} says so, and a film's video becomes the
     * part or the extra its new name gives. Every other file stays where it is, so a side file keeps
     * its video while the video is renamed beside it.
     *
     * A title is found here and never created. A task that renames a whole title folder moves
     * its files one by one and re-points the title at the new folder once the run ends, so a
     * title minted for the first file would split the title in two. A file moved into a folder
     * no title owns yet keeps its place until a scan registers the folder. A film kept loose, whose
     * title is its file, and renamed to a new name that is still a title of its own takes its
     * title along through {@see MediaItemIdentityResolver::followLooseFile()}.
     *
     * It runs inside the move's {@see MediaWriteTransaction}. A read that fails leaves the line where it
     * is, which the next library scan of the folder reads again.
     *
     * @return array{int, ?MovedEpisodes}
     */
    public function lineOfMovedFile(MediaFile $oldFile, string $filePath, string $titlePath): array
    {
        $stays = [$oldFile->mediaItemId, null];
        $titleRead = $this->mediaItemIdentityResolver->findTitleId($titlePath)->log($this->resultHandler, __METHOD__);
        if ($titleRead->isFailure()) {
            return $stays;
        }
        $titleId = $titleRead->getValue();
        if ($titleId < 1) {
            if ($titlePath !== '' && $titlePath === PathNormalizer::normalize($filePath)) {
                $this->mediaItemIdentityResolver->followLooseFile($oldFile->mediaItemId, PathNormalizer::normalize($oldFile->filePath), $titlePath, DbClock::now())
                    ->log($this->resultHandler, __METHOD__);
            }
            return $stays;
        }
        $sourceTitle = $this->mediaItemIdentityResolver->titleIdOfItem($oldFile->mediaItemId)->log($this->resultHandler, __METHOD__);
        if ($sourceTitle->isFailure()) {
            return $stays;
        }
        if ($titleId === $sourceTitle->getValue()) {
            $moves = $this->mediaItemIdentityResolver->takesAnotherPlace($oldFile->mediaItemId, $oldFile->filePath, $filePath)->log($this->resultHandler, __METHOD__);
            if ($moves->isFailure() || !$moves->getValue()) {
                return $stays;
            }
        }

        $scanned = $this->buildScannedFile($filePath, $titlePath, false);
        [$mediaItemId, $movedEpisodes] = $scanned === null ? [0, null] : $this->resolveItem($scanned, $titleId, $oldFile->id);
        if ($mediaItemId < 1) {
            $this->logger->warning('Kept the source item of a moved file, because no item resolved at its new place: ' . LogText::path($filePath), LogCategory::forClass(self::class));
            return $stays;
        }
        $this->logger->verbose(sprintf('A moved file is in title %d on line %d: %s', $titleId, $mediaItemId, LogText::path($filePath)), LogCategory::forClass(self::class));

        return [$mediaItemId, $movedEpisodes];
    }

    /**
     * The line of a file that a move brought back from outside the libraries, whose removed row `$file`
     * is live again at its path, or 0 where none was found, which is logged.
     *
     * The line is the file's own. It goes to the title at $titlePath where a newer file took it to
     * another title meanwhile, see {@see lineOfMovedFile()}. A file whose title was deleted while it was
     * away has no line, and gets the title and the line that a new file there would.
     *
     * It runs inside a {@see MediaWriteTransaction} of the caller.
     */
    public function lineOfReturnedFile(MediaFile $file, string $titlePath): int
    {
        if ($file->mediaItemId > 0) {
            return $this->lineOfMovedFile($file, $file->filePath, $titlePath)[0];
        }
        $scanned = $titlePath === '' ? null : $this->buildScannedFile($file->filePath, $titlePath, false);
        $titled = $scanned === null ? null : $this->titleOf($scanned, null)->log($this->resultHandler, __METHOD__);
        if ($scanned === null || $titled?->isSuccess() !== true || $titled->getValue()[0]->withheld) {
            return 0;
        }

        return $this->resolveItem($scanned, $titled->getValue()[0]->id, null)[0];
    }

    /**
     * The title of a file, created where its folder has none, and the ids of the files without a title
     * that joined it then.
     *
     * @return Result<array{TitleResolution, list<int>}>
     */
    private function titleOf(ScannedFile $scanned, ?int $knownTitleId): Result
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
                return Result::databaseFailure($adopted->getMessage());
            }
            $adoptedFileIds = $adopted->getValue();
        }

        return Result::successWithArray([$title, $adoptedFileIds]);
    }

    /**
     * The line $scanned goes on in title $titleId, or 0, and the episodes its line left where it went to
     * others of its series, and the title its line left for this one or 0.
     *
     * A file with an earlier row, $ownFileId, goes on with that row's line, which goes to the place the
     * file's path gives it. An episode file renamed, moved, or replaced inside its title keeps its
     * place too while its name takes it to no other episode, see {@see staysByName()}. A line that goes
     * to another title is noted for the title it left, because that title may have moved with all of its
     * files, see {@see LeftTitleRepository}.
     *
     * @return array{int, ?MovedEpisodes, int}
     */
    private function resolveItem(ScannedFile $scanned, int $titleId, ?int $ownFileId, bool $startsLine = false): array
    {
        \assert($scanned->now !== null);

        $earlier = null;
        if ($ownFileId !== null) {
            // A read the database did not answer registers nothing, because a new line would part the
            // file from its history.
            $read = $this->mediaFileRepository->findFileById($ownFileId)->log($this->resultHandler, __METHOD__);
            if ($read->isFailure()) {
                return [0, null, 0];
            }
            $earlier = ($read->getValue()->mediaItemId ?? 0) > 0 ? $read->getValue() : null;
        }
        $numbers = null;
        $leftTitle = 0;
        $before = [];
        if ($earlier !== null) {
            $title = $this->mediaItemIdentityResolver->titleIdOfItem($earlier->mediaItemId)->log($this->resultHandler, __METHOD__);
            $stays = $title->isFailure() || $title->getValue() !== $titleId ? Result::successWithBool(false) : $this->staysByName($scanned, $earlier)->log($this->resultHandler, __METHOD__);
            $placed = $title->isFailure() || $title->getValue() === $titleId ? Result::success() : $this->placedInRenamedFolder($scanned, $earlier)->log($this->resultHandler, __METHOD__);
            $held = $this->mediaItemIdentityResolver->entriesOfItem($earlier->mediaItemId)->log($this->resultHandler, __METHOD__);
            if ($title->isFailure() || $stays->isFailure() || $placed->isFailure() || $held->isFailure()) {
                return [0, null, 0];
            }
            if ($stays->getValue()) {
                $given = $this->mediaItemIdentityResolver->giveBackLine($earlier->mediaItemId, $earlier->id, $scanned->now)->log($this->resultHandler, __METHOD__);

                return [$given->isFailure() ? 0 : $earlier->mediaItemId, null, 0];
            }
            $numbers = $placed->getValue();
            $leftTitle = $title->getValue() === $titleId ? 0 : $title->getValue();
            $before = $leftTitle === 0 ? $held->getValue() : [];
        }
        $mediaItemId = $this->mediaItemIdentityResolver->resolveItemIdForEntries(
            $titleId,
            $scanned->mediaKind,
            $numbers['season'] ?? $scanned->volumeNumber,
            $numbers['episodes'] ?? $scanned->entryNumbers,
            $scanned->now,
            $scanned->fileExtension,
            $numbers === null ? $scanned->absoluteNumbers : [],
            $scanned->filePath,
            $scanned->titlePath,
            $earlier?->id,
            $startsLine,
        );
        if ($mediaItemId < 1 || $earlier === null || $mediaItemId !== $earlier->mediaItemId) {
            return [$mediaItemId, null, 0];
        }
        if ($leftTitle > 0) {
            $noted = self::isSideFile($scanned) ? null : $this->leftTitles?->note($leftTitle, $mediaItemId, $earlier->id, $scanned->now)->log($this->resultHandler, __METHOD__);

            return [$noted?->isFailure() === true ? 0 : $mediaItemId, null, $leftTitle];
        }
        $after = $before === [] ? Result::successWithArray([]) : $this->mediaItemIdentityResolver->entriesOfItem($mediaItemId)->log($this->resultHandler, __METHOD__);
        $moved = $after->isSuccess() && $after->getValue() !== [] && $after->getValue() !== $before;
        $isEpisode = $scanned->mediaKind === MediaKind::Series && !self::isSideFile($scanned);

        return [$mediaItemId, $moved && $isEpisode ? new MovedEpisodes($titleId, $before, $after->getValue()) : null, 0];
    }

    /** Whether the file is a subtitle, a poster, or another file beside a video. */
    private static function isSideFile(ScannedFile $scanned): bool
    {
        return $scanned->fileExtension !== '' && !FileTypeService::isPrimaryMediaExtension($scanned->fileExtension);
    }

    /**
     * The episodes Sonarr or a person put a video on, where the scan finds it at the same place in a
     * renamed title folder, or null where its name decides, as {@see MediaItemIdentityResolver::placedNumbers()}
     * says. The folder it was in is gone then, while a file moved alone into another series leaves its
     * folder there and goes by its name, because it is an episode of that series now.
     *
     * @return Result<array{season: int, episodes: non-empty-list<int>}|null>
     */
    private function placedInRenamedFolder(ScannedFile $scanned, MediaFile $earlier): Result
    {
        $oldPath = PathNormalizer::normalize($earlier->filePath);
        $inside = substr(PathNormalizer::normalize($scanned->filePath), strlen($scanned->titlePath));
        $oldFolder = substr($oldPath, 0, -strlen($inside));
        if ($inside === '' || !str_ends_with($oldPath, $inside) || $oldFolder === $scanned->titlePath || is_dir(WindowsLongPath::forPhp($oldFolder))) {
            return Result::success();
        }

        return $this->mediaItemIdentityResolver->placedNumbers($earlier->mediaItemId, $scanned->filePath);
    }

    /**
     * Whether an episode file renamed, moved, or replaced inside its title stays on its episodes, or its
     * name decides them.
     *
     * A name whose numbers stay the same, or that holds none any more, says nothing new about the
     * episode, and Sonarr or a person may have placed the file on an episode its name never gave, so an
     * upgrade under the same name stays there too, until Sonarr says otherwise. The name still decides
     * where it gives the very episodes the file is on, because the part is read from the folder then,
     * and for a side file whose name holds no number, which belongs to the series.
     *
     * @return Result<bool>
     */
    private function staysByName(ScannedFile $scanned, MediaFile $earlier): Result
    {
        $numbered = $scanned->volumeNumber !== null && $scanned->entryNumbers !== [];
        if ($scanned->mediaKind !== MediaKind::Series || (!$numbered && self::isSideFile($scanned))) {
            return Result::successWithBool(false, '', LogLevel::Debug);
        }
        $moves = $this->mediaItemIdentityResolver->takesOtherEpisodes($earlier->mediaItemId, $earlier->filePath, $scanned->filePath);
        if ($moves->isFailure() || $moves->getValue()) {
            return $moves->isFailure() ? $moves : Result::successWithBool(false, '', LogLevel::Debug);
        }
        $isOnThem = $numbered ? $this->mediaItemIdentityResolver->isOnEpisodes($earlier->mediaItemId, $scanned->volumeNumber, $scanned->entryNumbers) : Result::successWithBool(false, '', LogLevel::Debug);

        return $isOnThem->isFailure() ? $isOnThem : Result::successWithBool(!$isOnThem->getValue(), '', LogLevel::Debug);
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
                    : $this->followGoneFile($scanned) ?? $this->insertNewFileRow($scanned, startsLine: $startsLine);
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
     * Takes `$scanned` as the file the library lists elsewhere, when that file is gone and has the same
     * size and bytes, as a library scan takes a file it finds renamed or moved, and gives the row it
     * wrote, or null when no such file is gone and the file is new.
     *
     * A task can be handed a file that was renamed or moved after the last library scan, and taking it
     * as new would give it a second live row beside the one at its old path, with a line of its own and
     * no history, until the next library scan. The old row is set aside as renamed or moved, the new
     * row continues its line, and its release facts and MediaInfo follow it, because its bytes did not
     * change. It runs in the caller's write.
     *
     * @return Result<RegisteredFileRow>|null
     */
    private function followGoneFile(ScannedFile $scanned): ?Result
    {
        $read = $this->fileChanges?->goneSourceOf($scanned)->log($this->resultHandler, __METHOD__);
        /** @var array{media_file_id: int, file_path: string}|null $source */
        $source = $read?->isSuccess() === true ? $read->getValue() : null;
        if ($source === null) {
            return $read?->isFailure() === true ? $read : null;
        }
        \assert($scanned->now !== null);
        $oldId = (int) $source['media_file_id'];
        $reason = PathNormalizer::sameFolder($source['file_path'], $scanned->filePath) ? DeleteReason::RENAMED : DeleteReason::MOVED;
        $deleted = $this->mediaFileLifecycleRepository->softDeleteFile($oldId, $scanned->now, $reason);
        if ($deleted->isFailure()) {
            return $deleted;
        }
        $inserted = $this->insertNewFileRow($scanned, ownFileId: $oldId);
        if ($inserted->isFailure()) {
            return $inserted;
        }
        $newId = $inserted->getValue()->mediaFileId;
        $this->mediaFileReleaseRepository?->carryOverAndMerge($oldId, $newId, basename($source['file_path']), $scanned->filename, $scanned->now)->log($this->resultHandler, __METHOD__);
        $relinked = $this->mediaInfo?->relinkMediaFileId($oldId, $newId);
        if ($relinked?->isFailure() === true) {
            return $relinked;
        }
        $this->logger->info(sprintf(
            'The file at %s is the file the library listed at %s, which is gone, so it keeps its line (old=%d new=%d).',
            LogText::path($scanned->filePath),
            LogText::path($source['file_path']),
            $oldId,
            $newId,
        ), LogCategory::forClass(self::class));

        return $inserted;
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
        $extension = strtolower(FileExtension::of($filename));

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
