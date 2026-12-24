<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

use App\Config\Config;
use App\Core\Files\FileTypeService;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SubtitleLanguageFromName;
use App\Library\Rename\SidecarFiles;
use App\Library\Scanner\EdgeHashProcessor;
use App\MediaProcessing\Subtitles\Inventory\VobSubLanguages;

/**
 * The one service every source calls to add a subtitle to the New Subtitles page, mark it as
 * checked, carry its check to a new file, or put it back on the list.
 *
 * The page is where a person checks the subtitles that arrive from outside Tabularr, as the New
 * Subtitles settings say. Nothing Tabularr's own work writes or changes joins it, and a subtitle
 * the page holds keeps its state through that work, so {@see subtitleRewritten()},
 * {@see subtitleMadeFrom()}, {@see videoRewritten()}, {@see trackRewritten()}, and
 * {@see subtitleFollowed()} move a row and never add one for a subtitle the page did not hold.
 *
 * A check belongs to a subtitle's exact content and the video it was checked on, because being
 * in sync belongs to the pair, so `media_subtitle_checks` keys it by the hash of the subtitle's
 * whole content and the edge hash and size of the video. A rename or a move of either file keeps
 * both, so the check holds without anyone carrying it. A subtitle file's video is the live video
 * of the media item the subtitle belongs to, as docs/MEDIA_IDENTITY.md describes. A row of
 * `media_new_subtitles` follows its subtitle file to each new `media_files` row, so the page
 * keeps one row per subtitle.
 *
 * Every method reads the files it hashes before it writes, and writes in one transaction, or in a
 * savepoint of the caller's transaction. See docs/SUBTITLE_MANAGER.md "Subtitle checks".
 */
class SubtitleChecks
{
    /** List New Subtitles, on the Scanning settings page, which is on by default. */
    public const string ENABLED_SETTING = 'new_subtitles.enabled';

    /**
     * The switch List Embedded Subtitles, off by default, which lists the subtitle tracks inside
     * videos as well as the subtitle files.
     */
    public const string LIST_EMBEDDED_SETTING = 'new_subtitles.list_embedded';

    /** Languages to List, on the Scanning settings page: two-letter codes joined by commas, English by default. */
    public const string LANGUAGES_SETTING = 'new_subtitles.languages';

    /** List Subtitles with No Language, on the Scanning settings page, which is on by default. */
    public const string LIST_NO_LANGUAGE_SETTING = 'new_subtitles.list_no_language';

    /** How many subtitle files of a library List Existing Subtitles reads at a time. */
    private const int LIBRARY_CHUNK = 2000;

    /**
     * How many rows a task's Mark as Checked marks in one transaction, about a tenth of a second
     * and two megabytes of rows on the large copy measured on 2026-11-29.
     */
    public const int MARK_CHUNK = 1000;

    /**
     * What a row listed from a whole library keeps in place of its content hash until a mark
     * reads the content: this prefix, then the file's edge hash in hex, a colon, and its size.
     */
    public const string EDGE_KEY_PREFIX = 'edge:';

    /** The subtitle extensions that are lyrics of a song rather than subtitles of a video. */
    private const array LYRICS_EXTENSIONS = ['lrc'];

    public function __construct(
        private readonly SubtitleCheckRepository $repository,
        private readonly SubtitleContentHash $contentHash,
        private readonly EdgeHashProcessor $edgeHashes,
        private readonly Config $config,
        private readonly ResultHandler $resultHandler,
        private readonly SubtitleLanguageFromName $languageFromName,
        private readonly LanguageUtils $languages,
        private readonly VobSubLanguages $vobSubLanguages,
    ) {}

    /**
     * The extensions of the subtitle files the page lists, which leaves out lyrics.
     *
     * @return list<string>
     */
    public static function subtitleExtensions(): array
    {
        return array_values(array_diff(FileTypeService::extensionsIn(FileTypeService::CATEGORY_SUBTITLE), self::LYRICS_EXTENSIONS));
    }

    /**
     * Whether a subtitle track that arrives inside a video is listed, which List Embedded
     * Subtitles decides. While it is off, such a track counts as checked and gets no row. See
     * {@see EmbeddedTrackChecks}.
     */
    public function listsEmbedded(): bool
    {
        return $this->config->settingBool(self::LIST_EMBEDDED_SETTING);
    }

    /** Whether new subtitles are listed, which the List New Subtitles setting decides. */
    public function isListing(): bool
    {
        return $this->config->settingBool(self::ENABLED_SETTING);
    }

    /**
     * Whether Tabularr holds a live video on the media item of this subtitle file. It holds none
     * while no scan has registered the video, as when a subtitle manager reports a subtitle a
     * moment after a media manager imported its video, and the subtitle then sits on the item of
     * its title rather than of its episode.
     *
     * @return Result<bool>
     */
    public function holdsVideoOf(int $subtitleFileId): Result
    {
        $file = $this->subtitleFile($subtitleFileId);
        if ($file->isFailure()) {
            return $file;
        }
        $subtitle = $file->getValue();
        if ($subtitle === null || $subtitle->mediaItemId === null) {
            return Result::successWithBool(false, 'The file is no live subtitle of a media item.', LogLevel::Debug)->withCategory(self::category());
        }
        $videos = $this->repository->liveFilesOfItem($subtitle->mediaItemId, FileTypeService::extensionsIn(FileTypeService::CATEGORY_VIDEO));
        if ($videos->isFailure()) {
            return $videos;
        }

        return Result::successWithBool($videos->getValue() !== [], 'Looked for the video of a subtitle.', LogLevel::Debug)->withCategory(self::category());
    }

    /**
     * The video this subtitle file belongs to, as New Subtitles links them, or null when its media
     * item holds no live video, which a sync against the speech listens to.
     *
     * @return Result<int|null>
     */
    public function videoOfSubtitle(int $subtitleFileId): Result
    {
        $file = $this->subtitleFile($subtitleFileId);
        if ($file->isFailure()) {
            return $file;
        }
        $subtitle = $file->getValue();
        if ($subtitle === null) {
            return Result::successWithNullableInt(null, 'The file is no live subtitle.', LogLevel::Debug);
        }
        $video = $this->videoOf($subtitle);
        if ($video->isFailure()) {
            return $video;
        }

        return Result::successWithNullableInt($video->getValue()?->id, 'Looked for the video of a subtitle.', LogLevel::Debug);
    }

    /** The settings of the New Subtitles section on the Scanning settings page, read now. */
    public function settings(): NewSubtitleSettings
    {
        return new NewSubtitleSettings(
            $this->isListing(),
            $this->languagesToList(),
            $this->config->settingBool(self::LIST_NO_LANGUAGE_SETTING),
            $this->listsEmbedded(),
        );
    }

    /**
     * The codes of Languages to List, uppercase, each known to Tabularr and named once. A value
     * a person cannot have saved, such as an unknown name, is left out rather than refused, so
     * the page keeps working on the languages that remain.
     *
     * @return list<string>
     */
    private function languagesToList(): array
    {
        $codes = [];
        foreach (preg_split('/[\s,]+/', $this->config->settingString(self::LANGUAGES_SETTING)) ?: [] as $raw) {
            $code = $this->languages->normalizeToIso2($raw);
            if ($code !== null && $this->languages->getNameFromIso2($code) !== null && !in_array(strtoupper($code), $codes, true)) {
                $codes[] = strtoupper($code);
            }
        }

        return $codes;
    }

    /** A track's language as MediaInfo normalized it, uppercase, or null when it names none. */
    private static function trackLanguage(?string $language): ?string
    {
        $code = strtoupper(trim((string) $language));

        return $code === '' ? null : $code;
    }

    /**
     * The languages of a subtitle file as {@see SubtitleLanguageList} holds them: those a VobSub file
     * with several names itself, and otherwise the one its file name claims, or null. A VobSub file
     * that cannot be read goes by its file name.
     */
    private function languageOf(CheckedFile $subtitle): ?string
    {
        $held = $this->vobSubLanguages->of($subtitle->path)->log($this->resultHandler, __METHOD__);

        return $held->isSuccess() && $held->getValue() !== [] ? SubtitleLanguageList::of($held->getValue()) : $this->languageOfName(basename($subtitle->path));
    }

    private function languageOfName(string $fileName): ?string
    {
        $code = $this->languageFromName->resolve($fileName);

        return $code === null ? null : strtoupper($code);
    }

    /**
     * The key a row listed from a whole library keeps for this file's content, or null while
     * the file has no edge hash.
     */
    public static function edgeKey(CheckedFile $file): ?string
    {
        return $file->edgeHash === null ? null : self::EDGE_KEY_PREFIX . bin2hex($file->edgeHash) . ':' . $file->size;
    }

    /**
     * Lists every existing subtitle file of one library that the page does not hold yet, as
     * waiting, whatever List New Subtitles says, because a person asked for it. Languages to
     * List and List Subtitles with No Language choose the files and the tracks as they choose a
     * new one, and the subtitle tracks MediaInfo read inside the library's videos are listed
     * only while List Embedded Subtitles is on, with the key {@see EmbeddedTrackChecks} gives a
     * track.
     *
     * The files are read in chunks of {@see LIBRARY_CHUNK}, each added in one transaction, so a
     * library of tens of thousands of subtitles never holds the database for long. A row keeps
     * the file's edge key, and a file whose `media_files` row has no edge hash yet keeps the hash
     * of its content, which is read here, because a key that is empty would be the key of every
     * such file. One that cannot be read is left out and logged, and the next listing asks again.
     *
     * @return Result<ExistingSubtitlesListed>
     */
    public function listLibrary(int $libraryId): Result
    {
        $named = $this->repository->libraryName($libraryId);
        if ($named->isFailure()) {
            return $named;
        }
        if ($named->getValue() === '') {
            return Result::invalidArgumentFailure('The library is gone, so it has no subtitles to list.')->withCategory(self::category());
        }
        $settings = $this->settings();
        $now = DbClock::now();
        $listed = 0;
        $leftOutLanguage = 0;
        $leftOutNoLanguage = 0;
        $after = 0;
        do {
            $read = $this->repository->unlistedSubtitleFiles($libraryId, self::subtitleExtensions(), $after, self::LIBRARY_CHUNK);
            if ($read->isFailure()) {
                return $read;
            }
            $files = $read->getValue();
            $rows = [];
            foreach ($files as $file) {
                $after = $file['id'];
                // The pictures of a VobSub pair are listed by their index.
                if (VobSubPair::indexOf($file['filePath']) !== null) {
                    continue;
                }
                $held = $this->vobSubLanguages->of($file['filePath'])->log($this->resultHandler, __METHOD__);
                if ($held->isFailure()) {
                    continue;
                }
                $language = SubtitleLanguageList::of($held->getValue()) ?? $this->languageOfName($file['fileName']);
                if (!$settings->listsLanguage($language)) {
                    $language === null ? $leftOutNoLanguage++ : $leftOutLanguage++;
                    continue;
                }
                $key = $file['key'];
                if ($key === '') {
                    $hashed = $this->contentHash->ofFile($file['filePath'])->log($this->resultHandler, __METHOD__);
                    if ($hashed->isFailure()) {
                        continue;
                    }
                    $key = $hashed->getValue();
                }
                $rows[] = new NewSubtitleRow($file['mediaItemId'], $file['id'], null, $key, NewSubtitleSource::Library, NewSubtitleReason::New, $now, null, null, $language);
            }
            $added = $this->repository->addNewSubtitles($rows);
            if ($added->isFailure()) {
                return $added;
            }
            $listed += $added->getValue();
        } while (count($files) === self::LIBRARY_CHUNK);

        $listedTracks = 0;
        $leftOutTracks = 0;
        if ($settings->listEmbedded) {
            $videos = FileTypeService::extensionsIn(FileTypeService::CATEGORY_VIDEO);
            $tracks = $this->repository->listLibraryTracks($libraryId, $videos, $now, $settings);
            if ($tracks->isFailure()) {
                return $tracks;
            }
            $listedTracks = $tracks->getValue();
            $unlisted = $this->repository->unlistedTrackLanguages($libraryId, $videos);
            if ($unlisted->isFailure()) {
                return $unlisted;
            }
            [$otherLanguage, $noLanguage] = $unlisted->getValue();
            $leftOutLanguage += $otherLanguage;
            $leftOutNoLanguage += $noLanguage;
        } else {
            $counted = $this->repository->trackCountOfLibrary($libraryId);
            if ($counted->isFailure()) {
                return $counted;
            }
            $leftOutTracks = $counted->getValue();
        }
        $answer = new ExistingSubtitlesListed($named->getValue(), $listed, $listedTracks, $leftOutLanguage, $leftOutNoLanguage, $leftOutTracks);

        return Result::successWithObject($answer, $answer->sentence(), LogLevel::Info)->withCategory(self::category());
    }

    /**
     * Whether a VobSub file listed before New Subtitles named every language of one is still to be
     * read for its languages. A file a run could not read no longer counts, so a drive that stays
     * away starts no run after run.
     *
     * @return Result<bool>
     */
    public function owesLanguages(): Result
    {
        $owed = $this->repository->rowsOwingLanguages(0, 1);

        return $owed->isFailure() ? $owed : Result::successWithBool($owed->getValue() !== [], 'Asked whether a VobSub subtitle waits for its languages.', LogLevel::Debug);
    }

    /**
     * Reads the languages of the VobSub files {@see owesLanguages()} asks about, and of those an
     * earlier call could not read. A file that cannot be read, as on a drive that is away, keeps the
     * language of its name and is asked for again by the next call.
     *
     * @param callable(): bool $goesOn whether to read the next file
     * @return Result<array{read: list<int>, unread: int}> the ids of the rows whose file was read, and how many files could not be
     */
    public function readOwedLanguages(callable $goesOn): Result
    {
        $read = [];
        $unread = 0;
        $after = 0;
        do {
            $page = $this->repository->rowsOwingLanguages($after, self::MARK_CHUNK, alsoUnread: true);
            if ($page->isFailure()) {
                return $page;
            }
            foreach ($page->getValue() as $row) {
                if (!$goesOn()) {
                    return Result::successWithArray(['read' => $read, 'unread' => $unread], 'Stopped reading the languages of VobSub subtitles.', LogLevel::Debug);
                }
                $after = $row['id'];
                $held = $this->vobSubLanguages->of($row['filePath'])->withLogLevel(LogLevel::Debug)->log($this->resultHandler, __METHOD__);
                if ($held->isFailure()) {
                    $unread++;
                    $this->repository->keepLanguagesUnread($row['id'])->log($this->resultHandler, __METHOD__);
                    continue;
                }
                $saved = $this->repository->saveOwedLanguages($row['id'], SubtitleLanguageList::of($held->getValue()));
                if ($saved->isFailure()) {
                    return $saved;
                }
                $read[] = $row['id'];
            }
        } while (count($page->getValue()) === self::MARK_CHUNK);

        return Result::successWithArray(['read' => $read, 'unread' => $unread], sprintf('Read the languages of %s, and %d could not be read.', CountFormatter::withNoun(count($read), 'VobSub subtitle', 'VobSub subtitles'), $unread), LogLevel::Debug);
    }

    /**
     * Reports a subtitle file that reached Tabularr from outside, by its `media_files` row. A file
     * Tabularr's own work wrote is never reported here.
     *
     * A file the page already holds under an earlier row, renamed, moved, or at its own path with
     * the same content, keeps its row and its check. New content at the path of a subtitle the
     * page holds replaced it from outside Tabularr, so a checked one waits again. A file whose
     * bytes an earlier row of its media item held is an existing subtitle under a new name, which
     * stays off the page, so an existing library starts with the subtitles that arrive from now on.
     * One of them that was checked on this video was on the page, until another file took its row with
     * its name, and is listed as checked again. A file whose bytes the version before it at its
     * own path held too, and whose version the page did not list, stays off the page as well, even
     * when the page still holds an older subtitle that left that path, because the file is one a
     * task of Tabularr's wrote there and only its date changed since.
     * Any other file is a new subtitle, which waits unless its content was already checked on this
     * video.
     *
     * `$earlierFileId` is the `media_files` row a scan or a task says this file was renamed or
     * moved from. The row of that file follows first, whatever media item it names, because a
     * move to another library or another title folder gives the file another media item, where
     * the rows of its new item do not hold it.
     *
     * @return Result<SubtitleArrival>
     */
    public function subtitleArrived(int $mediaFileId, NewSubtitleSource $source, ?int $earlierFileId = null): Result
    {
        if (!$this->isListing()) {
            return self::arrival(SubtitleArrivalKind::Ignored, null, NameMark::fromStars('New subtitles are not listed while *List New Subtitles* is off.'));
        }
        $file = $this->subtitleFile($mediaFileId);
        if ($file->isFailure()) {
            return $file;
        }
        $subtitle = $file->getValue();
        if ($subtitle === null || $subtitle->mediaItemId === null) {
            return self::arrival(SubtitleArrivalKind::Ignored, null, 'The file is no live subtitle of a media item.');
        }
        $index = VobSubPair::indexOf($subtitle->path);
        if ($index !== null) {
            return $this->picturesArrived($subtitle, $index, $source);
        }
        $hashed = $this->contentHash->ofFile($subtitle->path);
        if ($hashed->isFailure()) {
            return $hashed;
        }
        $hash = $hashed->getValue();

        $tracked = $this->repository->newSubtitlesOfItem($subtitle->mediaItemId);
        if ($tracked->isFailure()) {
            return $tracked;
        }
        $earlier = self::earlierRow($tracked->getValue(), $subtitle, $hash);
        if ($earlier !== null && $earlier->mediaFileId !== $subtitle->id && $earlier->subtitleHash !== $hash) {
            $withEdge = $this->withEdgeHash($subtitle);
            if ($withEdge->isFailure()) {
                return $withEdge;
            }
            $previous = $this->repository->previousVersionAtPath($withEdge->getValue());
            if ($previous->isFailure()) {
                return $previous;
            }
            if ($previous->getValue() > 0 && $previous->getValue() !== $earlier->mediaFileId) {
                return self::arrival(SubtitleArrivalKind::Earlier, null, 'The subtitle is one the page never listed, and only its date changed.');
            }
        }
        if ($earlier === null && $earlierFileId !== null && $earlierFileId !== $mediaFileId) {
            $moved = $this->rowOfFile($earlierFileId);
            if ($moved->isFailure()) {
                return $moved;
            }
            $earlier = $moved->getValue();
        }
        if ($earlier !== null) {
            return $this->follow($earlier, $subtitle, $hash, $source);
        }
        if (!$this->settings()->listsLanguage($this->languageOf($subtitle))) {
            return self::arrival(SubtitleArrivalKind::LeftOut, null, NameMark::fromStars('*Languages to List* and *List Subtitles with No Language* leave the subtitle\'s language off the page.'));
        }

        $withEdge = $this->withEdgeHash($subtitle);
        if ($withEdge->isFailure()) {
            return $withEdge;
        }
        $known = $this->repository->hasEarlierVersion($withEdge->getValue());
        if ($known->isFailure()) {
            return $known;
        }
        $checked = $known->getValue() ? $this->checkOnVideoOf($withEdge->getValue(), $hash) : Result::success();
        if ($checked->isFailure()) {
            return $checked;
        }
        if ($known->getValue() && $checked->getValue() === null) {
            return self::arrival(SubtitleArrivalKind::Earlier, null, 'The subtitle is an earlier file under a new name, which the page never listed.');
        }

        return $this->list($subtitle, $hash, $source, NewSubtitleReason::New);
    }

    /**
     * Reports a subtitle file Tabularr moved, or took back into the library, so the row the page
     * holds of it follows it, with its state. `$earlierFileId` is the `media_files` row the file
     * had before, which is not known for a file that came back, whose row is then found by its
     * content. A file the page never listed stays off it, whatever the settings say.
     *
     * @return Result<SubtitleArrival>
     */
    public function subtitleFollowed(int $mediaFileId, ?int $earlierFileId = null): Result
    {
        $file = $this->subtitleFile($mediaFileId);
        if ($file->isFailure()) {
            return $file;
        }
        $subtitle = $file->getValue();
        if ($subtitle === null || $subtitle->mediaItemId === null) {
            return self::arrival(SubtitleArrivalKind::Ignored, null, 'The file is no live subtitle of a media item.');
        }
        $hashed = $this->contentHash->ofFile($subtitle->path);
        if ($hashed->isFailure()) {
            return $hashed;
        }
        $hash = $hashed->getValue();
        $held = $this->rowOfFile($earlierFileId ?? $mediaFileId);
        if ($held->isFailure()) {
            return $held;
        }
        $earlier = $held->getValue();
        if ($earlier === null && $earlierFileId === null) {
            $tracked = $this->repository->newSubtitlesOfItem($subtitle->mediaItemId);
            if ($tracked->isFailure()) {
                return $tracked;
            }
            $found = self::earlierRow($tracked->getValue(), $subtitle, $hash);
            $earlier = $found !== null && in_array($found->subtitleHash, [$hash, self::edgeKey($subtitle)], true) ? $found : null;
        }

        return $earlier === null
            ? self::arrival(SubtitleArrivalKind::Earlier, null, 'The page never listed the subtitle Tabularr moved, so it stays off it.')
            : $this->follow($earlier, $subtitle, $hash, $earlier->source);
    }

    /**
     * Reports the `.sub` of a VobSub pair as its `.idx`, which the page lists for the pair and
     * whose content covers the pictures, so new pictures put a checked index back on the list. A
     * `.sub` whose `.idx` Tabularr does not hold yet waits for the `.idx` to arrive.
     *
     * @return Result<SubtitleArrival>
     */
    private function picturesArrived(CheckedFile $pictures, string $indexPath, NewSubtitleSource $source): Result
    {
        $indexes = $this->repository->liveFilesOfItem((int) $pictures->mediaItemId, ['idx']);
        if ($indexes->isFailure()) {
            return $indexes;
        }
        foreach ($indexes->getValue() as $index) {
            if (PathNormalizer::equalsOnDisk($index->path, $indexPath)) {
                return $this->subtitleArrived($index->id, $source);
            }
        }

        return self::arrival(SubtitleArrivalKind::Ignored, null, 'The file is the pictures of a VobSub pair whose index Tabularr does not hold yet.');
    }

    /**
     * Reports a subtitle track inside a video, by the video's `media_files` row, the track's
     * number, and the key the caller gives the track's content. `$language` is the track's
     * language as MediaInfo normalized it, or null when it names none. A track in a language the
     * settings leave out gets no row, as a subtitle file does.
     *
     * @return Result<SubtitleArrival>
     */
    public function trackArrived(
        int $videoFileId,
        int $trackNumber,
        string $trackHash,
        NewSubtitleSource $source,
        ?string $language = null,
    ): Result {
        if (!$this->isListing()) {
            return self::arrival(SubtitleArrivalKind::Ignored, null, NameMark::fromStars('New subtitles are not listed while *List New Subtitles* is off.'));
        }
        $language = self::trackLanguage($language);
        if (!$this->settings()->listsLanguage($language)) {
            return self::arrival(SubtitleArrivalKind::LeftOut, null, 'The settings leave out the track\'s language.');
        }
        $read = $this->repository->file($videoFileId);
        if ($read->isFailure()) {
            return $read;
        }
        $video = $read->getValue();
        if ($video === null || !$video->live || $video->mediaItemId === null) {
            return self::arrival(SubtitleArrivalKind::Ignored, null, 'The video is no live file of a media item.');
        }
        $itemId = $video->mediaItemId;
        $tracked = $this->repository->newSubtitlesOfItem($itemId);
        if ($tracked->isFailure()) {
            return $tracked;
        }
        foreach ($tracked->getValue() as $row) {
            if ($row->mediaFileId === $video->id && $row->trackNumber === $trackNumber) {
                return self::arrival(SubtitleArrivalKind::Followed, $row->id, 'The page already holds the track.');
            }
        }
        $withHash = $this->withEdgeHash($video);
        if ($withHash->isFailure()) {
            return $withHash;
        }
        $video = $withHash->getValue();
        $check = $this->repository->findCheck($trackHash, true, (string) $video->edgeHash, $video->size);
        if ($check->isFailure()) {
            return $check;
        }

        return $this->insert(new NewSubtitleRow($itemId, $video->id, $trackNumber, $trackHash, $source, NewSubtitleReason::New, DbClock::now(), null, null, $language), $check->getValue());
    }

    /**
     * Reports a subtitle track inside a video a scan found, which may have replaced the media
     * item's video from outside Tabularr. When the page holds a track at the same number on the
     * item's latest video that is gone, that row moves to this track with `$trackHash` as its new
     * key, and a checked one waits again because the video changed since the person checked it,
     * while an ignored one stays ignored. Any other track arrives as {@see trackArrived()}
     * describes.
     *
     * @return Result<SubtitleArrival>
     */
    public function trackFound(int $videoFileId, int $trackNumber, string $trackHash, NewSubtitleSource $source, ?string $language = null): Result
    {
        $read = $this->repository->file($videoFileId);
        if ($read->isFailure()) {
            return $read;
        }
        $video = $read->getValue();
        if ($video === null || !$video->live || $video->mediaItemId === null) {
            return self::arrival(SubtitleArrivalKind::Ignored, null, 'The video is no live file of a media item.');
        }
        $tracked = $this->repository->newSubtitlesOfItem($video->mediaItemId);
        if ($tracked->isFailure()) {
            return $tracked;
        }
        $rows = $tracked->getValue();
        $latestGone = null;
        foreach ($rows as $row) {
            if ($row->mediaFileId === $video->id && $row->trackNumber === $trackNumber) {
                return self::arrival(SubtitleArrivalKind::Followed, $row->id, 'The page already holds the track.');
            }
            if ($row->isTrack() && !$row->fileLive && $row->mediaFileId < $video->id) {
                $latestGone = max($latestGone ?? 0, $row->mediaFileId);
            }
        }
        foreach ($rows as $row) {
            if ($row->mediaFileId === $latestGone && $row->trackNumber === $trackNumber) {
                $moved = NewSubtitleRow::of($row)->at($video->mediaItemId, $video->id, $trackHash)->inLanguage(self::trackLanguage($language) ?? $row->language);

                return $this->save($row->id, $moved->waiting(NewSubtitleReason::VideoChanged, DbClock::now()));
            }
        }

        return $this->trackArrived($videoFileId, $trackNumber, $trackHash, $source, $language);
    }

    /**
     * Reports that Tabularr embedded a subtitle file with this content into a new video as a
     * track, so the row of the media item's file that held the content, and its check, move into
     * the track as {@see subtitleEmbedded()} describes. A content the page holds no file of is
     * ignored, because the file was an existing subtitle the page never listed. A file with several
     * languages passes the track's own as `$trackLanguage`, and any other track keeps the file's. A
     * row listed from a whole library does not know its content, so the file's `$path` finds it.
     *
     * @return Result<SubtitleArrival>
     */
    public function contentEmbedded(string $subtitleHash, int $newVideoFileId, int $trackNumber, string $trackHash, ?string $trackLanguage = null, string $path = ''): Result
    {
        $read = $this->repository->file($newVideoFileId);
        if ($read->isFailure()) {
            return $read;
        }
        $video = $read->getValue();
        if ($video === null || !$video->live || $video->mediaItemId === null || $subtitleHash === '') {
            return self::arrival(SubtitleArrivalKind::Ignored, null, 'The video is gone, or the embedded content is unknown.');
        }
        $tracked = $this->repository->newSubtitlesOfItem($video->mediaItemId);
        if ($tracked->isFailure()) {
            return $tracked;
        }
        $file = null;
        foreach ($tracked->getValue() as $row) {
            $holds = $row->subtitleHash === $subtitleHash || ($path !== '' && PathNormalizer::equalsOnDisk($row->filePath, $path));
            if (!$row->isTrack() && $holds && ($file === null || $row->id > $file->id)) {
                $file = $row;
            }
        }
        if ($file === null) {
            return self::arrival(SubtitleArrivalKind::Ignored, null, 'The page holds no file with the embedded content.');
        }

        return $this->subtitleEmbedded($file->mediaFileId, $newVideoFileId, $trackNumber, $trackHash, $trackLanguage);
    }

    /**
     * Moves the track rows of a video to the `media_files` row a rename or a move gave it, with
     * their keys and their state, because the tracks inside the video did not change. The rows
     * are found by the earlier file and take the media item of the new one, so a move to another
     * library or another title folder keeps them.
     *
     * @return Result<int> How many rows followed.
     */
    public function tracksFollowed(int $oldVideoFileId, int $newVideoFileId): Result
    {
        $read = $this->repository->file($newVideoFileId);
        if ($read->isFailure()) {
            return $read;
        }
        $video = $read->getValue();
        if ($video === null || !$video->live || $video->mediaItemId === null || $oldVideoFileId === $newVideoFileId) {
            return Result::successWithInt(0, 'No live video for the tracks to follow.', LogLevel::Debug)->withCategory(self::category());
        }
        $itemId = $video->mediaItemId;
        $tracked = $this->repository->newSubtitlesOfFile($oldVideoFileId);
        if ($tracked->isFailure()) {
            return $tracked;
        }
        $moving = array_values(array_filter($tracked->getValue(), static fn(NewSubtitle $row): bool => $row->isTrack()));

        return $this->repository->atomically(function () use ($moving, $itemId, $newVideoFileId): Result {
            foreach ($moving as $row) {
                $updated = $this->repository->updateNewSubtitle($row->id, NewSubtitleRow::of($row)->at($itemId, $newVideoFileId, $row->subtitleHash));
                if ($updated->isFailure()) {
                    return $updated;
                }
            }

            return Result::successWithInt(count($moving), sprintf('Moved %s to a renamed video.', CountFormatter::withNoun(count($moving), 'track row', 'track rows')), LogLevel::Debug);
        });
    }

    /**
     * Moves the track rows of a video to the `media_files` row a scan gave it at the same path
     * when both rows hold the same bytes, which is the same size and edge hash, as after a media
     * manager set the file's date. The tracks did not change then, so each row keeps its key and
     * its state, as after a rename. A row with no edge hash, another size, or other edges is
     * another video, which is left to {@see trackFound()}.
     *
     * @return Result<bool> Whether the two rows hold the same bytes, so the rows followed.
     */
    public function tracksFollowedUnchanged(int $oldVideoFileId, int $newVideoFileId): Result
    {
        $old = $this->repository->file($oldVideoFileId);
        if ($old->isFailure()) {
            return $old;
        }
        $new = $this->repository->file($newVideoFileId);
        if ($new->isFailure()) {
            return $new;
        }
        $before = $old->getValue();
        $after = $new->getValue();
        if ($before === null || $after === null || !$after->live || $before->edgeHash === null || $before->size !== $after->size) {
            return Result::successWithBool(false, 'The bytes of the video changed, or they cannot be compared.', LogLevel::Debug)->withCategory(self::category());
        }
        $withHash = $this->withEdgeHash($after);
        if ($withHash->isFailure()) {
            return $withHash;
        }
        if (!hash_equals($before->edgeHash, (string) $withHash->getValue()->edgeHash)) {
            return Result::successWithBool(false, 'The bytes of the video changed.', LogLevel::Debug)->withCategory(self::category());
        }
        $followed = $this->tracksFollowed($oldVideoFileId, $newVideoFileId);
        if ($followed->isFailure()) {
            return $followed;
        }

        return Result::successWithBool(true, 'The video holds the same bytes, so the rows of its tracks followed it.', LogLevel::Debug)->withCategory(self::category());
    }

    /**
     * The key of each track row the page holds on one video, by the track's number, which
     * names the track's UID when it has one. {@see EmbeddedTrackChecks} pairs the rows with the
     * tracks of a new video by it when nothing else recorded the old video's tracks.
     *
     * @return Result<array<int, string>>
     */
    public function trackKeysOf(int $videoFileId): Result
    {
        $tracked = $this->repository->newSubtitlesOfFile($videoFileId);
        if ($tracked->isFailure()) {
            return $tracked;
        }
        $keys = [];
        foreach ($tracked->getValue() as $row) {
            if ($row->trackNumber !== null) {
                $keys[$row->trackNumber] = $row->subtitleHash;
            }
        }

        return Result::successWithArray($keys, 'Read the keys of a video\'s track rows.', LogLevel::Debug);
    }

    /**
     * Moves the row of a track the page holds on an earlier video to the track that holds it in
     * the video that replaced it. A track Tabularr kept or changed keeps its state: one that waits
     * waits, an ignored one stays ignored, and the check a person made is saved on the new video. A
     * kept track keeps its key, and any other takes `$trackHash`, because its content or its video
     * changed. In a video from outside Tabularr a checked track waits again. A track the page did
     * not hold is left to the caller, which is an ignored answer.
     *
     * With `$isPart`, the new video is one of the parts a split made, so the track of each part gets
     * a row of its own and the original's row stays with the original.
     *
     * @return Result<SubtitleArrival>
     */
    public function trackRewritten(int $oldVideoFileId, int $oldTrackNumber, int $newVideoFileId, int $newTrackNumber, string $trackHash, TrackRewrite $how, bool $isPart = false): Result
    {
        $read = $this->repository->file($newVideoFileId);
        if ($read->isFailure()) {
            return $read;
        }
        $video = $read->getValue();
        if ($video === null || !$video->live || $video->mediaItemId === null) {
            return self::arrival(SubtitleArrivalKind::Ignored, null, 'The new video is no live file of a media item.');
        }
        $held = $this->trackRow($oldVideoFileId, $oldTrackNumber);
        if ($held->isFailure()) {
            return $held;
        }
        $earlier = $held->getValue();
        if ($earlier === null) {
            return self::arrival(SubtitleArrivalKind::Ignored, null, 'The page holds no row of the earlier track.');
        }
        $key = $how === TrackRewrite::Kept ? $earlier->subtitleHash : $trackHash;
        $moved = self::onTrack($earlier, $video->mediaItemId, $video->id, $newTrackNumber, $key);
        if ($how === TrackRewrite::VideoChanged) {
            return $this->save($earlier->id, $moved->waiting(NewSubtitleReason::VideoChanged, DbClock::now()));
        }

        return $this->carry($moved, $video, $isPart ? null : $earlier->id);
    }

    /**
     * Reports a later part of a join, whose track went into the joined video that took the place of
     * the first part. The joined track waits when the track of any part waits, because nobody has
     * checked that part of it, and otherwise it keeps the state the parts before gave it.
     *
     * @return Result<SubtitleArrival>
     */
    public function trackJoined(int $partVideoFileId, int $partTrackNumber, int $joinedVideoFileId, int $joinedTrackNumber, string $trackHash): Result
    {
        $read = $this->repository->file($joinedVideoFileId);
        if ($read->isFailure()) {
            return $read;
        }
        $video = $read->getValue();
        $part = $this->trackRow($partVideoFileId, $partTrackNumber);
        if ($part->isFailure()) {
            return $part;
        }
        $earlier = $part->getValue();
        if ($video === null || !$video->live || $video->mediaItemId === null || $earlier === null) {
            return self::arrival(SubtitleArrivalKind::Ignored, null, 'The page holds no row of the part\'s track, or the joined video is gone.');
        }
        $joined = $this->trackRow($joinedVideoFileId, $joinedTrackNumber);
        if ($joined->isFailure()) {
            return $joined;
        }
        $held = $joined->getValue();
        if ($held !== null && ($held->status() === NewSubtitleStatus::Waiting || $earlier->status() !== NewSubtitleStatus::Waiting)) {
            return self::arrival(SubtitleArrivalKind::Followed, $held->id, 'The joined track keeps the state of the parts before.');
        }

        return $this->carry(self::onTrack($earlier, $video->mediaItemId, $video->id, $joinedTrackNumber, $trackHash), $video, $held?->id);
    }

    /**
     * The row the page holds of one track of a video, or null.
     *
     * @return Result<NewSubtitle|null>
     */
    private function trackRow(int $videoFileId, int $trackNumber): Result
    {
        $tracked = $this->repository->newSubtitlesOfFile($videoFileId);
        if ($tracked->isFailure()) {
            return $tracked;
        }
        $row = array_find($tracked->getValue(), static fn(NewSubtitle $row): bool => $row->trackNumber === $trackNumber);

        return Result::successWithNullableObject($row, NewSubtitle::class, 'Looked for the page\'s row of a track.', LogLevel::Debug);
    }

    /** The row of a track with its state, at another video, track number, and key. */
    private static function onTrack(NewSubtitle $row, int $mediaItemId, int $videoFileId, int $trackNumber, string $key): NewSubtitleRow
    {
        return new NewSubtitleRow($mediaItemId, $videoFileId, $trackNumber, $key, $row->source, $row->reason, $row->listedAt, $row->checkedAt, $row->checkId, $row->language, $row->ignoredAt);
    }

    /**
     * Saves a row at the file Tabularr's own work gave its subtitle, with its state. The check a
     * person made is saved for the new content on `$video` too, so a scan that finds the video
     * later leaves the row checked. `$id` is the row to rewrite, or null to add one, as for each
     * part of a split.
     *
     * @return Result<SubtitleArrival>
     */
    private function carry(NewSubtitleRow $row, ?CheckedFile $video, ?int $id): Result
    {
        if ($row->checkedAt === null || $video === null) {
            return $this->saveOrAdd($row, $id);
        }
        $withHash = $this->withEdgeHash($video);
        if ($withHash->isFailure()) {
            return $withHash;
        }
        $onVideo = $withHash->getValue();
        $now = DbClock::now();

        return $this->repository->atomically(function () use ($row, $onVideo, $id, $now): Result {
            $check = $this->repository->saveCheck($row->mediaItemId, $row->trackNumber !== null, $row->subtitleHash, (string) $onVideo->edgeHash, $onVideo->size, SubtitleCheckKind::Carried, $now, $row->trackNumber);

            return $check->isFailure() ? $check : $this->saveOrAdd($row->checked($check->getValue(), $now), $id);
        });
    }

    /** @return Result<SubtitleArrival> */
    private function saveOrAdd(NewSubtitleRow $row, ?int $id): Result
    {
        if ($id !== null) {
            return $this->save($id, $row);
        }
        $added = $this->repository->saveNewSubtitle($row);
        if ($added->isFailure()) {
            return $added;
        }

        return self::arrival(self::kindOf($row), $added->getValue(), 'The page\'s row follows the subtitle.');
    }

    /** Waiting for a row that waits, and Followed for a checked or an ignored one. */
    private static function kindOf(NewSubtitleRow $row): SubtitleArrivalKind
    {
        return NewSubtitleStatus::of($row->checkedAt, $row->ignoredAt) === NewSubtitleStatus::Waiting ? SubtitleArrivalKind::Waiting : SubtitleArrivalKind::Followed;
    }

    /**
     * Marks rows of the page as checked on the video each belongs to now. A row whose file is
     * gone, or whose media item holds no live video, is left as it is.
     *
     * The subtitle file is read again, so the check belongs to the content a person looked at.
     *
     * @param list<int> $newSubtitleIds
     * @return Result<int> How many rows are now checked.
     */
    public function markChecked(array $newSubtitleIds, SubtitleCheckKind $kind): Result
    {
        $rows = $this->repository->newSubtitles($newSubtitleIds);
        if ($rows->isFailure()) {
            return $rows;
        }
        $planned = [];
        $left = 0;
        foreach ($rows->getValue() as $row) {
            $pair = $this->currentPair($row);
            if ($pair->isFailure()) {
                $this->resultHandler->log($pair, __METHOD__);
                $left++;
                continue;
            }
            $found = $pair->getValue();
            if ($found === []) {
                $left++;
                continue;
            }
            $planned[] = [$row, $found[0], $found[1]];
        }

        $now = DbClock::now();
        $written = $this->repository->atomically(function () use ($planned, $kind, $now): Result {
            foreach ($planned as [$row, $hash, $video]) {
                $check = $this->repository->saveCheck($row->mediaItemId, $row->isTrack(), $hash, (string) $video->edgeHash, $video->size, $kind, $now, $row->trackNumber);
                if ($check->isFailure()) {
                    return $check;
                }
                $updated = $this->repository->updateNewSubtitle($row->id, NewSubtitleRow::of($row)->at($row->mediaItemId, $row->mediaFileId, $hash)->markedChecked($check->getValue(), $now));
                if ($updated->isFailure()) {
                    return $updated;
                }
            }

            return Result::successWithInt(count($planned));
        });
        if ($written->isFailure()) {
            return $written;
        }

        $message = $left === 0
            ? sprintf('Marked %s as checked.', CountFormatter::withNoun(count($planned), 'subtitle', 'subtitles'))
            : sprintf('Marked %s as checked, and left %d whose file or video is gone.', CountFormatter::withNoun(count($planned), 'subtitle', 'subtitles'), $left);

        return Result::successWithInt(count($planned), $message, LogLevel::Debug)->withCategory(self::category());
    }

    /**
     * Reports a new version of a subtitle file a task wrote from an earlier one, which carries the
     * earlier one's row under the new content, so the page reads the subtitle as it is now. After
     * Tabularr's own work the row keeps its state, whatever the work did to the timing: a waiting
     * subtitle waits, because only a person marks one as checked, and a checked or an ignored one
     * stays as the person left it. A version a person's script task wrote came from outside
     * Tabularr, so a checked subtitle waits again. A subtitle the page did not hold stays off it.
     *
     * @return Result<SubtitleArrival>
     */
    public function subtitleRewritten(int $oldFileId, int $newFileId, SubtitleRewrite $how): Result
    {
        $row = $this->rowOfFile($oldFileId);
        if ($row->isFailure()) {
            return $row;
        }
        $earlier = $row->getValue();
        if ($earlier === null) {
            return self::arrival(SubtitleArrivalKind::Earlier, null, 'The page never listed the subtitle a task rewrote, so the new version stays off it.');
        }
        $made = $this->rowAtFile($earlier, $newFileId);
        if ($made->isFailure() || $made->getValue() === null) {
            return $made->isFailure() ? $made : self::arrival(SubtitleArrivalKind::Ignored, null, 'The new version is no live subtitle of a media item.');
        }
        $moved = $made->getValue();
        if ($how === SubtitleRewrite::ByScript) {
            return $this->save($earlier->id, $moved->waiting(NewSubtitleReason::SubtitleReplaced, DbClock::now()));
        }

        return $this->carryFile($moved, $earlier->id);
    }

    /**
     * Reports a subtitle file a person restored. It keeps the row it has, as the original of a split
     * does, or else takes the row of `$supersededId`, the version that had taken its place, and one the
     * page never held stays off it.
     *
     * Only a person marks a subtitle as checked, and a check belongs to one content on one video, so
     * a check made on the version that leaves says nothing of the one that comes back. The restored
     * version is checked where a check stands on its own content and its video, waits otherwise, and
     * the restore saves no check. An ignored subtitle stays ignored. A subtitle with a row of its own
     * and no video yet keeps its state, which {@see videoArrived()} reads once the video is there.
     *
     * @return Result<SubtitleArrival>
     */
    public function subtitleRestored(?int $supersededId, int $restoredId): Result
    {
        $own = $this->rowOfFile($restoredId);
        if ($own->isFailure()) {
            return $own;
        }
        $superseded = $own->getValue() === null && $supersededId !== null ? $this->rowOfFile($supersededId) : $own;
        if ($superseded->isFailure()) {
            return $superseded;
        }
        $held = $superseded->getValue();
        if ($held === null) {
            return self::arrival(SubtitleArrivalKind::Earlier, null, 'The page never listed the restored file, so it stays off it.');
        }
        $restored = $this->rowAtFile($held, $restoredId);
        if ($restored->isFailure()) {
            return $restored;
        }
        $file = $this->subtitleFile($restoredId);
        if ($file->isFailure()) {
            return $file;
        }
        $row = $restored->getValue();
        $subtitle = $file->getValue();
        if ($row === null || $subtitle === null) {
            return self::arrival(SubtitleArrivalKind::Ignored, null, 'The restored file is no live subtitle of a media item.');
        }
        $video = $this->videoOf($subtitle);
        if ($video->isFailure()) {
            return $video;
        }
        $onVideo = $video->getValue();
        if ($onVideo === null && $own->getValue() !== null) {
            return self::arrival(SubtitleArrivalKind::Followed, $held->id, 'The restored subtitle has no video yet, so its row stays as it is.');
        }
        $check = $onVideo === null
            ? Result::successWithNullableObject(null, SubtitleCheck::class, 'The restored subtitle has no video.', LogLevel::Debug)
            : $this->repository->findCheck($row->subtitleHash, false, (string) $onVideo->edgeHash, $onVideo->size);

        return $check->isFailure()
            ? $check
            : $this->saveRestored($held->id, $row, $check->getValue(), $own->getValue() === null ? NewSubtitleReason::New : NewSubtitleReason::VideoChanged);
    }

    /**
     * Reports one subtitle track of a video a person restored, which takes the row of the track that
     * held it in `$supersededVideoId`, by the rule of {@see subtitleRestored()}. `$trackHash` is the
     * key the track has as one first listed in the restored video. The row keeps its own key while
     * that names the restored video or an earlier one, because the track's content is the same since,
     * and takes `$trackHash` when a later version gave it a key of its own.
     *
     * @return Result<SubtitleArrival>
     */
    public function trackRestored(int $supersededVideoId, int $supersededNumber, int $restoredVideoId, int $trackNumber, string $trackHash): Result
    {
        $own = $this->trackRow($restoredVideoId, $trackNumber);
        if ($own->isFailure()) {
            return $own;
        }
        if ($own->getValue() !== null) {
            return self::arrival(SubtitleArrivalKind::Followed, $own->getValue()->id, 'The page already holds the restored track.');
        }
        $superseded = $this->trackRow($supersededVideoId, $supersededNumber);
        if ($superseded->isFailure()) {
            return $superseded;
        }
        $read = $this->repository->file($restoredVideoId);
        if ($read->isFailure()) {
            return $read;
        }
        $video = $read->getValue();
        $held = $superseded->getValue();
        if ($held === null || $video === null || !$video->live || $video->mediaItemId === null) {
            return self::arrival(SubtitleArrivalKind::Ignored, null, 'The page holds no row of the track, or the restored video is no live file of a media item.');
        }
        $withHash = $this->withEdgeHash($video);
        if ($withHash->isFailure()) {
            return $withHash;
        }
        $check = $this->checkOfTrack($withHash->getValue(), $video->mediaItemId, $trackNumber, $trackHash, $held->subtitleHash);
        if ($check->isFailure()) {
            return $check;
        }
        $keptKey = preg_match('/^track:(\d+):/', $held->subtitleHash, $named) === 1 && (int) $named[1] <= $restoredVideoId;
        $key = $check->getValue()->subtitleHash ?? ($keptKey ? $held->subtitleHash : $trackHash);

        return $this->saveRestored($held->id, self::onTrack($held, $video->mediaItemId, $video->id, $trackNumber, $key), $check->getValue(), NewSubtitleReason::New);
    }

    /**
     * The check that stands on one track of this video, or null. The track was checked under the key
     * its row had then, which is the one of this video, the one its row has kept since, or the one of
     * an earlier video the track came from. That one names the same UID, or, for a track without one,
     * says nothing by itself, because a stream order names another track once an edit removed one, so
     * the check is found by the number it keeps of the track in the very video it was made on. A check
     * that keeps no number, as one made before Tabularr kept it can, leaves such a track waiting.
     *
     * @return Result<SubtitleCheck|null>
     */
    private function checkOfTrack(CheckedFile $video, int $mediaItemId, int $trackNumber, string $trackHash, string $heldKey): Result
    {
        foreach (array_unique([$trackHash, $heldKey]) as $key) {
            $found = $this->repository->findCheck($key, true, (string) $video->edgeHash, $video->size);
            if ($found->isFailure() || $found->getValue() !== null) {
                return $found;
            }
        }
        $uid = strstr($trackHash, ':uid:');
        if ($uid === false) {
            return $this->repository->findCheckOfTrackNumber($mediaItemId, $trackNumber, (string) $video->edgeHash, $video->size);
        }
        $made = $this->repository->checksOfItem($mediaItemId);
        if ($made->isFailure()) {
            return $made;
        }

        return Result::successWithNullableObject(
            array_find($made->getValue(), static fn(SubtitleCheck $check): bool => $check->isTrack && $check->isOn($video) && strstr($check->subtitleHash, ':uid:') === $uid),
            SubtitleCheck::class,
            'Looked for the check of a track.',
            LogLevel::Debug,
        );
    }

    /**
     * Saves the row of a restored subtitle, checked by the check that stands on it, or waiting. A
     * check on another media item comes along as {@see saveWithItsCheck()} says.
     *
     * @return Result<SubtitleArrival>
     */
    private function saveRestored(int $id, NewSubtitleRow $row, ?SubtitleCheck $check, NewSubtitleReason $reason): Result
    {
        $waiting = $row->waiting($reason, DbClock::now());
        if ($check === null) {
            return $this->save($id, $waiting);
        }

        return $this->repository->atomically(function () use ($id, $row, $waiting, $check): Result {
            $moved = $this->repository->updateNewSubtitle($id, $waiting);
            $own = $moved->isFailure() || $check->mediaItemId === $row->mediaItemId
                ? $moved
                : $this->repository->followCheck($check->id, $row->mediaItemId);
            if ($own->isFailure()) {
                return $own;
            }

            return $this->save($id, $row->checked($check->mediaItemId === $row->mediaItemId ? $check->id : $own->getValue(), $check->checkedAt));
        });
    }

    /**
     * Reports a subtitle file Tabularr made from others that left with it: a part's subtitle Split
     * Multi-Episode Files cut, the subtitle Join Video Parts joined, or a subtitle written in
     * another format whose original went to the trash. It takes the row of the subtitle it was made
     * from, with its state. Of several, it takes the row of the first that waits, because nobody has
     * checked that part of it, and otherwise the first row the page holds. When the page held none
     * of them, the new subtitle stays off it, because Tabularr's own work never joins the page. A
     * subtitle the page already holds keeps its row.
     *
     * @param list<int> $fromFileIds
     * @return Result<SubtitleArrival>
     */
    public function subtitleMadeFrom(array $fromFileIds, int $newFileId): Result
    {
        $held = $this->rowOfFile($newFileId);
        if ($held->isFailure()) {
            return $held;
        }
        if ($held->getValue() !== null) {
            return self::arrival(SubtitleArrivalKind::Followed, $held->getValue()->id, 'The page already holds the new subtitle.');
        }
        $earlier = null;
        foreach ($fromFileIds as $fromFileId) {
            $row = $this->rowOfFile($fromFileId);
            if ($row->isFailure()) {
                return $row;
            }
            $found = $row->getValue();
            if ($found !== null && ($earlier === null || ($found->status() === NewSubtitleStatus::Waiting && $earlier->status() !== NewSubtitleStatus::Waiting))) {
                $earlier = $found;
            }
        }
        if ($earlier === null) {
            return self::arrival(SubtitleArrivalKind::Earlier, null, 'The page never listed the subtitle Tabularr made this one from, so it stays off it.');
        }
        $made = $this->rowAtFile($earlier, $newFileId);
        if ($made->isFailure() || $made->getValue() === null) {
            return $made->isFailure() ? $made : self::arrival(SubtitleArrivalKind::Ignored, null, 'The new subtitle is no live subtitle of a media item.');
        }

        return $this->carryFile($made->getValue(), null);
    }

    /**
     * Reports the subtitles Join Video Parts joined, each made from the subtitle of every part that
     * has the same name behind the name of its video, such as `.en.srt`.
     *
     * @param list<int> $partFileIds the parts' videos and the files that went to the trash with them
     * @param list<int> $joinedFileIds the subtitles the join wrote
     * @return Result<null>
     */
    public function subtitlesJoined(int $joinedVideoFileId, array $partFileIds, array $joinedFileIds): Result
    {
        $read = $this->repository->file($joinedVideoFileId);
        if ($read->isFailure()) {
            return $read;
        }
        $video = $read->getValue();
        $parts = [];
        foreach ($partFileIds as $id) {
            $part = $this->repository->file($id);
            if ($part->isFailure()) {
                return $part;
            }
            if ($part->getValue() !== null) {
                $parts[] = $part->getValue();
            }
        }
        $stems = array_map(static fn(CheckedFile $part): string => SidecarFiles::stem(basename($part->path)), array_values(array_filter($parts, self::isVideo(...))));
        if ($video === null) {
            return Result::success('The joined video is gone.', LogLevel::Debug)->withCategory(self::category());
        }
        $stem = SidecarFiles::stem(basename($video->path));
        foreach ($joinedFileIds as $joinedId) {
            $joined = $this->repository->file($joinedId);
            if ($joined->isFailure()) {
                return $joined;
            }
            $file = $joined->getValue();
            if ($file === null || !str_starts_with(basename($file->path), $stem)) {
                continue;
            }
            $ending = substr(basename($file->path), strlen($stem));
            $names = array_map(static fn(string $partStem): string => $partStem . $ending, $stems);
            $from = array_values(array_filter($parts, static fn(CheckedFile $part): bool => in_array(basename($part->path), $names, true)));
            $followed = $this->subtitleMadeFrom(array_map(static fn(CheckedFile $part): int => $part->id, $from), $joinedId);
            if ($followed->isFailure()) {
                return $followed;
            }
        }

        return Result::success('Followed the subtitles of a join.', LogLevel::Debug)->withCategory(self::category());
    }

    /**
     * Reports a file a task replaced by several new ones and sent to the trash: a video Split
     * Multi-Episode Files split, whose parts keep the checks of its subtitles, or a subtitle written
     * again as another file, which takes the row of the first.
     *
     * @param list<int> $newFileIds
     * @return Result<null>
     */
    public function fileSplit(int $oldFileId, array $newFileIds, VideoRewrite $how): Result
    {
        $read = $this->repository->file($oldFileId);
        if ($read->isFailure()) {
            return $read;
        }
        $file = $read->getValue();
        $isSubtitle = $file !== null && FileTypeService::getCategory($file->extension) === FileTypeService::CATEGORY_SUBTITLE;
        foreach ($newFileIds as $newFileId) {
            $followed = $isSubtitle ? $this->subtitleMadeFrom([$oldFileId], $newFileId) : $this->videoRewritten($oldFileId, $newFileId, $how);
            if ($followed->isFailure()) {
                return $followed;
            }
        }

        return Result::success('Followed a file a task split.', LogLevel::Debug)->withCategory(self::category());
    }

    /**
     * The row moved to a new subtitle file, under its content and its language, or null when the
     * file is no live subtitle of a media item.
     *
     * @return Result<NewSubtitleRow|null>
     */
    private function rowAtFile(NewSubtitle $row, int $newFileId): Result
    {
        $file = $this->subtitleFile($newFileId);
        if ($file->isFailure()) {
            return $file;
        }
        $subtitle = $file->getValue();
        if ($subtitle === null || $subtitle->mediaItemId === null) {
            return Result::successWithNullableObject(null, NewSubtitleRow::class, 'The file is no live subtitle of a media item.', LogLevel::Debug);
        }
        $hashed = $this->contentHash->ofFile($subtitle->path);
        if ($hashed->isFailure()) {
            return $hashed;
        }

        return Result::successWithNullableObject(
            NewSubtitleRow::of($row)->at($subtitle->mediaItemId, $subtitle->id, $hashed->getValue())->inLanguage($this->languageOf($subtitle)),
            NewSubtitleRow::class,
            'Read the row of a new subtitle file.',
            LogLevel::Debug,
        );
    }

    /**
     * Saves the row of a subtitle file as {@see carry()} does, with the check on the file's video.
     *
     * @return Result<SubtitleArrival>
     */
    private function carryFile(NewSubtitleRow $row, ?int $id): Result
    {
        if ($row->checkedAt === null) {
            return $this->saveOrAdd($row, $id);
        }
        $file = $this->subtitleFile($row->mediaFileId);
        if ($file->isFailure()) {
            return $file;
        }
        $subtitle = $file->getValue();
        if ($subtitle === null) {
            return $this->carry($row, null, $id);
        }
        $video = $this->videoOf($subtitle);

        return $video->isFailure() ? $video : $this->carry($row, $video->getValue(), $id);
    }

    /**
     * Reports a new video a task made from an earlier one. When Tabularr made it, every subtitle of
     * the earlier video keeps its state, and every check on it carries to the new one, so a scan
     * that finds the new video later leaves the subtitles as they are. When Tabularr cut, split, or
     * joined the video, its subtitles are read again too, because their alerts were read against the
     * video before the cut. A video a person's script task made came from outside Tabularr, so each
     * checked subtitle of it waits again. The subtitle of another version of the film that shares the
     * media item is left alone either way.
     *
     * @return Result<int> How many checks carried, or how many subtitles wait again.
     */
    public function videoRewritten(int $oldVideoFileId, int $newVideoFileId, VideoRewrite $how): Result
    {
        $old = $this->repository->file($oldVideoFileId);
        if ($old->isFailure()) {
            return $old;
        }
        $oldVideo = $old->getValue();
        if ($oldVideo === null || $oldVideo->mediaItemId === null) {
            return Result::successWithInt(0, 'The earlier video belongs to no media item.', LogLevel::Debug)->withCategory(self::category());
        }
        $new = $this->repository->file($newVideoFileId);
        if ($new->isFailure()) {
            return $new;
        }
        $newVideo = $new->getValue();
        if ($how === VideoRewrite::Cut) {
            return $this->followCut($oldVideo->mediaItemId, $oldVideo, $newVideo?->live === true ? $newVideo : null);
        }
        if ($newVideo === null || !$newVideo->live) {
            return Result::successWithInt(0, 'The new video is gone.', LogLevel::Debug)->withCategory(self::category());
        }
        if ($how === VideoRewrite::ByScript) {
            return $this->reopenItem($oldVideo->mediaItemId, $newVideo, [$oldVideo, $newVideo]);
        }
        $hashes = $this->withEdgeHash($oldVideo);
        $newHashes = $this->withEdgeHash($newVideo);
        if ($hashes->isFailure()) {
            return $hashes;
        }
        if ($newHashes->isFailure()) {
            return $newHashes;
        }
        $from = $hashes->getValue();
        $to = $newHashes->getValue();
        $checks = $this->repository->checksOfItem($oldVideo->mediaItemId);
        if ($checks->isFailure()) {
            return $checks;
        }
        $carried = array_values(array_filter($checks->getValue(), static fn(SubtitleCheck $check): bool => $check->isOn($from)));
        $now = DbClock::now();

        return $this->repository->atomically(function () use ($carried, $to, $now): Result {
            foreach ($carried as $check) {
                $saved = $this->repository->saveCheck($to->mediaItemId ?? $check->mediaItemId, $check->isTrack, $check->subtitleHash, (string) $to->edgeHash, $to->size, SubtitleCheckKind::Carried, $now);
                if ($saved->isFailure()) {
                    return $saved;
                }
            }

            return Result::successWithInt(count($carried), sprintf('Carried %s to a new video.', CountFormatter::withNoun(count($carried), 'subtitle check', 'subtitle checks')), LogLevel::Debug);
        });
    }

    /**
     * Reports a new version of a file that a task wrote from an earlier one, whatever the
     * file is: a video goes to {@see videoRewritten()} with `$video`, a subtitle file to
     * {@see subtitleRewritten()} with `$subtitle`, and any other file changes nothing.
     *
     * @return Result<null>
     */
    public function fileRewritten(int $oldFileId, int $newFileId, VideoRewrite $video, SubtitleRewrite $subtitle): Result
    {
        $read = $this->repository->file($newFileId);
        if ($read->isFailure()) {
            return $read;
        }
        $file = $read->getValue();
        $category = $file === null ? '' : FileTypeService::getCategory($file->extension);
        $followed = match ($category) {
            FileTypeService::CATEGORY_VIDEO => $this->videoRewritten($oldFileId, $newFileId, $video),
            FileTypeService::CATEGORY_SUBTITLE => $this->subtitleRewritten($oldFileId, $newFileId, $subtitle),
            default => null,
        };
        if ($followed !== null && $followed->isFailure()) {
            return $followed;
        }
        $followed?->log($this->resultHandler, __METHOD__);

        return Result::success('Followed a rewritten file.', LogLevel::Debug)->withCategory(self::category());
    }

    /**
     * Reports a video a scan found for a media item, which may have replaced the item's video
     * from outside Tabularr, or an earlier version a person restored. Every checked subtitle of this video that was not checked on its
     * content waits again, so a rename keeps every check, and a video a Tabularr task made keeps
     * the checks {@see videoRewritten()} carried to it. A media item holds every version of a
     * film, so the subtitle of another version, which {@see videoAmong()} tells apart by its
     * name, keeps its check when this one arrives.
     *
     * @return Result<int> How many subtitles wait again.
     */
    public function videoArrived(int $videoFileId): Result
    {
        $read = $this->repository->file($videoFileId);
        if ($read->isFailure()) {
            return $read;
        }
        $video = $read->getValue();
        if ($video === null || !$video->live || $video->mediaItemId === null || !self::isVideo($video)) {
            return Result::successWithInt(0, 'The file is no live video of a media item.', LogLevel::Debug)->withCategory(self::category());
        }

        return $this->reopenItem($video->mediaItemId, $video, [$video]);
    }

    /**
     * Reports a video that is back after it was gone. A subtitle of its line that was checked on this
     * very video, and that waits because another video had taken its place meanwhile, is checked again,
     * with the time of that check, because the video and the subtitle are the ones a person checked.
     *
     * @return Result<int> How many subtitles are checked again.
     */
    public function videoCameBack(int $videoFileId): Result
    {
        $read = $this->repository->file($videoFileId);
        $video = $read->isFailure() ? null : $read->getValue();
        if ($video === null || !$video->live || $video->mediaItemId === null || !self::isVideo($video)) {
            return $read->isFailure() ? $read : Result::successWithInt(0, 'The file is no live video of a media item.', LogLevel::Debug)->withCategory(self::category());
        }
        $rows = $this->repository->newSubtitlesOfItem($video->mediaItemId);
        if ($rows->isFailure()) {
            return $rows;
        }
        $checked = 0;
        $waiting = array_filter($rows->getValue(), static fn(NewSubtitle $row): bool => $row->isWaiting() && $row->fileLive && $row->reason === NewSubtitleReason::VideoChanged);
        foreach ($waiting as $row) {
            $check = $this->repository->findCheck($row->subtitleHash, $row->isTrack(), (string) $video->edgeHash, $video->size);
            if ($check->isFailure()) {
                return $check;
            }
            $made = $check->getValue();
            if ($made === null) {
                continue;
            }
            $own = $made->mediaItemId === $row->mediaItemId ? Result::successWithInt($made->id) : $this->repository->followCheck($made->id, $row->mediaItemId);
            if ($own->isFailure()) {
                return $own;
            }
            $saved = $this->repository->updateNewSubtitle($row->id, NewSubtitleRow::of($row)->checked($own->getValue(), $made->checkedAt));
            if ($saved->isFailure()) {
                return $saved;
            }
            $checked++;
        }

        return Result::successWithInt($checked, CountFormatter::withNoun($checked, 'subtitle', 'subtitles') . ($checked === 1 ? ' is checked again, because its video is back.' : ' are checked again, because their videos are back.'), LogLevel::Debug)->withCategory(self::category());
    }

    /**
     * Reports that Tabularr embedded a subtitle file into a new video as a track, so the file's
     * row and its check move into the track. `$trackHash` is the key the embedded tracks give the
     * new track's content.
     *
     * @return Result<SubtitleArrival>
     */
    public function subtitleEmbedded(int $subtitleFileId, int $newVideoFileId, int $trackNumber, string $trackHash, ?string $trackLanguage = null): Result
    {
        $row = $this->rowOfFile($subtitleFileId);
        if ($row->isFailure()) {
            return $row;
        }
        $earlier = $row->getValue();
        $read = $this->repository->file($newVideoFileId);
        if ($read->isFailure()) {
            return $read;
        }
        $video = $read->getValue();
        if ($earlier === null || $video === null || !$video->live || $video->mediaItemId === null) {
            return self::arrival(SubtitleArrivalKind::Ignored, null, 'The page did not hold the embedded subtitle, or the video is gone.');
        }
        $withHash = $this->withEdgeHash($video);
        if ($withHash->isFailure()) {
            return $withHash;
        }
        $video = $withHash->getValue();
        // A track has one language, so one that names none takes no language of a file with several.
        $language = self::trackLanguage($trackLanguage) ?? (count(SubtitleLanguageList::codes($earlier->language)) > 1 ? null : $earlier->language);
        $track = new NewSubtitleRow((int) $video->mediaItemId, $video->id, $trackNumber, $trackHash, $earlier->source, $earlier->reason, $earlier->listedAt, null, null, $language, $earlier->ignoredAt);
        if ($earlier->isWaiting()) {
            return $this->insert($track, null);
        }
        $now = DbClock::now();

        return $this->repository->atomically(function () use ($track, $trackHash, $video, $now): Result {
            $check = $this->repository->saveCheck($track->mediaItemId, true, $trackHash, (string) $video->edgeHash, $video->size, SubtitleCheckKind::Embedded, $now, $track->trackNumber);
            if ($check->isFailure()) {
                return $check;
            }
            $id = $this->repository->saveNewSubtitle($track->checked($check->getValue(), $now));
            if ($id->isFailure()) {
                return $id;
            }

            return self::arrival(SubtitleArrivalKind::Checked, $id->getValue(), 'The check moved into the track.');
        });
    }

    /**
     * One page of the rows the settings keep and the filter matches, grouped by title and season,
     * with the titles in the order `$order` names.
     *
     * @return Result<list<NewSubtitleListing>>
     */
    public function listings(NewSubtitleFilter $filter, int $limit, int $offset, NewSubtitleOrder $order = NewSubtitleOrder::Title): Result
    {
        return $this->repository->listings($this->settings(), $filter, $limit, $offset, $order);
    }

    /**
     * How many rows the filter matches, for the pager and for Select All Shown.
     *
     * @return Result<int>
     */
    public function count(NewSubtitleFilter $filter): Result
    {
        return $this->repository->count($this->settings(), $filter);
    }

    /**
     * How many rows the filter matches in each state, for the status menu, whatever state the
     * filter names.
     *
     * @return Result<NewSubtitleCounts>
     */
    public function statusCounts(NewSubtitleFilter $filter): Result
    {
        return $this->repository->statusCounts($this->settings(), $filter);
    }

    /**
     * How many rows the filter matches wait and were listed at `$since` or later, other than
     * the rows `$exceptIds` names, whatever state the filter names, as
     * {@see SubtitleCheckRepository::waitingListedSince()} says.
     *
     * @param list<int> $exceptIds
     * @return Result<int>
     */
    public function waitingListedSince(NewSubtitleFilter $filter, string $since, array $exceptIds): Result
    {
        return $this->repository->waitingListedSince($this->settings(), $filter, $since, $exceptIds);
    }

    /**
     * The languages of the rows the filter matches, whatever languages it names, with the
     * most rows first, for the Language filter.
     *
     * @return Result<list<NewSubtitleLanguageCount>>
     */
    public function languageCounts(NewSubtitleFilter $filter): Result
    {
        return $this->repository->languageCounts($this->settings(), $filter);
    }

    /**
     * How many rows the filter matches show each kind of alert, whatever kind it names, as
     * {@see SubtitleCheckRepository::alertCounts()} says.
     *
     * @return Result<array<string, int>>
     */
    public function alertCounts(NewSubtitleFilter $filter): Result
    {
        return $this->repository->alertCounts($this->settings(), $filter);
    }

    /**
     * How many subtitle files and tracks a selection holds, for the bar of a selection.
     *
     * @return Result<NewSubtitleSelectionCounts>
     */
    public function selectionCounts(NewSubtitleSelection $selection): Result
    {
        return $this->repository->selectionCounts($this->settings(), $selection);
    }

    /**
     * Marks the rows a selection holds as checked, which ends the ignoring of any of them, as
     * {@see markChecked()} does by id.
     *
     * Without `$progress` every row is marked in one transaction, as a request marks a selection
     * small enough to answer at once. With it, the rows are marked `$chunk` at a time, each chunk
     * in its own transaction, so a task that marks a whole library holds one chunk in
     * memory and the database for a moment at a time. `$progress` is told after each chunk how
     * many of the rows it has reached, and an answer of false stops the marking there, with the
     * chunks already marked kept.
     *
     * @param (callable(int $reached, int $total): bool)|null $progress
     * @param positive-int $chunk
     * @return Result<int> How many rows are now checked.
     */
    public function markSelectionChecked(NewSubtitleSelection $selection, SubtitleCheckKind $kind, ?callable $progress = null, int $chunk = self::MARK_CHUNK): Result
    {
        $ids = $this->repository->selectionIds($this->settings(), $selection);
        if ($ids->isFailure()) {
            return $ids;
        }
        if ($progress === null) {
            return $this->markChecked($ids->getValue(), $kind);
        }

        $all = $ids->getValue();
        $marked = 0;
        $reached = 0;
        foreach (array_chunk($all, $chunk) as $rows) {
            $done = $this->markChecked($rows, $kind);
            if ($done->isFailure()) {
                return $done;
            }
            $marked += $done->getValue();
            $reached += count($rows);
            if (!$progress($reached, count($all))) {
                break;
            }
        }

        return Result::successWithInt($marked, sprintf('Marked %d of %s as checked.', $marked, CountFormatter::withNoun(count($all), 'subtitle', 'subtitles')), LogLevel::Debug)->withCategory(self::category());
    }

    /**
     * How many rows a selection holds that a mark would reach, which is every row it names that
     * the settings keep on the page.
     *
     * @return Result<int>
     */
    public function selectionSize(NewSubtitleSelection $selection): Result
    {
        $counts = $this->repository->selectionCounts($this->settings(), $selection);

        return $counts->isFailure() ? $counts : Result::successWithInt($counts->getValue()->subtitles());
    }

    /**
     * Ignores the rows a selection holds. An ignored subtitle waits for nothing, and it stays
     * ignored when its file or its video changes, until a person stops ignoring it.
     *
     * @return Result<int> How many rows are ignored now that were not.
     */
    public function ignore(NewSubtitleSelection $selection): Result
    {
        $ignored = $this->repository->ignore($this->settings(), $selection, DbClock::now());
        if ($ignored->isFailure()) {
            return $ignored;
        }

        return Result::successWithInt($ignored->getValue(), sprintf('Ignored %s.', CountFormatter::withNoun($ignored->getValue(), 'new subtitle', 'new subtitles')), LogLevel::Debug)->withCategory(self::category());
    }

    /**
     * Ends the ignoring of the rows a selection holds, which then wait for a check.
     *
     * @return Result<int> How many rows wait now that were ignored.
     */
    public function stopIgnoring(NewSubtitleSelection $selection): Result
    {
        $listed = $this->repository->stopIgnoring($this->settings(), $selection);
        if ($listed->isFailure()) {
            return $listed;
        }

        return Result::successWithInt($listed->getValue(), sprintf('Stopped ignoring %s.', CountFormatter::withNoun($listed->getValue(), 'new subtitle', 'new subtitles')), LogLevel::Debug)->withCategory(self::category());
    }

    /**
     * The `media_files` ids of the subtitle files a selection holds, which the page hands to
     * Tabularr's own Delete dialog. A track is never among them, because it stays in its video.
     *
     * @return Result<list<int>>
     */
    public function trashFileIds(NewSubtitleSelection $selection): Result
    {
        return $this->repository->selectionFileIds($this->settings(), $selection);
    }

    /**
     * The page's rows with these ids, as the page draws them after a mark.
     *
     * @param list<int> $ids
     * @return Result<list<NewSubtitleListing>>
     */
    public function listingsByIds(array $ids): Result
    {
        return $this->repository->listingsByIds($ids);
    }

    /**
     * The rows of these subtitle files and of the tracks inside these videos, for the walk of Edit
     * Subtitles through the new subtitles it shows.
     *
     * @param list<int> $mediaFileIds
     * @return Result<list<NewSubtitleListing>>
     */
    public function listingsOfFiles(array $mediaFileIds): Result
    {
        return $this->repository->listingsOfFiles($mediaFileIds);
    }

    /**
     * The rows of the subtitles of these videos, the files beside each and the tracks inside it.
     *
     * @param list<int> $videoIds
     * @return Result<list<NewSubtitleListing>>
     */
    public function listingsOfVideos(array $videoIds): Result
    {
        return $this->repository->listingsOfVideos($videoIds);
    }

    /**
     * Lists the existing subtitles of every library {@see self::libraries()} offers, one library
     * after another as {@see self::listLibrary()} lists one, which All Libraries in the library menu
     * of List Existing Subtitles chooses. A library that fails stops the listing, and what the
     * libraries before it listed stays listed, as a second listing would list it.
     *
     * @return Result<ExistingSubtitlesListed>
     */
    public function listEveryLibrary(): Result
    {
        $libraries = $this->libraries();
        if ($libraries->isFailure()) {
            return $libraries;
        }
        $answers = [];
        foreach ($libraries->getValue() as $library) {
            $listed = $this->listLibrary($library['id']);
            if ($listed->isFailure()) {
                return $listed;
            }
            $answer = $listed->getValue();
            if ($answer instanceof ExistingSubtitlesListed) {
                $answers[] = $answer;
            }
        }
        $answer = ExistingSubtitlesListed::ofEveryLibrary($answers);

        return Result::successWithObject($answer, $answer->sentence(), LogLevel::Info)->withCategory(self::category());
    }

    /**
     * The libraries whose existing subtitles a person can list.
     *
     * @return Result<list<array{id: int, name: string}>>
     */
    public function libraries(): Result
    {
        return $this->repository->libraries();
    }

    /**
     * Whether the page holds a subtitle of one of these files or of the media item one of them
     * belongs to. A change of any other file changes nothing the page or the top bar shows.
     *
     * @param list<int> $mediaFileIds
     * @return Result<bool>
     */
    public function holdsAnyOf(array $mediaFileIds): Result
    {
        return $this->repository->holdsAnyOf($mediaFileIds);
    }

    /**
     * How many subtitles wait for a check among the rows the settings keep, which the top bar
     * shows. An ignored subtitle never counts.
     *
     * @return Result<int>
     */
    public function waitingCount(): Result
    {
        return $this->repository->waitingCount($this->settings());
    }

    /**
     * Has the subtitle files of a video Tabularr cut, split, or joined read again, each with the
     * state it has, and saves the check of each checked one on the new video.
     *
     * @return Result<int> How many checks carried.
     */
    private function followCut(int $mediaItemId, CheckedFile $oldVideo, ?CheckedFile $newVideo): Result
    {
        $found = $this->subtitlesOfVideos($mediaItemId, $newVideo === null ? [$oldVideo] : [$oldVideo, $newVideo]);
        if ($found->isFailure()) {
            return $found;
        }
        $rows = $found->getValue();
        $checked = array_filter($rows, static fn(NewSubtitle $row): bool => !$row->isWaiting());
        if ($newVideo !== null && $checked !== []) {
            $withHash = $this->withEdgeHash($newVideo);
            if ($withHash->isFailure()) {
                return $withHash;
            }
            $newVideo = $withHash->getValue();
        }
        $now = DbClock::now();

        return $this->repository->atomically(function () use ($rows, $checked, $newVideo, $now): Result {
            foreach ($checked as $row) {
                if ($newVideo === null) {
                    break;
                }
                $saved = $this->repository->saveCheck($row->mediaItemId, false, $row->subtitleHash, (string) $newVideo->edgeHash, $newVideo->size, SubtitleCheckKind::Carried, $now);
                if ($saved->isFailure()) {
                    return $saved;
                }
            }
            foreach ($rows as $row) {
                $saved = $this->repository->updateNewSubtitle($row->id, NewSubtitleRow::of($row)->readAgain($now));
                if ($saved->isFailure()) {
                    return $saved;
                }
            }

            return Result::successWithInt($newVideo === null ? 0 : count($checked), 'Had the subtitles of a cut video read again.', LogLevel::Debug);
        });
    }

    /**
     * The live subtitle files of these videos that are checked, or that wait and that nobody
     * ignored.
     *
     * While the media item holds one live video or none, every subtitle of the item is a subtitle
     * of the video that changed. While it holds more, as two versions of a film do, only the
     * subtitles whose video is one of `$changed` are, by the rule of {@see videoAmong()}.
     *
     * @param list<CheckedFile> $changed The videos that changed, live or gone.
     * @return Result<list<NewSubtitle>>
     */
    private function subtitlesOfVideos(int $mediaItemId, array $changed): Result
    {
        $tracked = $this->repository->newSubtitlesOfItem($mediaItemId);
        if ($tracked->isFailure()) {
            return $tracked;
        }
        $found = array_values(array_filter(
            $tracked->getValue(),
            static fn(NewSubtitle $row): bool => !$row->isTrack() && $row->fileLive && (!$row->isWaiting() || $row->ignoredAt === null),
        ));
        if ($found === []) {
            return Result::successWithArray([]);
        }
        $videos = $this->repository->liveFilesOfItem($mediaItemId, FileTypeService::extensionsIn(FileTypeService::CATEGORY_VIDEO));
        if ($videos->isFailure()) {
            return $videos;
        }
        $live = $videos->getValue();
        if (count($live) > 1) {
            $changedIds = array_map(static fn(CheckedFile $file): int => $file->id, $changed);
            $candidates = [...$live, ...array_values(array_filter($changed, static fn(CheckedFile $file): bool => !$file->live))];
            $found = array_values(array_filter($found, static fn(NewSubtitle $row): bool => in_array(self::videoAmong($candidates, $row->filePath)?->id, $changedIds, true)));
        }

        return Result::successWithArray($found);
    }

    /**
     * Puts the checked subtitle files of the videos that changed from outside Tabularr, or that a
     * person restored, back on the list, except one already checked on `$video`. A subtitle file that still waits, and that
     * nobody ignored, is listed again with the reason it waits for, because the alerts kept for it
     * were read against the old video, and a check against the audio is asked for under the new one
     * only when the row is read again. The answer counts only the checked subtitles that wait again.
     *
     * The video's edges are read only when the item holds a checked subtitle, because a scan
     * reports every video it finds and almost none has one.
     *
     * @param list<CheckedFile> $changed The videos that changed, live or gone.
     * @return Result<int>
     */
    private function reopenItem(int $mediaItemId, CheckedFile $video, array $changed): Result
    {
        $found = $this->subtitlesOfVideos($mediaItemId, $changed);
        if ($found->isFailure()) {
            return $found;
        }
        $checked = $found->getValue();
        if ($checked === []) {
            return Result::successWithInt(0, 'The video has no subtitle on the page.', LogLevel::Debug)->withCategory(self::category());
        }
        // The edges tell whether a checked subtitle's check was made on this video, which a
        // subtitle that still waits has none of, so they are read only for a checked one.
        $anyChecked = array_filter($checked, static fn(NewSubtitle $row): bool => !$row->isWaiting()) !== [];
        if ($anyChecked) {
            $withHash = $this->withEdgeHash($video);
            if ($withHash->isFailure()) {
                return $withHash;
            }
            $video = $withHash->getValue();
        }
        $now = DbClock::now();
        $reopen = [];
        $repoint = [];
        $relisted = [];
        foreach ($checked as $row) {
            if ($row->isWaiting()) {
                $relisted[] = $row;
                continue;
            }
            $onVideo = $this->repository->findCheck($row->subtitleHash, false, (string) $video->edgeHash, $video->size);
            if ($onVideo->isFailure()) {
                return $onVideo;
            }
            $check = $onVideo->getValue();
            if ($check !== null) {
                if ($check->id !== $row->checkId || $check->mediaItemId !== $row->mediaItemId) {
                    $repoint[] = [$row, $check];
                }
                continue;
            }
            $reopen[] = $row;
        }

        return $this->repository->atomically(function () use ($reopen, $repoint, $relisted, $now): Result {
            foreach ($repoint as [$row, $check]) {
                // A check made while the row was on another item, as before a video and its
                // subtitle were renamed together to another episode, comes to the row's item.
                $named = $check->id;
                if ($check->mediaItemId !== $row->mediaItemId) {
                    $followed = $this->repository->followCheck($check->id, $row->mediaItemId);
                    if ($followed->isFailure()) {
                        return $followed;
                    }
                    $named = $followed->getValue();
                }
                $saved = $this->repository->updateNewSubtitle($row->id, NewSubtitleRow::of($row)->checked($named, $check->checkedAt));
                if ($saved->isFailure()) {
                    return $saved;
                }
            }
            foreach ($reopen as $row) {
                $saved = $this->repository->updateNewSubtitle($row->id, NewSubtitleRow::of($row)->waiting(NewSubtitleReason::VideoChanged, $now));
                if ($saved->isFailure()) {
                    return $saved;
                }
            }
            foreach ($relisted as $row) {
                $saved = $this->repository->updateNewSubtitle($row->id, NewSubtitleRow::of($row)->listedAgain($now));
                if ($saved->isFailure()) {
                    return $saved;
                }
            }

            return Result::successWithInt(count($reopen), sprintf('%s %s for a check again.', CountFormatter::withNoun(count($reopen), 'checked subtitle', 'checked subtitles'), count($reopen) === 1 ? 'waits' : 'wait'), LogLevel::Debug);
        });
    }

    /**
     * Lists a subtitle file, as waiting or as checked when its content was already checked on the
     * video it belongs to.
     *
     * @return Result<SubtitleArrival>
     */
    private function list(CheckedFile $subtitle, string $hash, NewSubtitleSource $source, NewSubtitleReason $reason): Result
    {
        $check = $this->checkOnVideoOf($subtitle, $hash);
        if ($check->isFailure()) {
            return $check;
        }

        return $this->insert(new NewSubtitleRow((int) $subtitle->mediaItemId, $subtitle->id, null, $hash, $source, $reason, DbClock::now(), null, null, $this->languageOf($subtitle)), $check->getValue());
    }

    /** @return Result<SubtitleArrival> */
    private function insert(NewSubtitleRow $row, ?SubtitleCheck $check): Result
    {
        $saved = $this->repository->saveNewSubtitle($check === null ? $row : $row->checked($check->id, $check->checkedAt));
        if ($saved->isFailure()) {
            return $saved;
        }

        return $check === null
            ? self::arrival(SubtitleArrivalKind::Waiting, $saved->getValue(), 'A new subtitle waits for a check.')
            : self::arrival(SubtitleArrivalKind::Checked, $saved->getValue(), 'A new subtitle was already checked on its video.');
    }

    /**
     * Moves a row the page holds to the subtitle file's new `media_files` row. The same content
     * keeps the row's state. New content at the row's path replaced the subtitle from outside
     * Tabularr, so a checked row waits again unless the new content was checked on this video too.
     *
     * @return Result<SubtitleArrival>
     */
    private function follow(NewSubtitle $earlier, CheckedFile $subtitle, string $hash, NewSubtitleSource $source): Result
    {
        $moved = NewSubtitleRow::of($earlier)->at((int) $subtitle->mediaItemId, $subtitle->id, $hash)->inLanguage($this->languageOf($subtitle));
        if ($moved == NewSubtitleRow::of($earlier)) {
            // The page holds this very file with this content already, as a second call of the
            // Bazarr hook for one download reports it, so the row stays as it is.
            $waits = NewSubtitleStatus::of($earlier->checkedAt, $earlier->ignoredAt) === NewSubtitleStatus::Waiting;

            return Result::successWithObject(
                new SubtitleArrival($waits ? SubtitleArrivalKind::Waiting : SubtitleArrivalKind::Followed, $earlier->id, changed: false),
                'The page holds the subtitle as it is.',
                LogLevel::Debug,
            )->withCategory(self::category());
        }
        if ($earlier->subtitleHash === $hash || $earlier->subtitleHash === self::edgeKey($subtitle)) {
            return $this->saveWithItsCheck($earlier, $moved, $subtitle);
        }
        $check = $this->checkOnVideoOf($subtitle, $hash);
        if ($check->isFailure()) {
            return $check;
        }
        $found = $check->getValue();
        $now = DbClock::now();
        $replaced = $found !== null
            ? $moved->checked($found->id, $found->checkedAt)
            : $moved->waiting(NewSubtitleReason::SubtitleReplaced, $now, $source);

        return $this->save($earlier->id, $replaced);
    }

    /**
     * Saves a row that follows its unchanged subtitle, and brings the row's check along when the
     * row moved to another media item that holds the video the check was made on, as when a video
     * and its subtitle were renamed together to another episode. Without it the check stays on the
     * episode the files left, and a purge of that episode removes it. When the new item has no such
     * video yet, {@see reopenItem()} brings the check along once the video arrives.
     *
     * @return Result<SubtitleArrival>
     */
    private function saveWithItsCheck(NewSubtitle $earlier, NewSubtitleRow $moved, CheckedFile $subtitle): Result
    {
        if ($moved->checkId === null || $moved->checkedAt === null || $moved->mediaItemId === $earlier->mediaItemId) {
            return $this->save($earlier->id, $moved);
        }
        $read = $this->repository->check($moved->checkId);
        if ($read->isFailure()) {
            return $read;
        }
        $check = $read->getValue();
        if ($check === null || $check->mediaItemId === $moved->mediaItemId) {
            return $this->save($earlier->id, $moved);
        }
        $video = $this->videoOf($subtitle);
        if ($video->isFailure()) {
            return $video;
        }
        $onVideo = $video->getValue();
        if ($onVideo === null || !$check->isOn($onVideo)) {
            return $this->save($earlier->id, $moved);
        }
        $checkedAt = $moved->checkedAt;

        return $this->repository->atomically(function () use ($earlier, $moved, $check, $checkedAt): Result {
            $saved = $this->repository->updateNewSubtitle($earlier->id, $moved);
            if ($saved->isFailure()) {
                return $saved;
            }
            $followed = $this->repository->followCheck($check->id, $moved->mediaItemId);
            if ($followed->isFailure()) {
                return $followed;
            }
            if ($followed->getValue() !== $check->id) {
                $repointed = $this->repository->updateNewSubtitle($earlier->id, $moved->checked($followed->getValue(), $checkedAt));
                if ($repointed->isFailure()) {
                    return $repointed;
                }
            }

            return self::arrival(SubtitleArrivalKind::Followed, $earlier->id, 'The page\'s row and its check follow the subtitle.');
        });
    }

    /** @return Result<SubtitleArrival> */
    private function save(int $id, NewSubtitleRow $row): Result
    {
        $saved = $this->repository->updateNewSubtitle($id, $row);
        if ($saved->isFailure()) {
            return $saved;
        }

        return self::arrival(self::kindOf($row), $id, 'The page\'s row follows the subtitle.');
    }

    /**
     * The row the page holds for an earlier version of this subtitle file: the row of this very
     * file, then the latest row whose file is gone from the same path, then the latest row whose
     * file is gone and held the same content, which a rename or a move left. A row listed from a
     * whole library knows its content by the edge key alone.
     *
     * @param list<NewSubtitle> $tracked
     */
    private static function earlierRow(array $tracked, CheckedFile $subtitle, string $hash): ?NewSubtitle
    {
        $files = array_values(array_filter($tracked, static fn(NewSubtitle $row): bool => !$row->isTrack()));
        foreach ($files as $row) {
            if ($row->mediaFileId === $subtitle->id) {
                return $row;
            }
        }
        $samePath = null;
        $sameContent = null;
        foreach ($files as $row) {
            if ($row->fileLive) {
                continue;
            }
            if ($row->filePath === $subtitle->path) {
                $samePath = $row;
            } elseif ($row->subtitleHash === $hash || $row->subtitleHash === self::edgeKey($subtitle)) {
                $sameContent = $row;
            }
        }

        return $samePath ?? $sameContent;
    }

    /**
     * The subtitle content and the video a row's check is made on now, or null when its file is
     * gone or its media item holds no live video, which is an empty list.
     *
     * @return Result<array{0: string, 1: CheckedFile}|array{}>
     */
    private function currentPair(NewSubtitle $row): Result
    {
        $read = $this->repository->file($row->mediaFileId);
        if ($read->isFailure()) {
            return $read;
        }
        $file = $read->getValue();
        if ($file === null || !$file->live) {
            return Result::successWithArray([], 'The row\'s file is gone.', LogLevel::Debug);
        }
        if ($row->isTrack()) {
            $video = $this->withEdgeHash($file);
            if ($video->isFailure()) {
                return $video;
            }

            return Result::successWithArray([$row->subtitleHash, $video->getValue()], 'Read a track and its video.', LogLevel::Debug);
        }
        $hashed = $this->contentHash->ofFile($file->path);
        if ($hashed->isFailure()) {
            return $hashed;
        }
        $video = $this->videoOf($file);
        if ($video->isFailure()) {
            return $video;
        }
        $onVideo = $video->getValue();

        return Result::successWithArray($onVideo === null ? [] : [$hashed->getValue(), $onVideo], 'Read a subtitle and its video.', LogLevel::Debug);
    }

    /**
     * The check of this content on the video the subtitle file belongs to, or null.
     *
     * @return Result<SubtitleCheck|null>
     */
    private function checkOnVideoOf(CheckedFile $subtitle, string $hash): Result
    {
        $video = $this->videoOf($subtitle);
        if ($video->isFailure()) {
            return $video;
        }
        $onVideo = $video->getValue();
        if ($onVideo === null) {
            return Result::successWithNullableObject(null, SubtitleCheck::class, 'The subtitle has no video yet.', LogLevel::Debug);
        }

        return $this->repository->findCheck($hash, false, (string) $onVideo->edgeHash, $onVideo->size);
    }

    /**
     * The video a subtitle file belongs to: a live video of its media item, the one in the same
     * folder whose name the subtitle's name starts with when there is one, and the newest
     * otherwise, with its edge hash.
     *
     * @return Result<CheckedFile|null>
     */
    private function videoOf(CheckedFile $subtitle): Result
    {
        if ($subtitle->mediaItemId === null) {
            return Result::successWithNullableObject(null, CheckedFile::class, 'The subtitle belongs to no media item.', LogLevel::Debug);
        }
        $videos = $this->repository->liveFilesOfItem($subtitle->mediaItemId, FileTypeService::extensionsIn(FileTypeService::CATEGORY_VIDEO));
        if ($videos->isFailure()) {
            return $videos;
        }
        $found = $videos->getValue();
        if ($found === []) {
            return Result::successWithNullableObject(null, CheckedFile::class, 'The subtitle\'s media item holds no live video.', LogLevel::Debug);
        }
        $withHash = $this->withEdgeHash(self::videoAmong($found, $subtitle->path) ?? $found[0]);
        if ($withHash->isFailure()) {
            return $withHash;
        }

        return Result::successWithNullableObject($withHash->getValue(), CheckedFile::class, 'Found a subtitle\'s video.', LogLevel::Debug);
    }

    /**
     * The video among these that a subtitle file at this path belongs to: the one in the same
     * folder whose name the subtitle's name starts with when there is one, and the first
     * otherwise, which is the newest when the caller lists the newest first.
     *
     * @param list<CheckedFile> $videos
     */
    private static function videoAmong(array $videos, string $subtitlePath): ?CheckedFile
    {
        $folder = dirname($subtitlePath);
        $name = basename($subtitlePath);
        foreach ($videos as $video) {
            if (dirname($video->path) === $folder && str_starts_with($name, SidecarFiles::stem(basename($video->path)))) {
                return $video;
            }
        }

        return $videos[0] ?? null;
    }

    /**
     * The file with its edge hash, read from the disk when its row has none yet, because a file
     * a task just wrote may not have been hashed. The row itself is left to the scan.
     *
     * @return Result<CheckedFile>
     */
    private function withEdgeHash(CheckedFile $file): Result
    {
        if ($file->edgeHash !== null) {
            return Result::successWithObject($file, 'The file has an edge hash.', LogLevel::Debug);
        }
        $hashed = $this->edgeHashes->calculate($file->path);
        if ($hashed->isFailure()) {
            return $hashed;
        }

        return Result::successWithObject(
            new CheckedFile($file->id, $file->mediaItemId, $file->path, $file->extension, $file->size, $hashed->getValue(), $file->live),
            'Read the file\'s edge hash.',
            LogLevel::Debug,
        );
    }

    /**
     * The `media_files` row when it is a live subtitle file, or null.
     *
     * @return Result<CheckedFile|null>
     */
    private function subtitleFile(int $mediaFileId): Result
    {
        $read = $this->repository->file($mediaFileId);
        if ($read->isFailure()) {
            return $read;
        }
        $file = $read->getValue();
        $subtitle = $file !== null && $file->live && in_array($file->extension, self::subtitleExtensions(), true) ? $file : null;

        return Result::successWithNullableObject($subtitle, CheckedFile::class, 'Read a subtitle file.', LogLevel::Debug);
    }

    /**
     * The row the page holds for this subtitle file, or null. It is found by the file alone,
     * because a file that was given another media item keeps its row.
     *
     * @return Result<NewSubtitle|null>
     */
    private function rowOfFile(int $mediaFileId): Result
    {
        $read = $this->repository->file($mediaFileId);
        if ($read->isFailure()) {
            return $read;
        }
        $file = $read->getValue();
        if ($file === null) {
            return Result::successWithNullableObject(null, NewSubtitle::class, 'The file is unknown.', LogLevel::Debug);
        }
        $tracked = $this->repository->newSubtitlesOfFile($mediaFileId);
        if ($tracked->isFailure()) {
            return $tracked;
        }
        foreach ($tracked->getValue() as $row) {
            if (!$row->isTrack()) {
                return Result::successWithNullableObject($row, NewSubtitle::class, 'Found the page\'s row of a file.', LogLevel::Debug);
            }
        }

        return Result::successWithNullableObject(null, NewSubtitle::class, 'The page holds no row of the file.', LogLevel::Debug);
    }

    private static function isVideo(CheckedFile $file): bool
    {
        return FileTypeService::getCategory($file->extension) === FileTypeService::CATEGORY_VIDEO;
    }

    /** @return Result<SubtitleArrival> */
    private static function arrival(SubtitleArrivalKind $kind, ?int $id, string $message): Result
    {
        return Result::successWithObject(new SubtitleArrival($kind, $id), $message, LogLevel::Debug)->withCategory(self::category());
    }

    private static function category(): string
    {
        return LogCategory::forClass(self::class);
    }
}
