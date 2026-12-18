<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Config\Cli\RunEnvironment;
use App\Config\Model\MediaKind;
use App\Config\Model\MediaKindGrain;
use App\Core\Files\FolderCase;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Library\Extensions\FileTypeService;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Rename\SidecarFiles;
use App\Library\Scanner\AbsoluteEpisodeName;
use App\Library\Scanner\FilmFileRoleParser;
use App\Library\Scanner\MediaKindEntryParsers;
use App\Library\TitleHistory\TitleChangeCause;
use App\Library\ValueObjects\TitleMetadata;
use App\Library\ValueObjects\TitleResolution;

/**
 * The single home for the media-identity resolution rules, the title find-or-create and the
 * episode-aware media_item mapping, shared by every path that turns a file into a durable
 * identity.
 *
 * {@see resolveItemIdForEntries()} takes one of eight branches, by the kind's
 * {@see MediaKind::grain()}.
 *
 * | Case | Item it resolves to |
 * |---|---|
 * | A film's extra, primary media whose path {@see FilmFileRoleParser} reads as one | The extra item for its title and key, found or created. |
 * | A movie's companion whose key equals an extra's key or extends it at a dot | That extra item, found and never created. |
 * | Any other file of a kind measured at the title, a movie | The single title-level item for the part {@see FilmPartStacks} reads from its folder, found or created. |
 * | A volume and entry kind with a resolvable volume and entry set | The exact-entry-set item for the part {@see EntryPartStacks} reads from its folder, matched on the complete ordered entry list rather than on the first entry. |
 * | A companion file naming a volume and entry set that already exist | That same exact-entry-set item, found and never created. |
 * | A companion file that landed nowhere above | The title-level item. |
 * | Primary media that landed nowhere above, such as an unparsable episode or any track | A dedicated item per file, refined later by tags or by Plex. A file replaced under the same name keeps the dedicated item of the row it replaces. |
 * | A path with no kind | The same split, with a companion joining the title and primary media alone. |
 *
 * A music file arrives with no entries, because {@see MediaKindEntryParsers} reads none from a
 * music name, and {@see MusicTagIdentityRefiner} links its item from the file's tags.
 *
 * A companion file joins the title because a cover, a subtitle, a cue sheet or an nfo carries no
 * media of its own, so it belongs to the title the way a movie's sidecar does. Without that rule
 * an album's artwork minted an item per image, 21,000 of them on the first full music load,
 * inflating item counts and turning artwork-only folders into trackless albums.
 *
 * A companion file may find an episode or a track and may never create one. The volume and the
 * entry lookups on its branch are find-only, so a half-finished download named
 * `Show - S01E11 - Name.mkv.part` no longer mints episode 11 for a show that has ten, and a
 * stray `.srt` no longer mints the episode it names. Identity is durable under
 * docs/MEDIA_IDENTITY.md, so a fabricated episode outlived both the download and the scan that
 * made it.
 *
 * Primary media never shares the title-level item outside movies, because that would merge
 * unrelated episodes or tracks into one identity. What each file is comes from the one policy in
 * {@see \App\Library\Extensions\FileTypeService::isPrimaryMediaExtension()}.
 *
 * Each branch stamps `media_items.kind`, and the title branch reads it back. A title item and a
 * dedicated item are the same shape in every other column, both carrying no `media_entry_items`
 * rows, so the absence test the title lookup used could not tell them apart and handed a
 * companion whichever had the lower id. See {@see MediaItemKind}.
 *
 * Both the library scanner in {@see \App\Library\Scanner\LibraryScanner} and the
 * on-the-fly registration in {@see \App\Library\Services\LiveFileRegistrar}, used when a
 * task touches a file that is not tracked yet, call these methods, so a file lands on the same
 * media_item whichever path sees it first. A second copy of these rules on the on-the-fly path
 * used a NULL-episode title-level item and collapsed every episode of a show onto one identity.
 */
class MediaItemIdentityResolver
{
    public function __construct(
        private readonly MediaIdentityRepository $mediaIdentityRepository,
        private readonly MediaTypeClassifier     $mediaTypeClassifier,
        private readonly MediaKindEntryParsers   $mediaKindEntryParsers,
        private readonly FilmFileRoleParser      $filmFileRoleParser,
        private readonly FilmPartStacks          $filmPartStacks,
        private readonly EntryPartStacks         $entryPartStacks,
        private readonly LoggerInterface         $logger,
    ) {}

    /**
     * Finds or creates the media_title_id for $titlePath.
     *
     * The returned {@see TitleResolution::$existedBefore} tells the caller whether the id is safe
     * to cache, or was created inside a write transaction that is still open and may roll back.
     * This method never touches a per-scan cache, because caching stays a caller's concern.
     *
     * An empty title path is refused with id 0 and nothing is read or written. It names a file
     * outside every library, and a lookup would join the file to the one title stored with an
     * empty path, whatever that title is.
     *
     * A path no title holds takes a title whose folder moved there, by {@see movedTitleId()},
     * before a new title is created. A file that may not make a title, as
     * {@see TitleMakingFileRule} decides, gets {@see TitleResolution::withheld()} there instead.
     * A read the database does not answer is refused with id 0 and creates nothing, because the
     * path may hold a title that the read could not find.
     */
    public function resolveTitleId(string $titlePath, TitleMetadata $titleMetadata, string $now, bool $mayCreate = true): TitleResolution
    {
        if ($titlePath === '') {
            $this->logger->verbose('Refused a title for a path outside every library.', LogCategory::forClass(self::class));
            return new TitleResolution(0, false);
        }

        $read = $this->mediaIdentityRepository->findTitleByPath($titlePath);
        if ($read->isFailure()) {
            $this->logger->warning('Refused a title, because the database did not answer for its folder: ' . LogText::path($titlePath) . '. ' . $read->getMessage(), LogCategory::forClass(self::class));
            return new TitleResolution(0, false);
        }
        $titleRow = $read->getValue();
        if ($titleRow === null && !$mayCreate) {
            $this->logger->debug('No title holds the path, and the file makes none: ' . LogText::path($titlePath), LogCategory::forClass(self::class));
            return TitleResolution::withheld();
        }
        if ($titleRow === null) {
            $movedId = $this->movedTitleId($titlePath, $titleMetadata, $now);
            if ($movedId > 0) {
                // The move is written inside the caller's open transaction, so it is not cached.
                return new TitleResolution($movedId, false);
            }
            $this->logger->verbose('No existing media_title for path, creating: ' . LogText::path($titlePath), LogCategory::forClass(self::class));
            $created = $this->mediaIdentityRepository->createTitle($titleMetadata, $now);
            if ($created->isFailure()) {
                $this->logger->error($created->getMessage(), LogCategory::forClass(self::class));
                return new TitleResolution(0, false);
            }
            return new TitleResolution($created->getValue(), false);
        }

        $mediaTitleId = RowCast::int($titleRow['id']);
        $this->logger->debug('Linked to existing media_title id=' . $mediaTitleId, LogCategory::forClass(self::class));
        return new TitleResolution($mediaTitleId, true);
    }

    /**
     * Moves the title whose folder moved to `$titlePath` there, and returns its id, or 0 when
     * none did. A title moved when its folder has the same name and the name carries a TheTVDB
     * or TMDB id, it is of the same kind, it is the only such title, and its own folder is gone
     * while the folder that held it still answers. See docs/MEDIA_IDENTITY.md "A title folder
     * moved outside the app keeps its title".
     */
    private function movedTitleId(string $titlePath, TitleMetadata $titleMetadata, string $now): int
    {
        $kind = $titleMetadata->getKind();
        $tvdbId = $titleMetadata->getTvdbId();
        $tmdbId = $titleMetadata->getTmdbId();
        if ($kind === null || ($tvdbId === null && $tmdbId === null)) {
            return 0;
        }

        $found = $this->mediaIdentityRepository->findTitlesInFolderOfSameName($titlePath, $kind, $tvdbId, $tmdbId);
        if ($found->isFailure()) {
            $this->logger->warning($found->getMessage(), LogCategory::forClass(self::class));
            return 0;
        }
        $candidates = $found->getValue();
        if (count($candidates) !== 1) {
            return 0;
        }
        $titleId = (int) array_key_first($candidates);
        $oldPath = $candidates[$titleId];
        if ($oldPath === '' || !TitleFolderPresence::isGoneFromAnsweringParent($oldPath)) {
            return 0;
        }

        // The Title History row names the run that found the folder moved, because neither it nor
        // Tabularr moved it, and no media manager is known to list the title there, as one that
        // does was asked by MovedTitleClaims before the scan reached this file.
        $moved = $this->mediaIdentityRepository->moveTitleToPath($titleId, $titlePath, $now, TitleChangeCause::found(RunEnvironment::jobId()));
        if ($moved->isFailure()) {
            $this->logger->error($moved->getMessage(), LogCategory::forClass(self::class));
            return 0;
        }
        $this->logger->info(sprintf(
            'Title %d moved with its folder: "%s" to "%s".',
            $titleId,
            LogText::path($oldPath),
            LogText::path($titlePath),
        ), LogCategory::forClass(self::class));

        return $titleId;
    }

    /**
     * Points a film kept loose at its new file when a task renamed or moved it to a new name that is
     * still a title of its own and that no title holds yet, and returns whether the title moved.
     *
     * A loose film's title path is its file, so without this the rename would leave the title
     * empty and the next scan would make a new title at the new name without the old one's links,
     * tags, and choices, while a renamed title folder keeps its title. Only the title whose path is
     * the file's old path follows, which a film in a title folder never has. It runs inside the
     * move's transaction. See docs/MEDIA_IDENTITY.md "A film kept loose keeps its title when a
     * task renames it".
     *
     * @return Result<bool>
     */
    public function followLooseFile(int $mediaItemId, string $oldFilePath, string $newTitlePath, string $now): Result
    {
        $sourceTitle = $this->titleIdOfItem($mediaItemId);
        if ($sourceTitle->isFailure()) {
            return $sourceTitle;
        }
        $oldTitle = $this->findTitleId($oldFilePath);
        if ($oldTitle->isFailure()) {
            return $oldTitle;
        }
        $titleId = $sourceTitle->getValue();
        if ($titleId < 1 || $oldTitle->getValue() !== $titleId) {
            return Result::successWithBool(false);
        }
        // The task's own run is named on the Title History row, so the row leads to its log.
        $moved = $this->mediaIdentityRepository->moveTitleToPath($titleId, $newTitlePath, $now, TitleChangeCause::tabularr());
        if ($moved->isFailure()) {
            return $moved;
        }
        $this->logger->verbose(sprintf('A loose film takes title %d to its new name: "%s" to "%s".', $titleId, LogText::path($oldFilePath), LogText::path($newTitlePath)), LogCategory::forClass(self::class));

        return Result::successWithBool(true);
    }

    /**
     * The id of the title stored at $titlePath, 0 when none is, or a failure when the database
     * did not answer. It never creates one, and an empty path, which names a file outside every
     * library, finds nothing.
     *
     * @return Result<int>
     */
    public function findTitleId(string $titlePath): Result
    {
        if ($titlePath === '') {
            return Result::successWithInt(0);
        }
        $read = $this->mediaIdentityRepository->findTitleByPath($titlePath);

        return $read->isFailure() ? $read : Result::successWithInt(RowCast::int($read->getValue()['id'] ?? 0));
    }

    /**
     * The id of the title $mediaItemId belongs to, 0 when the item is unknown, or a failure when
     * the database did not answer.
     *
     * @return Result<int>
     */
    public function titleIdOfItem(int $mediaItemId): Result
    {
        if ($mediaItemId < 1) {
            return Result::successWithInt(0);
        }
        $read = $this->mediaIdentityRepository->findMediaItemById($mediaItemId);

        return $read->isFailure() ? $read : Result::successWithInt(RowCast::int($read->getValue()['media_title_id'] ?? 0));
    }

    /**
     * @param list<int> $entryNumbers
     * @param list<int> $absoluteNumbers
     * @param string $fileExtension The file's own extension, which decides whether it carries
     *        media and gets its own item or accompanies media and joins the title-level item. An
     *        empty extension is treated as primary, which is the conservative choice, because an
     *        unknown file keeping its own identity is recoverable and merging is not.
     * @param string $filePath The file's path and its title's, which a movie's extras and a
     *        split file's part are read from. A caller that has neither passes empty strings,
     *        and the file then lands on part 1, a movie file on the title item.
     * @param int|null $replacedFileId The row of a file replaced under the same name, whose
     *        dedicated item the file keeps wherever it would be given a dedicated item of its own,
     *        as a home video or an episode file that reads as no episode is. A new item there
     *        would start the file's history again at every replacement. See
     *        docs/MEDIA_IDENTITY.md "A file replaced under its own name keeps its item".
     * @param int|null $formerItemId The line of the file this one renamed or replaced, which a
     *        video continues first where it links the same episodes.
     * @param bool $startsLine Whether a video starts a line of its own whatever lines its episodes
     *        have, as each part a split cuts from a file does.
     */
    public function resolveItemIdForEntries(
        int $titleId,
        ?MediaKind $mediaKind,
        ?int $volumeNumber,
        array $entryNumbers,
        string $now,
        string $fileExtension = '',
        array $absoluteNumbers = [],
        string $filePath = '',
        string $titlePath = '',
        ?int $replacedFileId = null,
        ?int $formerItemId = null,
        bool $startsLine = false,
    ): int {
        if ($titleId < 1) {
            return 0;
        }
        $grain = $mediaKind?->grain();
        if ($grain === MediaKindGrain::Title) {
            $extraItemId = $filePath === '' ? null : $this->findOrCreateFilmExtraItem($titleId, $filePath, $titlePath, $fileExtension, $now, $formerItemId, $startsLine);
            if ($extraItemId !== null) {
                return $extraItemId;
            }
            $partNumber = $filePath === '' ? 1 : $this->filmPartStacks->partFor($titleId, $filePath, $titlePath, $fileExtension, $now);
            if (!$this->carriesMedia($fileExtension)) {
                $ofVideo = $this->itemOfItsPlacedVideo($titleId, $filePath, $mediaKind, null, []);
                if ($ofVideo !== null) {
                    return $ofVideo;
                }
            }
            $result = match (true) {
                !$this->carriesMedia($fileExtension) => $this->mediaIdentityRepository->findOrCreateTitleItem($titleId, $partNumber, $now),
                $startsLine                         => $this->mediaIdentityRepository->newLineForTitle($titleId, $partNumber, $now),
                default                             => $this->mediaIdentityRepository->lineForTitle($titleId, $partNumber, $now),
            };
            return $result->isSuccess() ? $result->getValue() : 0;
        }
        if ($mediaKind !== null && $grain === MediaKindGrain::VolumeAndEntry && $volumeNumber !== null && $entryNumbers !== []) {
            $partNumber = $filePath === '' ? 1 : $this->entryPartStacks->partFor($titleId, $mediaKind, $filePath, $fileExtension, $now);
            if ($this->carriesMedia($fileExtension)) {
                return $this->resolveEntryItemForMedia(
                    $titleId,
                    $volumeNumber,
                    $entryNumbers,
                    $partNumber,
                    $now,
                    $absoluteNumbers,
                    $replacedFileId,
                    $formerItemId,
                    $startsLine,
                );
            }

            $companionItemId = $this->itemOfItsPlacedVideo($titleId, $filePath, $mediaKind, $volumeNumber, $entryNumbers)
                ?? $this->findEntryItemForCompanion($titleId, $volumeNumber, $entryNumbers, $partNumber);
            if ($companionItemId !== null) {
                return $companionItemId;
            }
        }
        // A name in four digits joins only an episode Sonarr gave that absolute number, see AbsoluteEpisodeName::longOf().
        if ($absoluteNumbers === [] && $filePath !== '') {
            $absoluteNumbers = AbsoluteEpisodeName::longOf($filePath);
        }
        if ($mediaKind !== null && $grain === MediaKindGrain::VolumeAndEntry && $volumeNumber === null && $entryNumbers === [] && $absoluteNumbers !== []) {
            $absoluteItemId = $this->itemByAbsoluteNumbers($titleId, $mediaKind, $absoluteNumbers, $filePath, $fileExtension, $now);
            if ($absoluteItemId !== null) {
                return $absoluteItemId;
            }
        }

        // A companion file, such as artwork, a subtitle, a cue sheet or an nfo, carries no media
        // of its own, so it rides the video its name belongs to, and any other one joins the title's own item rather than minting one per file, which is
        // the shape a movie's sidecar has.
        if (!$this->carriesMedia($fileExtension)) {
            $ofVideo = $volumeNumber === null ? $this->itemOfItsPlacedVideo($titleId, $filePath, $mediaKind, null, []) : null;
            if ($ofVideo !== null) {
                return $ofVideo;
            }
            $result = $this->mediaIdentityRepository->findOrCreateTitleItem($titleId, 1, $now);
            return $result->isSuccess() ? $result->getValue() : 0;
        }

        return $this->keptOrNewDedicatedItem($titleId, $replacedFileId, $now);
    }

    /**
     * The dedicated item of title $titleId that the row $replacedFileId is on, which a file
     * replaced under the same name keeps, or a new dedicated item when there is no such row or
     * item, or 0 when the database did not answer. A new item there would start the file's history
     * again and leave its item empty, so the file is refused and the next scan asks again. The
     * failure is logged.
     */
    private function keptOrNewDedicatedItem(int $titleId, ?int $replacedFileId, string $now, int $partNumber = 1): int
    {
        if ($replacedFileId !== null && $replacedFileId > 0) {
            $found = $this->mediaIdentityRepository->findDedicatedItemOfFile($replacedFileId, $titleId);
            if ($found->isFailure()) {
                $this->logger->warning('Read no item of the replaced file row ' . $replacedFileId . ', so the file gets no item now: ' . $found->getMessage(), LogCategory::forClass(self::class));

                return 0;
            }
            if ($found->getValue() !== null) {
                return $found->getValue();
            }
        }

        return $this->mediaIdentityRepository->createMediaItem($titleId, null, $now, $partNumber);
    }

    /**
     * The item of the episodes a name in absolute numbers alone holds, as `Show - 076 - Title.mkv`, or
     * null where no episode holds each number once. It creates no episode, because the name says no
     * season: only Sonarr's episodes carry an absolute number before a file joins them, and
     * {@see AbsoluteEpisodeLinks} joins the files a scan found before Sonarr gave the numbers. A
     * companion joins the item of its video, and never makes one.
     *
     * @param list<int> $absoluteNumbers
     */
    private function itemByAbsoluteNumbers(int $titleId, MediaKind $mediaKind, array $absoluteNumbers, string $filePath, string $fileExtension, string $now): ?int
    {
        $entries = $this->mediaIdentityRepository->findEntriesByAbsoluteNumbers($titleId, $absoluteNumbers);
        if ($entries->isFailure()) {
            $this->logger->warning('Read no episode by its absolute number for ' . LogText::path($filePath) . ': ' . $entries->getMessage(), LogCategory::forClass(self::class));

            return null;
        }
        if ($entries->getValue() === []) {
            return null;
        }
        $partNumber = $filePath === '' ? 1 : $this->entryPartStacks->partFor($titleId, $mediaKind, $filePath, $fileExtension, $now);
        if (!$this->carriesMedia($fileExtension)) {
            $found = $this->mediaIdentityRepository->findExactItemForEntries($titleId, $entries->getValue(), $partNumber);

            return $found->isSuccess() ? $found->getValue() : null;
        }
        $item = $this->mediaIdentityRepository->lineForEntries($titleId, $entries->getValue(), $partNumber, $now);

        return $item->isSuccess() ? $item->getValue() : 0;
    }

    /**
     * The extra item a file keeps across a rename or move the scan detected, or null.
     *
     * A file whose superseded row is on an extra of the same title, and whose new path still
     * reads as an extra, keeps that item, so the extra's history stays one timeline. Once the
     * row is in, {@see FilmExtraKeyFollower} moves the item's key to the new path.
     */
    public function extraItemKeptByRelocation(int $titleId, int $supersededFileId, string $filePath, string $titlePath): ?int
    {
        if ($titleId < 1 || $filePath === '' || !$this->filmFileRoleParser->parse($filePath, $titlePath)->isExtra()) {
            return null;
        }
        $found = $this->mediaIdentityRepository->findExtraItemOfFile($supersededFileId, $titleId);
        if ($found->isFailure()) {
            $this->logger->warning('Read no extra item for the file ' . LogText::path($filePath) . ' replaced: ' . $found->getMessage(), LogCategory::forClass(self::class));
            return null;
        }

        return $found->getValue();
    }

    /**
     * The extra item a movie file belongs to, or null when it belongs to the title's item.
     *
     * A video whose path reads as an extra goes on a line of the extra of its key, which a second
     * copy of the extra makes anew, as {@see MediaIdentityRepository::lineForExtra()} says, and on a
     * new line where it starts one. Any other file joins an existing extra whose key its own key
     * equals or extends, so `Trailers/Teaser.srt` and `Trailers/Teaser.en.srt` ride
     * `Trailers/Teaser.mkv`, and it never creates one. A video is told by its extension alone here,
     * so a file with none never mints an extra.
     */
    private function findOrCreateFilmExtraItem(int $titleId, string $filePath, string $titlePath, string $fileExtension, string $now, ?int $formerItemId, bool $startsLine): ?int
    {
        if ($fileExtension !== '' && FileTypeService::isPrimaryMediaExtension($fileExtension)) {
            if (!$this->filmFileRoleParser->parse($filePath, $titlePath)->isExtra()) {
                return null;
            }
            $key = $this->filmFileRoleParser->extraKey($filePath, $titlePath);
            $created = $startsLine
                ? $this->mediaIdentityRepository->newLineForExtra($titleId, $key, $now)
                : $this->mediaIdentityRepository->lineForExtra($titleId, $key, $now, $formerItemId);
            if ($created->isFailure()) {
                $this->logger->error($created->getMessage(), LogCategory::forClass(self::class));
                return null;
            }
            return $created->getValue();
        }

        return $this->findExtraItemForCompanion($titleId, $filePath, $titlePath);
    }

    /** The extra item whose key a movie companion's key equals or extends, found and never created. */
    private function findExtraItemForCompanion(int $titleId, string $filePath, string $titlePath): ?int
    {
        $found = $this->mediaIdentityRepository->findExtraItemForCompanion($titleId, $this->filmFileRoleParser->extraKey($filePath, $titlePath));
        if ($found->isFailure()) {
            $this->logger->warning('Read no extra for the companion ' . LogText::path($filePath) . ': ' . $found->getMessage(), LogCategory::forClass(self::class));
            return null;
        }

        return $found->getValue();
    }

    /**
     * Whether the file carries the media rather than accompanying it.
     *
     * An empty extension counts as carrying it, which is the conservative choice, because an
     * unknown file keeping its own identity is recoverable and merging is not.
     */
    private function carriesMedia(string $fileExtension): bool
    {
        return $fileExtension === '' || FileTypeService::isPrimaryMediaExtension($fileExtension);
    }

    /**
     * The item for the exact ordered entry set a media-carrying file resolves to, creating the
     * volume, the entries and the item that are missing.
     *
     * A leaf ordinal that will not resolve gives the file a dedicated item rather than the
     * shared title-level one, so two unparsable episodes never merge into one identity.
     *
     * @param list<int> $entryNumbers
     * @param list<int> $absoluteNumbers
     */
    private function resolveEntryItemForMedia(
        int $titleId,
        int $volumeNumber,
        array $entryNumbers,
        int $partNumber,
        string $now,
        array $absoluteNumbers,
        ?int $replacedFileId = null,
        ?int $formerItemId = null,
        bool $startsLine = false,
    ): int {
        $entryIds = $this->findOrCreateEntries($titleId, $volumeNumber, $entryNumbers, $absoluteNumbers, $now);
        if ($entryIds === []) {
            $this->logger->debug('Could not resolve an entry for series file - dedicated media_item (title id=' . $titleId . ')', LogCategory::forClass(self::class));
            return $this->keptOrNewDedicatedItem($titleId, $replacedFileId, $now, $partNumber);
        }

        $result = $startsLine
            ? $this->mediaIdentityRepository->newLineForEntries($titleId, $entryIds, $partNumber, $now)
            : $this->mediaIdentityRepository->lineForEntries($titleId, $entryIds, $partNumber, $now, $formerItemId);

        return $result->isSuccess() ? $result->getValue() : 0;
    }

    /**
     * Whether a rename takes a file of the item $mediaItemId to other episodes, which is the one
     * rule for a file renamed by a task, by a media manager, or by a person outside Tabularr.
     *
     * It does when the new name numbers other episodes than the old one. A name that keeps its
     * numbers, or that holds none, leaves the file where it is, because Sonarr or a person may have
     * placed the file on an episode its name never gave, unless the file is on no episode yet. A file whose item is already on the new
     * name's episodes stays too, as after a task that placed it before it recorded the rename. A
     * name in absolute numbers alone moves the file only to episodes Sonarr gave those numbers.
     *
     * @return Result<bool>
     */
    public function takesOtherEpisodes(int $mediaItemId, string $oldPath, string $newPath): Result
    {
        $stays = Result::successWithBool(false, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        $kind = $this->mediaTypeClassifier->getMediaKind($newPath);
        if ($mediaItemId < 1 || $kind !== MediaKind::Series) {
            return $stays;
        }
        $new = $this->mediaKindEntryParsers->parse($kind, $newPath, true);
        $old = $this->mediaKindEntryParsers->parse($kind, $oldPath, true);
        $numbered = $new->volumeNumber !== null && $new->entryNumbers !== [];
        if (!$numbered && ($new->absoluteNumbers === [] || $new->absoluteNumbers === $old->absoluteNumbers)) {
            return $stays;
        }
        $held = $this->mediaIdentityRepository->findEntryIdsForItem($mediaItemId);
        if ($held->isFailure()) {
            return Result::databaseFailure($held->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        if ($numbered && $held->getValue() !== [] && $new->volumeNumber === $old->volumeNumber && $new->entryNumbers === $old->entryNumbers) {
            return $stays;
        }
        if (!$numbered) {
            $title = $this->titleIdOfItem($mediaItemId);
            $entries = $title->isFailure() ? $title : $this->mediaIdentityRepository->findEntriesByAbsoluteNumbers($title->getValue(), $new->absoluteNumbers);

            return $entries->isFailure() ? $entries : Result::successWithBool($entries->getValue() !== [] && $entries->getValue() !== $held->getValue(), '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $on = $this->isOnEpisodes($mediaItemId, $new->volumeNumber, $new->entryNumbers);

        return $on->isFailure() ? $on : Result::successWithBool(!$on->getValue(), '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether a rename put these bytes at this path, see {@see MediaIdentityRepository::cameFromAnotherPath()}.
     *
     * @return Result<bool>
     */
    public function cameFromAnotherPath(int $titleId, string $filePath, ?string $edgeHash, int $fileSize): Result
    {
        return $this->mediaIdentityRepository->cameFromAnotherPath($titleId, $filePath, $edgeHash, $fileSize);
    }

    /**
     * Whether an item holds exactly these episodes, in order.
     *
     * @param list<int> $entryNumbers
     * @return Result<bool>
     */
    public function isOnEpisodes(int $mediaItemId, int $volumeNumber, array $entryNumbers): Result
    {
        $held = $this->mediaIdentityRepository->findEntryIdsForItem($mediaItemId);
        if ($held->isFailure()) {
            return Result::databaseFailure($held->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $numbers = $this->mediaIdentityRepository->findSeasonEpisodeByEntryIds($held->getValue());
        $on = array_map(static fn(int $entryId): array => [$numbers[$entryId]['season'] ?? null, $numbers[$entryId]['episode'] ?? null], $held->getValue());

        return Result::successWithBool($on === array_map(static fn(int $number): array => [$volumeNumber, $number], $entryNumbers), '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Points an item at the episodes its file's new name holds. The item is kept, so the file's
     * history stays one timeline, and an episode nothing points at any more stays.
     *
     * It runs inside a {@see \App\Library\Files\MediaWriteTransaction}.
     *
     * @return Result<list<int>> The item's entries now, in order.
     */
    public function renumberItem(int $mediaItemId, string $filePath, string $now): Result
    {
        $titleRead = $this->titleIdOfItem($mediaItemId);
        if ($titleRead->isFailure()) {
            return $titleRead;
        }
        $titleId = $titleRead->getValue();
        $kind = $this->mediaTypeClassifier->getMediaKind($filePath);
        $read = $this->mediaKindEntryParsers->parse($kind, $filePath);
        $numbered = $read->volumeNumber !== null && $read->entryNumbers !== [];
        if ($titleId < 1 || $kind?->grain() !== MediaKindGrain::VolumeAndEntry || (!$numbered && $read->absoluteNumbers === [])) {
            return Result::invalidArgumentFailure('The new name holds no episode of a title in the library.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        if ($numbered) {
            $entryIds = $this->findOrCreateEntries($titleId, $read->volumeNumber, $read->entryNumbers, $read->absoluteNumbers, $now);
        } else {
            $byAbsolute = $this->mediaIdentityRepository->findEntriesByAbsoluteNumbers($titleId, $read->absoluteNumbers);
            if ($byAbsolute->isFailure()) {
                return $byAbsolute;
            }
            $entryIds = $byAbsolute->getValue();
        }
        if ($entryIds === []) {
            return Result::databaseFailure('The episodes of the new name could not be stored.')->withCategory(LogCategory::forClass(self::class));
        }
        $linked = $this->mediaIdentityRepository->replaceItemEntryLinks($mediaItemId, $titleId, $entryIds, $now);

        return $linked->isFailure() ? $linked : Result::successWithArray($entryIds, 'Item renumbered.', LogLevel::Debug);
    }

    /**
     * The entries of these numbers in the title of an item, found or created as a rename creates them,
     * for a file whose media manager moved it to other episodes while its name kept the old numbers.
     *
     * @param non-empty-list<int> $entryNumbers
     * @return Result<non-empty-list<int>>
     */
    public function entriesNumbered(int $mediaItemId, int $volumeNumber, array $entryNumbers, string $now): Result
    {
        $titleRead = $this->titleIdOfItem($mediaItemId);
        if ($titleRead->isFailure()) {
            return $titleRead;
        }
        $entryIds = $titleRead->getValue() < 1 ? [] : $this->findOrCreateEntries($titleRead->getValue(), $volumeNumber, $entryNumbers, [], $now);

        return $entryIds === []
            ? Result::databaseFailure('The episodes the file moved to could not be stored.')->withCategory(LogCategory::forClass(self::class))
            : Result::successWithArray($entryIds, 'Episodes found.', LogLevel::Debug);
    }

    /**
     * The entries of these numbers, found or created, or none when one could not be.
     *
     * @param list<int> $entryNumbers
     * @param list<int> $absoluteNumbers
     * @return list<int>
     */
    private function findOrCreateEntries(int $titleId, int $volumeNumber, array $entryNumbers, array $absoluteNumbers, string $now): array
    {
        $volumeId = $this->mediaIdentityRepository->findOrCreateMediaVolume($titleId, $volumeNumber, $now);
        if ($volumeId < 1) {
            return [];
        }
        $entryIds = [];
        $absoluteNumbersMatch = count($entryNumbers) === count($absoluteNumbers);
        foreach ($entryNumbers as $position => $entryNumber) {
            $entryId = $this->mediaIdentityRepository->findOrCreateMediaEntry($titleId, $volumeId, $entryNumber, $now);
            if ($entryId === null || $entryId < 1) {
                return [];
            }
            $entryIds[] = $entryId;

            if ($absoluteNumbersMatch) {
                $write = $this->mediaIdentityRepository->setMediaEntryAbsoluteNumber(
                    $entryId,
                    $absoluteNumbers[$position],
                    true,
                );
                if ($write->isFailure()) {
                    $this->logger->warning($write->getMessage(), LogCategory::forClass(self::class));
                }
            }
        }

        return $entryIds;
    }

    /**
     * The item for the exact ordered entry set a companion file names, or null when the volume,
     * one of the entries or the item itself does not exist.
     *
     * A companion file may join an episode or a track and may never mint one, so every lookup
     * here is find-only. Found, the file rides that item, which is what keeps a subtitle named
     * after its episode on the episode. Null sends the caller to the title-level item, the same
     * place a companion that parsed nothing lands.
     *
     * A `Show - S01E11 - Name.mkv.part` beside a ten-episode show used to mint episode 11, and
     * an episode is durable under docs/MEDIA_IDENTITY.md, so it outlived the download it was
     * half of. A stray `.srt` for an episode no video exists for did the same.
     *
     * A scan walks a slice's media before its companions, so a companion finds the item its
     * video created in the same walk. One indexed by an earlier scan than its media, as a
     * subtitle whose own watch scan ran first is, finds nothing and joins the title's item, and
     * {@see \App\Library\Scanner\CompanionItemReclaimer} moves it once the media's scan ran.
     * A failed read is logged and finds nothing.
     *
     * @param list<int> $entryNumbers
     */
    private function findEntryItemForCompanion(int $titleId, int $volumeNumber, array $entryNumbers, int $partNumber): ?int
    {
        $volume = $this->mediaIdentityRepository->findMediaVolume($titleId, $volumeNumber);
        if ($volume->isFailure()) {
            $this->logger->warning('Read no volume for a companion of title ' . $titleId . ': ' . $volume->getMessage(), LogCategory::forClass(self::class));
            return null;
        }
        $volumeId = $volume->getValue();
        if ($volumeId === null) {
            return null;
        }

        $entryIds = [];
        foreach ($entryNumbers as $entryNumber) {
            $entry = $this->mediaIdentityRepository->findMediaEntry($volumeId, $entryNumber);
            if ($entry->isFailure()) {
                $this->logger->warning('Read no entry for a companion of title ' . $titleId . ': ' . $entry->getMessage(), LogCategory::forClass(self::class));
                return null;
            }
            $entryId = $entry->getValue();
            if ($entryId === null) {
                return null;
            }
            $entryIds[] = $entryId;
        }

        $item = $this->mediaIdentityRepository->findExactItemForEntries($titleId, $entryIds, $partNumber);
        if ($item->isFailure()) {
            $this->logger->warning('Read no item for a companion of title ' . $titleId . ': ' . $item->getMessage(), LogCategory::forClass(self::class));
            return null;
        }

        return $item->getValue();
    }

    /**
     * The line of the video a companion of a series or a film belongs to by its name, or null where no
     * one such video is found, so the caller goes by the numbers in its name. Each copy of an episode
     * has a line of its own, so a subtitle named for the 720p copy rides that copy's line even where
     * the numbers in its name say only the episode, and it follows a video that Sonarr has on other
     * episodes than its name numbers, or whose name holds no number, as a file named by its air date.
     *
     * The video is the one of the same folder, or of the folder above a `Subs` folder, whose name without its extension starts the companion's
     * name, the longest such name, in any letter case where the folder ignores case, as {@see FolderCase} asks it. A companion that numbers its episode and starts with no video's whole
     * name, as `Show.S01E02.en.srt` beside `Show.S01E02.720p.mkv`, belongs to the videos of its folder
     * that start with the same words and number the same episode, when they are all on one item.
     *
     * @param list<int> $entryNumbers
     */
    private function itemOfItsPlacedVideo(int $titleId, string $filePath, ?MediaKind $mediaKind, ?int $volumeNumber, array $entryNumbers): ?int
    {
        if ($filePath === '' || ($mediaKind !== MediaKind::Series && $mediaKind !== MediaKind::Movie)) {
            return null;
        }
        $path = PathNormalizer::normalize($filePath);
        $folder = dirname($path);
        $folder = (strtolower(basename($folder)) === SidecarFiles::SUBS ? dirname($folder) : $folder) . '/';
        $name = basename($path);
        $starts = self::startsOf($name);
        $numbered = $volumeNumber !== null && $entryNumbers !== [];
        $numbers = function (string $start) use ($folder, $mediaKind): array {
            $read = $this->mediaKindEntryParsers->parse($mediaKind, $folder . $start . '.mkv', true);

            return [$read->volumeNumber, $read->entryNumbers];
        };
        $words = $numbered ? array_find($starts, static fn(string $start): bool => $numbers($start) === [$volumeNumber, $entryNumbers]) : null;
        if ($starts === [] || ($numbered && $words === null)) {
            return null;
        }
        // A folder that ignores letter case finds the video by its name in any letters, as the tasks
        // that take a companion along do, so its videos are read whole and compared by their keys.
        $ignoresCase = FolderCase::ignoresCase(dirname($path), [$name]);
        $key = static fn(string $name): string => FolderCase::key($name, $ignoresCase);
        $startKeys = array_map($key, $starts);
        $onEpisodes = $mediaKind === MediaKind::Series;
        $videos = $ignoresCase
            ? $this->mediaIdentityRepository->findLiveVideosNamed($titleId, $folder, [], '', $onEpisodes)
            : $this->mediaIdentityRepository->findLiveVideosNamed($titleId, $folder, $words === null ? $starts : [], $words, $onEpisodes);
        if ($videos->isFailure()) {
            $this->logger->warning('Read no video for the companion ' . LogText::path($filePath) . ': ' . $videos->getMessage(), LogCategory::forClass(self::class));

            return null;
        }
        $items = [];
        foreach ($videos->getValue() as $video) {
            $stem = SidecarFiles::stem(basename($video['file_path']));
            $stemKey = $key($stem);
            $named = $words === null ? in_array($stemKey, $startKeys, true) : str_starts_with($stemKey, $key($words));
            if ($named && (!$numbered || $numbers($stem) === [$volumeNumber, $entryNumbers])) {
                $items[in_array($stemKey, $startKeys, true) ? strlen($stem) : 0][$video['media_item_id']] = true;
            }
        }
        krsort($items);
        $of = array_keys(array_first($items) ?? []);
        if (count($of) !== 1) {
            return null;
        }

        return $of[0];
    }

    /**
     * The starts of a file name that a video's name without its extension can be, the shortest first:
     * the name up to each character that may follow it in a companion's name.
     *
     * @return list<string>
     */
    private static function startsOf(string $name): array
    {
        $starts = [];
        for ($at = 1, $length = strlen($name); $at < $length; $at++) {
            if (in_array($name[$at], SidecarFiles::SEPARATORS, true)) {
                $starts[] = substr($name, 0, $at);
            }
        }

        return $starts;
    }

    /**
     * The episode, track or film extra a companion file at $filePath names, found and never
     * created, or null when the file carries media or its item does not exist.
     *
     * It reads the volume and the entries from the name and the part from the folder's stack as
     * the scan does, so a `pt2` subtitle finds the `pt2` episode and never part 1's. Every lookup is find-only, so a
     * caller can move a file with it and can never mint an item.
     * {@see \App\Library\Scanner\CompanionItemReclaimer} is the caller.
     */
    public function findItemForCompanion(int $titleId, string $filePath, string $titlePath): ?int
    {
        $extension = pathinfo($filePath, PATHINFO_EXTENSION);
        if ($titleId < 1 || $this->carriesMedia($extension)) {
            return null;
        }
        [$mediaKind, $volumeNumber, $entryNumbers] = $this->parseFileEntries($filePath);
        $grain = $mediaKind?->grain();
        if ($grain === MediaKindGrain::Title) {
            return $titlePath === '' ? null : $this->findExtraItemForCompanion($titleId, $filePath, $titlePath);
        }
        if ($mediaKind === null || $grain !== MediaKindGrain::VolumeAndEntry) {
            return null;
        }
        if ($volumeNumber === null || $entryNumbers === []) {
            return $this->itemOfItsPlacedVideo($titleId, $filePath, $mediaKind, null, []);
        }

        return $this->itemOfItsPlacedVideo($titleId, $filePath, $mediaKind, $volumeNumber, $entryNumbers) ?? $this->findEntryItemForCompanion(
            $titleId,
            $volumeNumber,
            $entryNumbers,
            $this->entryPartStacks->companionPartFor($titleId, $mediaKind, $filePath),
        );
    }

    /**
     * The kind of the file's library, and the volume and entry numbers its name carries.
     *
     * @return array{0: ?MediaKind, 1: ?int, 2: list<int>} [kind, volume, entries]
     */
    public function parseFileEntries(string $filePath): array
    {
        $mediaKind = $this->mediaTypeClassifier->getMediaKind($filePath);
        $entries = $this->mediaKindEntryParsers->parse($mediaKind, $filePath);

        return [$mediaKind, $entries->volumeNumber, $entries->entryNumbers];
    }
}
