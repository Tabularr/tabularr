<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Config\Cli\RunEnvironment;
use App\Config\Model\MediaKind;
use App\Config\Model\MediaKindGrain;
use App\Core\Files\FileTypeService;
use App\Core\Files\FolderCase;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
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
 * {@see resolveItemIdForEntries()} gives each file a line of versions of its own, by the kind's
 * {@see MediaKind::grain()}.
 *
 * | Case | Line it resolves to |
 * |---|---|
 * | A film's extra, primary media whose path {@see FilmFileRoleParser} reads as one | A line of the extra for its title and key, the extra found or created. |
 * | Any other video of a kind measured at the title, a movie | A line of the film for the part {@see FilmPartStacks} reads from its folder. |
 * | A video of a volume and entry kind with a resolvable volume and entry set | A line of the exact ordered entry set for the part {@see EntryPartStacks} reads from its folder. |
 * | A video that landed nowhere above, such as an unparsable episode or any track before its tags are read | A line that links nothing, refined later by tags, by Sonarr, or by Plex. A file replaced under the same name continues the line of the row it replaces. |
 * | A side file whose name belongs to one live video of its folder | A line of its own that names the video's line, and so holds what the video's line holds. |
 * | A side file that names no one video | A line of its own linked to the episodes, the track, or the film extra its name gives where they exist, found and never created, or to nothing below the title. |
 *
 * A music file arrives with no entries, because {@see MediaKindEntryParsers} reads none from a
 * music name, and {@see MusicTagIdentityRefiner} links its item from the file's tags.
 *
 * A side file, a cover, a subtitle, a cue sheet or an NFO file, carries no media of its own, so it
 * never makes an episode, a track, or an extra, and a cover in an album folder holds the album as a
 * whole rather than turning an artwork-only folder into a trackless album.
 *
 * A side file may find an episode or a track and may never create one. The volume and the
 * entry lookups on its branch are find-only, so a half-finished download named
 * `Show - S01E11 - Name.mkv.part` no longer mints episode 11 for a show that has ten, and a
 * stray `.srt` no longer mints the episode it names. Identity is durable under
 * docs/MEDIA_IDENTITY.md, so a fabricated episode outlived both the download and the scan that
 * made it.
 *
 * A video never shares a line with another video, because each line is one physical file. What
 * each file is comes from the one policy in
 * {@see \App\Core\Files\FileTypeService::isPrimaryMediaExtension()}.
 *
 * Each branch stamps `media_items.kind` with what the file is, a video or audio file, a side
 * file, or a film's extra. See {@see MediaItemKind}.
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
     * The folder of the title $mediaItemId belongs to, or an empty text when the item is unknown.
     *
     * @return Result<string>
     */
    public function titlePathOfItem(int $mediaItemId): Result
    {
        $titleId = $this->titleIdOfItem($mediaItemId);
        $title = $titleId->isFailure() || $titleId->getValue() < 1 ? $titleId : $this->mediaIdentityRepository->findTitleById($titleId->getValue());

        return $title->isFailure() ? Result::databaseFailure($title->getMessage()) : Result::successWithString(is_array($title->getValue()) ? RowCast::string($title->getValue()['title_path'] ?? null) : '');
    }

    /**
     * @param list<int> $entryNumbers
     * @param list<int> $absoluteNumbers
     * @param string $fileExtension The file's own extension, which decides whether it carries
     *        media or accompanies it as a side file. An empty extension is treated as primary,
     *        which is the conservative choice, because an unknown file keeping its own identity is
     *        recoverable and merging is not.
     * @param string $filePath The file's path and its title's, which a movie's extras and a
     *        split file's part are read from. A caller that has neither passes empty strings,
     *        and the file then lands on part 1, a movie file on the title item.
     * @param int|null $ownFileId The `media_files` row this file had before, where a rename, a move, or
     *        a relink is known, or the row of the file it replaced at the same path. The file goes on with
     *        that row's line, which {@see MediaIdentityRepository::lineOf()} takes along to its place.
     * @param bool $startsLine Whether a video starts a line of its own whatever lines its episodes
     *        have, as each part a split cuts from a file does.
     * @return int The line, or 0 where it was not found or made, which is logged.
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
        ?int $ownFileId = null,
        bool $startsLine = false,
    ): int {
        if ($titleId < 1) {
            return 0;
        }
        $place = $this->carriesMedia($fileExtension)
            ? $this->mediaPlace($titleId, $mediaKind, $volumeNumber, $entryNumbers, $now, $fileExtension, $absoluteNumbers, $filePath, $titlePath)
            : $this->sideFilePlace($titleId, $this->sideFileTarget($titleId, $mediaKind, $volumeNumber, $entryNumbers, $absoluteNumbers, $filePath, $titlePath, $fileExtension, $now));
        $line = $this->mediaIdentityRepository->lineOf($place, $now, $ownFileId, $startsLine);
        if ($line->isFailure()) {
            $this->logger->error($line->getMessage(), LogCategory::forClass(self::class));

            return 0;
        }

        return $line->getValue();
    }

    /**
     * The place a video or audio file's path gives it, with the volume and the episodes that are
     * missing created. A name in absolute numbers alone creates no episode, because it says no season:
     * only Sonarr's episodes carry an absolute number before a file joins them, and
     * {@see AbsoluteEpisodeLinks} joins the files a scan found before Sonarr gave the numbers. A file
     * whose name or episodes could not be read has a place that names only its title, so two such files
     * never merge into one identity.
     *
     * @param list<int> $entryNumbers
     * @param list<int> $absoluteNumbers
     */
    private function mediaPlace(int $titleId, ?MediaKind $mediaKind, ?int $volumeNumber, array $entryNumbers, string $now, string $fileExtension, array $absoluteNumbers, string $filePath, string $titlePath): FilePlace
    {
        $grain = $mediaKind?->grain();
        if ($grain === MediaKindGrain::Title) {
            // A file with no extension never mints an extra.
            if ($filePath !== '' && $fileExtension !== '' && $this->filmFileRoleParser->parse($filePath, $titlePath)->isExtra()) {
                return FilePlace::extra($titleId, $this->filmFileRoleParser->extraKey($filePath, $titlePath));
            }

            return FilePlace::film($titleId, $filePath === '' ? 1 : $this->filmPartStacks->partFor($titleId, $filePath, $titlePath, $fileExtension, $now));
        }
        if ($mediaKind === null || $grain !== MediaKindGrain::VolumeAndEntry) {
            return FilePlace::unidentified($titleId);
        }
        $numbered = $volumeNumber !== null && $entryNumbers !== [];
        $entryIds = $numbered ? $this->findOrCreateEntries($titleId, $volumeNumber, $entryNumbers, $absoluteNumbers, $now) : [];
        if (!$numbered && $volumeNumber === null && $entryNumbers === []) {
            // A name in four digits joins only an episode Sonarr gave that absolute number, see AbsoluteEpisodeName::longOf().
            $absolute = $absoluteNumbers === [] && $filePath !== '' ? AbsoluteEpisodeName::longOf($filePath) : $absoluteNumbers;
            $found = $absolute === [] ? Result::successWithArray([], '', LogLevel::Debug) : $this->mediaIdentityRepository->findEntriesByAbsoluteNumbers($titleId, $absolute);
            if ($found->isFailure()) {
                $this->logger->warning('Read no episode by its absolute number for ' . LogText::path($filePath) . ': ' . $found->getMessage(), LogCategory::forClass(self::class));
            } else {
                $entryIds = $found->getValue();
            }
        }
        if (!$numbered && $entryIds === []) {
            return FilePlace::unidentified($titleId);
        }
        $part = $filePath === '' ? 1 : $this->entryPartStacks->partFor($titleId, $mediaKind, $filePath, $fileExtension, $now);
        if ($entryIds === []) {
            $this->logger->debug('Could not resolve an entry for a series file, so it gets a line that links nothing (title id=' . $titleId . ')', LogCategory::forClass(self::class));

            return FilePlace::unidentified($titleId, $part);
        }

        return FilePlace::entries($titleId, $entryIds, $part);
    }

    /** @param array{video: ?int, entries: list<int>, extra: ?int, part: int} $target */
    private function sideFilePlace(int $titleId, array $target): FilePlace
    {
        return $target['video'] !== null
            ? FilePlace::besideVideo($titleId, $target['video'])
            : FilePlace::sideFile($titleId, $target['entries'], $target['part'], $target['extra']);
    }

    /**
     * Where a side file goes, found and never created: the line of the video its name belongs to, or,
     * where its name belongs to no one video, the episodes or the film extra its name gives where
     * they exist, with the part its folder's stack gives, or else the title as a whole. A side file
     * of a video that no episode holds yet goes with that video too, as a subtitle of a video named by
     * its air date does, so it follows the video when Sonarr's read puts the video on its episode.
     *
     * @param list<int> $entryNumbers
     * @param list<int> $absoluteNumbers
     * @return array{video: ?int, entries: list<int>, extra: ?int, part: int}
     */
    private function sideFileTarget(int $titleId, ?MediaKind $mediaKind, ?int $volumeNumber, array $entryNumbers, array $absoluteNumbers, string $filePath, string $titlePath, string $fileExtension, string $now): array
    {
        $alone = ['video' => null, 'entries' => [], 'extra' => null, 'part' => 1];
        if ($filePath === '') {
            return $alone;
        }
        $grain = $mediaKind?->grain();
        $numbered = $grain === MediaKindGrain::VolumeAndEntry && $volumeNumber !== null && $entryNumbers !== [];
        $video = $this->itemOfItsPlacedVideo($titleId, $filePath, $mediaKind, $numbered ? $volumeNumber : null, $numbered ? $entryNumbers : []);
        if ($video !== null) {
            return ['video' => $video] + $alone;
        }
        if ($grain === MediaKindGrain::Title) {
            $extra = $this->findExtraOfCompanion($titleId, $filePath, $titlePath);

            return $extra !== null
                ? ['extra' => $extra] + $alone
                : ['part' => $this->filmPartStacks->partFor($titleId, $filePath, $titlePath, $fileExtension, $now)] + $alone;
        }
        if ($mediaKind === null || $grain !== MediaKindGrain::VolumeAndEntry) {
            return $alone;
        }
        if ($numbered) {
            $part = $this->entryPartStacks->companionPartFor($titleId, $mediaKind, $filePath);
            $entries = $this->findEntriesForCompanion($titleId, $volumeNumber, $entryNumbers);

            return $entries === [] ? $alone : ['entries' => $entries, 'part' => $part] + $alone;
        }
        if ($absoluteNumbers === []) {
            $absoluteNumbers = AbsoluteEpisodeName::longOf($filePath);
        }
        if ($absoluteNumbers !== []) {
            $entries = $this->mediaIdentityRepository->findEntriesByAbsoluteNumbers($titleId, $absoluteNumbers);
            if ($entries->isFailure()) {
                $this->logger->warning('Read no episode by its absolute number for ' . LogText::path($filePath) . ': ' . $entries->getMessage(), LogCategory::forClass(self::class));
            } elseif ($entries->getValue() !== []) {
                return ['entries' => $entries->getValue(), 'part' => $this->entryPartStacks->companionPartFor($titleId, $mediaKind, $filePath)] + $alone;
            }
        }

        return $alone;
    }

    /** The extra whose key a film's side file's key equals or extends, found and never created. */
    private function findExtraOfCompanion(int $titleId, string $filePath, string $titlePath): ?int
    {
        $found = $this->mediaIdentityRepository->findExtraForCompanion($titleId, $this->filmFileRoleParser->extraKey($filePath, $titlePath));
        if ($found->isFailure()) {
            $this->logger->warning('Read no extra for the side file ' . LogText::path($filePath) . ': ' . $found->getMessage(), LogCategory::forClass(self::class));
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
     * Whether a rename inside a title takes a file of line $mediaItemId to another place: the episodes
     * {@see takesOtherEpisodes()} says, and the part or the extra the new name of a film's video gives.
     * A side file stays with its video, which can be renamed after it, and a song stays on its track,
     * which its tags say.
     *
     * @return Result<bool>
     */
    public function takesAnotherPlace(int $mediaItemId, string $oldPath, string $newPath): Result
    {
        return $this->mediaTypeClassifier->getMediaKind($newPath) === MediaKind::Movie
            ? Result::successWithBool($this->carriesMedia(pathinfo($newPath, PATHINFO_EXTENSION)), '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))
            : $this->takesOtherEpisodes($mediaItemId, $oldPath, $newPath);
    }

    /**
     * The episodes or tracks line $mediaItemId holds, in order.
     *
     * @return Result<list<int>>
     */
    public function entriesOfItem(int $mediaItemId): Result
    {
        return $this->mediaIdentityRepository->findEntryIdsForItem($mediaItemId);
    }

    /** @return Result<int> As {@see MediaIdentityRepository::giveBackLine()} says. */
    public function giveBackLine(int $lineId, int $ownFileId, string $now): Result
    {
        return $this->mediaIdentityRepository->giveBackLine($lineId, $ownFileId, $now);
    }

    /**
     * The season and the episodes Sonarr or a person put the video of an item on, where the name of the
     * file gives others, or null where it gives these too or the item links none. A scan that finds the
     * file under another title, though neither its name nor its bytes changed, keeps it on them.
     *
     * @return Result<array{season: int, episodes: non-empty-list<int>}|null>
     */
    public function placedNumbers(int $mediaItemId, string $filePath): Result
    {
        $none = Result::success('', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        $kind = $this->mediaTypeClassifier->getMediaKind($filePath);
        if ($mediaItemId < 1 || $kind !== MediaKind::Series || !FileTypeService::isPrimaryMediaExtension(pathinfo($filePath, PATHINFO_EXTENSION))) {
            return $none;
        }
        $held = $this->mediaIdentityRepository->findEntryIdsForItem($mediaItemId);
        if ($held->isFailure()) {
            return Result::databaseFailure($held->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $numbers = $this->mediaIdentityRepository->findSeasonEpisodeByEntryIds($held->getValue());
        $seasons = array_values(array_unique(array_column($numbers, 'season')));
        if ($held->getValue() === [] || count($numbers) !== count($held->getValue()) || count($seasons) !== 1) {
            return $none;
        }
        $episodes = array_map(static fn(int $entryId): int => $numbers[$entryId]['episode'], $held->getValue());
        $named = $this->mediaKindEntryParsers->parse($kind, $filePath, true);

        return $named->volumeNumber === $seasons[0] && $named->entryNumbers === $episodes
            ? $none
            : Result::successWithArray(['season' => $seasons[0], 'episodes' => $episodes], '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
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
     * Takes the line `$mediaItemId` of file `$mediaFileId` along to the episodes the file's new name
     * holds, so the file's history stays one timeline. An episode nothing points at any more stays.
     *
     * It runs inside a {@see \App\Library\Files\MediaWriteTransaction}.
     *
     * @return Result<list<int>> The line's entries now, in order.
     */
    public function renumberFile(int $mediaFileId, int $mediaItemId, string $filePath, string $now): Result
    {
        $read = $this->mediaIdentityRepository->findMediaItemById($mediaItemId);
        if ($read->isFailure()) {
            return $read;
        }
        $titleId = RowCast::int($read->getValue()['media_title_id'] ?? null);
        $kind = $this->mediaTypeClassifier->getMediaKind($filePath);
        $named = $this->mediaKindEntryParsers->parse($kind, $filePath);
        $numbered = $named->volumeNumber !== null && $named->entryNumbers !== [];
        if ($titleId < 1 || $kind?->grain() !== MediaKindGrain::VolumeAndEntry || (!$numbered && $named->absoluteNumbers === [])) {
            return Result::invalidArgumentFailure('The new name holds no episode of a title in the library.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        if ($numbered) {
            $entryIds = $this->findOrCreateEntries($titleId, $named->volumeNumber, $named->entryNumbers, $named->absoluteNumbers, $now);
        } else {
            $byAbsolute = $this->mediaIdentityRepository->findEntriesByAbsoluteNumbers($titleId, $named->absoluteNumbers);
            if ($byAbsolute->isFailure()) {
                return $byAbsolute;
            }
            $entryIds = $byAbsolute->getValue();
        }
        if ($entryIds === []) {
            return Result::databaseFailure('The episodes of the new name could not be stored.')->withCategory(LogCategory::forClass(self::class));
        }
        $line = $this->mediaIdentityRepository->lineOf(FilePlace::entries($titleId, $entryIds, max(1, RowCast::int($read->getValue()['part_number'] ?? 1))), $now, $mediaFileId);

        return $line->isFailure() ? Result::databaseFailure($line->getMessage()) : Result::successWithArray($entryIds, 'The file is on the episodes of its new name.', LogLevel::Debug);
    }

    /**
     * The entries of these numbers in the title of an item, found or created as a rename creates them,
     * for a file whose media manager moved it to other episodes while its name kept the old numbers.
     *
     * @param non-empty-list<int> $entryNumbers
     * @param list<int> $absoluteNumbers The absolute number of each, given to an entry that has none, or none.
     * @return Result<non-empty-list<int>>
     */
    public function entriesNumbered(int $mediaItemId, int $volumeNumber, array $entryNumbers, string $now, array $absoluteNumbers = []): Result
    {
        $titleRead = $this->titleIdOfItem($mediaItemId);
        if ($titleRead->isFailure()) {
            return $titleRead;
        }
        $entryIds = $titleRead->getValue() < 1 ? [] : $this->findOrCreateEntries($titleRead->getValue(), $volumeNumber, $entryNumbers, $absoluteNumbers, $now);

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
     * The episodes or tracks a side file's name numbers, in its order, or none when the volume or one
     * of them does not exist.
     *
     * A side file may link an episode or a track and may never make one, so every lookup here is
     * find-only, because an episode is durable under docs/MEDIA_IDENTITY.md and a
     * `Show - S01E11 - Name.mkv.part` beside a ten-episode show would outlive the download it is half
     * of. A side file indexed by an earlier scan than its video, as a subtitle whose own watch scan
     * ran first is, names no video then, and {@see \App\Library\Scanner\CompanionItemReclaimer}
     * names the video once the video's scan ran. A failed read is logged and finds nothing.
     *
     * @param list<int> $entryNumbers
     * @return list<int>
     */
    private function findEntriesForCompanion(int $titleId, int $volumeNumber, array $entryNumbers): array
    {
        $volume = $this->mediaIdentityRepository->findMediaVolume($titleId, $volumeNumber);
        if ($volume->isFailure()) {
            $this->logger->warning('Read no volume for a companion of title ' . $titleId . ': ' . $volume->getMessage(), LogCategory::forClass(self::class));
            return [];
        }
        $volumeId = $volume->getValue();
        if ($volumeId === null) {
            return [];
        }

        $entryIds = [];
        foreach ($entryNumbers as $entryNumber) {
            $entry = $this->mediaIdentityRepository->findMediaEntry($volumeId, $entryNumber);
            if ($entry->isFailure()) {
                $this->logger->warning('Read no entry for a companion of title ' . $titleId . ': ' . $entry->getMessage(), LogCategory::forClass(self::class));
                return [];
            }
            $entryId = $entry->getValue();
            if ($entryId === null) {
                return [];
            }
            $entryIds[] = $entryId;
        }

        return $entryIds;
    }

    /**
     * The line of the video a companion of a series, a film, or a file of a path with no kind, as a work
     * folder's, belongs to by its name, or of the song a
     * lyrics file of an album belongs to by its name, or null where no one such video or song is
     * found, so the caller goes by the numbers in its name. A lyrics file is matched by its name alone,
     * because a song's file name and its tags number the track in many ways. Each copy of an episode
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
        $lyrics = $mediaKind === MediaKind::Music
            && FileTypeService::getCategory(pathinfo($filePath, PATHINFO_EXTENSION)) === FileTypeService::CATEGORY_SUBTITLE;
        // A path with no kind, as a work folder or an Other path, pairs a side file with its video by
        // its name alone, because no number in a name means an episode there.
        if ($filePath === '' || ($mediaKind === MediaKind::Music && !$lyrics)) {
            return null;
        }
        if ($lyrics) {
            $volumeNumber = null;
            $entryNumbers = [];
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
        $videos = $ignoresCase
            ? $this->mediaIdentityRepository->findLiveVideosNamed($titleId, $folder, [], '', $lyrics)
            : $this->mediaIdentityRepository->findLiveVideosNamed($titleId, $folder, $words === null ? $starts : [], $words, $lyrics);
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
     * Names in the line `$lineId` of the side file `$fileId` at `$filePath`, which names no video yet, the line
     * of the video its name belongs to, or links it to the episodes, the track, or the film extra its
     * name gives, all found and never created, and returns the line that holds the file after, or null
     * where its name still belongs to nothing it does not hold.
     *
     * It reads the volume and the entries from the name and the part from the folder's stack as the
     * scan does, so a `pt2` subtitle finds the `pt2` episode and never part 1's.
     * {@see \App\Library\Scanner\CompanionItemReclaimer} is the caller.
     *
     * @return Result<int|null>
     */
    public function placeSideFile(int $titleId, int $fileId, int $lineId, string $filePath, string $titlePath, string $now): Result
    {
        $extension = pathinfo($filePath, PATHINFO_EXTENSION);
        if ($titleId < 1 || $this->carriesMedia($extension)) {
            return Result::successWithNullableInt(null);
        }
        [$mediaKind, $volumeNumber, $entryNumbers] = $this->parseFileEntries($filePath);
        $target = $this->sideFileTarget($titleId, $mediaKind, $volumeNumber, $entryNumbers, [], $filePath, $titlePath, $extension, $now);
        if ($target['video'] === null) {
            $held = $this->mediaIdentityRepository->sideFileLineHolds($lineId, $target['entries'], $target['extra'], $target['part']);
            if ($held->isFailure() || $held->getValue()) {
                return $held->isFailure() ? $held : Result::successWithNullableInt(null);
            }
        }

        $line = $this->mediaIdentityRepository->lineOf($this->sideFilePlace($titleId, $target), $now, $fileId);

        return $line->isFailure() ? Result::databaseFailure($line->getMessage()) : Result::successWithNullableInt($line->getValue());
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
