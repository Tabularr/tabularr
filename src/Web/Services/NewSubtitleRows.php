<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\SettingsRegistry;
use App\Core\Files\FileExtension;
use App\Core\Files\WritePolicy;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Extensions\ExtensionGroupService;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagChecker;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleAlertKind;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleAlertRepository;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleAlertRow;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleListing;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReads;
use App\MediaProcessing\Subtitles\Cues\CueListLoader;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadReader;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadRecord;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadRepository;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerOffer;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerRequest;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerRequestAccess;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerRequestRepository;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextCache;
use App\MediaProcessing\Subtitles\Facts\EmbeddedTrackCueFacts;
use App\MediaProcessing\Subtitles\Facts\EmbeddedTrackCueRead;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparison;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonRequest;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonService;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonStatus;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentFacts;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentFactsService;
use App\MediaProcessing\Subtitles\Facts\SubtitleLineCoverage;
use App\MediaProcessing\Subtitles\Facts\SubtitleRowFacts;
use App\MediaProcessing\Subtitles\Facts\SubtitleTextLanguage;
use App\MediaProcessing\Subtitles\Fixing\OcrMisreadings;
use App\MediaProcessing\Subtitles\Fixing\RepairLanguageFromName;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryRepository;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryService;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckKind;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckRow;
use App\MediaProcessing\Subtitles\Speech\SpeechChecks;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSetting;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSubject;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Presenters\NewSubtitleAlerts;
use App\Web\Presenters\NewSubtitlePageRow;
use App\Web\Presenters\NewSubtitleRowText;
use App\Web\Presenters\NewSubtitlesView;
use App\Web\Repositories\NewSubtitleDetailsRepository;

/**
 * Turns one page of New Subtitles listings into the rows the page draws, with each subtitle's
 * language and flags as Edit Subtitles reads them, the episode's title, and the alerts.
 *
 * A file's language and flags come from its name, and a track's from its video's stored
 * MediaInfo, so drawing a page reads no file and lists no folder. The alerts of a file come
 * from the facts kept for its content, and a row whose facts are not kept yet says it was not
 * read yet until {@see self::readMissing()} reads it. A track's come from what MediaInfo read
 * for it, as {@see self::trackFacts()} says, unless its length is unknown or under half the
 * video's, as {@see self::readsTrackCues()} says. Such a track's own cues are read before the
 * row says where they stop, because a length that short can mean a first cue that comes late
 * as well as cues that stop early, and only the cues tell which.
 *
 * A subtitle file Bazarr reported, or one a scan found, shows the provider and the score that the
 * subtitle manager's history recorded, which {@see SubtitleDownloadRepository} keeps by the
 * subtitle's content hash, so the page shows them while the service is down. A subtitle with
 * nothing kept yet, such as one that arrived before the connection existed or one a scan listed,
 * says that its history is not read yet, and {@see self::readMissing()} asks the background to
 * read it, because no page request waits on a subtitle manager. Whether the row offers the
 * requests to the subtitle manager follows {@see SubtitleManagerOffer}.
 *
 * A subtitle file's facts and its comparison are kept by its content hash, which a scan writes.
 * A file another program rewrote in place keeps its old hash until the next scan, so when the
 * file's size or modified time is not what the library holds, the row keeps them by a key of
 * that version of the file, as {@see self::contentKey()} says, and reads its text again rather
 * than show what its old text held. That costs one look at each file a page draws.
 *
 * Each row also says how its subtitle's timing compares with a track inside the video, from the
 * answer {@see SubtitleComparisonService} kept. A row whose subtitle has such a track and is not
 * compared yet says that its timing check waits until {@see self::readMissing()} compares it, and
 * one with no track to compare it with says only that it is not read yet, until its lines are
 * counted. A row that waits for a track to be extracted names the extraction's topic, as a track's
 * cues do.
 *
 * Each row also shows what a check of its subtitle against the speech of the video found, which
 * {@see SpeechChecks} keeps. {@see self::readMissing()} asks for that check of every row when the
 * setting Check New Subtitles Against the Audio is For Every New Subtitle, whatever the timing
 * comparison found, and {@see self::askSpeech()} asks for it
 * when a person clicks Check Against Audio. Read Audio for Subtitle Checks runs the check in the background, never
 * inside a page request.
 *
 * @phpstan-type Context array{rows: array<int, array{hash: string, videoId: int|null, path: string, stamp: string, contentKey: string}>, videos: array<int, array{fileName: string, lengthMs: int|null, fps: float|null, size: int|null, mtime: int|null, edition: string|null, quality: string|null, resolution: int|null}>, episodes: array<int, list<array{season: int|null, episode: int, name: string}>>, tracks: array<int, list<SubtitleSource>>, trackReadings: array<int, array<int, array{lengthMs: int|null, cues: int|null}>>}
 */
readonly class NewSubtitleRows implements NewSubtitleReads
{
    public function __construct(
        private NewSubtitleDetailsRepository $details,
        private SubtitleInventoryRepository $inventoryRepository,
        private SubtitleInventoryService $inventory,
        private SubtitleNameParser $names,
        private SubtitleContentFactsService $facts,
        private ExtensionGroupService $extensionGroups,
        private LanguageUtils $languages,
        private ResultHandler $resultHandler,
        private EmbeddedTrackCueFacts $trackCues,
        private MercureSettings $mercure,
        private SubtitleComparisonService $comparisons,
        private SubtitleDownloadRepository $downloads,
        private SubtitleDownloadReader $downloadReader,
        private SubtitleManagerRequestRepository $requests,
        private WritePolicy $writePolicy,
        private LanguageTagChecker $languageTags,
        private NewSubtitleAlertRepository $alertKinds,
        private EmbeddedTextCache $extractions,
        private SpeechChecks $speech,
        private RepairLanguageFromName $repairNames,
    ) {}

    /**
     * The rows of these listings, in their order. A read that fails leaves its part out, so
     * the rows still draw with what the other reads found.
     *
     * @param list<NewSubtitleListing> $listings
     * @param array<int, string> $ignoredAt When each ignored row was ignored, by row id.
     * @param array<string, EmbeddedTrackCueRead> $trackReads What {@see self::readMissing()} found for each track it read, by the row's subtitle hash.
     * @param array<string, SubtitleComparison> $compared What {@see self::readMissing()} compared, by {@see SubtitleComparisonRequest::key()}.
     * @return list<NewSubtitlePageRow>
     */
    public function rows(array $listings, array $ignoredAt = [], array $trackReads = [], array $compared = []): array
    {
        if ($listings === []) {
            return [];
        }
        $context = $this->context($listings);
        $known = $this->facts->known(array_values(array_unique(array_filter(array_column($context['rows'], 'contentKey'), static fn(string $key): bool => $key !== ''))));
        $requests = $this->comparisonRequests($listings, $context);
        $comparisons = $compared + $this->comparisons->known(array_values($requests));
        $comparisons += $this->comparisons->unanswered(array_values(array_filter($requests, static fn(SubtitleComparisonRequest $request): bool => !isset($comparisons[$request->key()]))));
        $subjects = self::speechSubjects($requests);
        $speechChecks = $this->speech->known(array_values($subjects));
        $speechSetting = $this->speech->setting();
        $downloads = $this->downloadsOf($listings, $context);
        $asks = $this->downloadReader->hasReader();
        $reads = $downloads['owed'] !== [] && $asks;
        $fileOfRow = [];
        foreach ($listings as $listing) {
            $fileOfRow[$listing->id] = $listing->mediaFileId;
        }
        $latest = $this->requests->latestOf($fileOfRow)->log($this->resultHandler, __METHOD__);
        $managerRequests = $latest->isSuccess() ? $latest->getValue() : [];

        $rows = [];
        foreach ($listings as $listing) {
            $request = $requests[$listing->id] ?? null;
            $comparison = $request === null ? null : ($comparisons[$request->key()] ?? SubtitleComparison::uncounted());
            $hash = $context['rows'][$listing->id]['hash'] ?? '';
            $download = $downloads['known'][$hash] ?? null;
            $offers = $asks && SubtitleManagerOffer::offers($listing, $download);
            $speechCheck = isset($subjects[$listing->id]) ? ($speechChecks[$subjects[$listing->id]->key()] ?? null) : null;
            $row = $this->row($listing, $context, $known, $ignoredAt[$listing->id] ?? null, $trackReads, $comparison, $request?->videoId, $download, $managerRequests[$listing->id] ?? null, $offers, $offers ? SubtitleManagerRequestAccess::refusal($this->writePolicy, $listing->filePath) : '', $speechCheck, $speechSetting);
            if (($managerRequests[$listing->id] ?? null)?->waits() ?? false) {
                $row = $row->withManagerConnection($this->askedConnection($listing->id));
            }
            if ($asks) {
                $row = $row->withManagerConnected();
            }
            $rows[] = $reads && in_array($listing->id, $downloads['owed'], true) ? $row->withDownloadOwed($downloads['againAt'][$listing->id] ?? null) : $row;
        }

        return $rows;
    }

    /**
     * The downloads kept for the subtitle files among these listings that may be a subtitle
     * manager's, by hash, and the ids of the listings whose download nothing is kept for yet and
     * the background can read, as {@see SubtitleDownloadRepository::unreadAmong()} says. A scan's
     * listing is among them, because a subtitle someone uploaded in Bazarr calls no trigger. Of
     * those, the ones whose last read no subtitle manager answered come with the time the
     * background asks again, as {@see SubtitleDownloadRepository::askedAgainAt()} says.
     *
     * @param list<NewSubtitleListing> $listings
     * @param Context $context
     * @return array{known: array<string, SubtitleDownloadRecord>, owed: list<int>, againAt: array<int, string>}
     */
    private function downloadsOf(array $listings, array $context): array
    {
        $hashes = [];
        foreach ($listings as $listing) {
            $hash = $context['rows'][$listing->id]['hash'] ?? '';
            if ($listing->source->mayComeFromASubtitleManager() && !$listing->isTrack() && $hash !== '') {
                $hashes[$listing->id] = $hash;
            }
        }
        if ($hashes === []) {
            return ['known' => [], 'owed' => [], 'againAt' => []];
        }
        $known = $this->downloads->known(array_values($hashes))->log($this->resultHandler, __METHOD__);
        $owed = $this->downloads->unreadAmong(array_keys($hashes))->log($this->resultHandler, __METHOD__);
        if ($known->isFailure()) {
            return ['known' => [], 'owed' => [], 'againAt' => []];
        }
        $owedIds = $owed->isSuccess() ? $owed->getValue() : [];
        $againAt = $owedIds === [] ? null : $this->downloads->askedAgainAt($owedIds)->log($this->resultHandler, __METHOD__);

        return ['known' => $known->getValue(), 'owed' => $owedIds, 'againAt' => $againAt !== null && $againAt->isSuccess() ? $againAt->getValue() : []];
    }

    /**
     * The name of the connection the run that sends a row's request asks, as the line above the
     * list names it, or '' when none can be read, and the row then names the type of manager. It
     * is read from the database alone, so drawing a row never waits on the subtitle manager.
     */
    private function askedConnection(int $rowId): string
    {
        $target = $this->downloadReader->connectionOf($rowId)->log($this->resultHandler, __METHOD__);
        $found = $target->isSuccess() ? $target->getValue() : [];

        return $found === [] ? '' : $found['connection']->name;
    }

    /**
     * Reads the content of the subtitle files among these listings whose facts are not kept
     * yet, at most {@see SubtitleContentFactsService::READ_LIMIT} of them, and the cues of the
     * tracks {@see self::readsTrackCues()} names, asks the background to read the subtitle
     * manager's history for the rows that have none stored, and answers the rows again with what
     * it read.
     *
     * A track's cues come from the embedded text cache, which answers at once for a video it
     * extracted before and otherwise starts one extraction of the video in the background. A
     * track of such a video stays not read yet, and its row names the topic on which the end of
     * the extraction is published, so the page asks again then. A track that cannot be read is
     * measured from MediaInfo, as before.
     *
     * The kinds of alert of each row it read are kept, which the Alerts filter finds the row by
     * and which tell Read New Subtitles that the row is read. A row that waits for an extraction
     * keeps the kinds it shows and stays owed, so Read New Subtitles reads it once the extraction
     * ends, also when no page is open then. So does a row whose comparison has no answer, because its
     * subtitle could not be read, such as on a drive that did not answer, or because the request
     * compared its most already. Read New Subtitles tries it again, after waits that grow when
     * nothing else changed.
     *
     * @param list<NewSubtitleListing> $listings
     * @param array<int, string> $ignoredAt
     * @return list<NewSubtitlePageRow>
     */
    public function readMissing(array $listings, array $ignoredAt = []): array
    {
        $context = $this->context($listings);
        $paths = [];
        /** @var array<int, array{path: string, uids: array<int, string|null>, hashes: array<int, string>, starts: bool}> $tracks */
        $tracks = [];
        foreach ($listings as $listing) {
            $hash = $context['rows'][$listing->id]['contentKey'] ?? '';
            if ($hash === '') {
                continue;
            }
            if (!$listing->isTrack()) {
                $paths[$hash] = $listing->filePath;
            } elseif ($this->readsCuesOf($listing, $context) || self::trackSource($listing, $context)?->format->isText() === true) {
                // A track whose cues must be read starts the read of its video. Any other text track
                // is read only from a video extracted already, such as by its check against the
                // audio, because the cleaner and the checks of its text read it then.
                $order = (int) $listing->trackNumber;
                $tracks[$listing->mediaFileId] ??= ['path' => $listing->filePath, 'uids' => [], 'hashes' => [], 'starts' => false];
                $tracks[$listing->mediaFileId]['uids'][$order] = self::trackSource($listing, $context)?->uniqueId;
                $tracks[$listing->mediaFileId]['hashes'][$order] = $hash;
                $tracks[$listing->mediaFileId]['starts'] = $tracks[$listing->mediaFileId]['starts'] || $this->readsCuesOf($listing, $context);
            }
        }
        $this->facts->readMissing($paths)->log($this->resultHandler, __METHOD__);
        // A subtitle manager is never asked inside this request, because one that is slow would
        // hold a web worker. The background reads the rows this asks for and tells the page.
        $owed = $this->downloadReader->hasReader() ? $this->downloadsOf($listings, $context)['owed'] : [];
        if ($owed !== []) {
            $this->downloads->ask($owed)->log($this->resultHandler, __METHOD__);
        }

        $trackReads = [];
        foreach ($tracks as $videoId => $video) {
            $kept = $this->facts->known(array_values($video['hashes']));
            $unread = array_filter($video['uids'], static fn(int $order): bool => !isset($kept[$video['hashes'][$order]]), ARRAY_FILTER_USE_KEY);
            foreach ($this->trackCues->read($videoId, $video['path'], $unread, self::IMAGE_NOT_CHECKED, $video['starts']) as $order => $read) {
                $hash = $video['hashes'][$order] ?? '';
                if ($hash === '') {
                    continue;
                }
                if ($read->facts !== null) {
                    $this->facts->keep($hash, $read->facts);
                }
                $trackReads[$hash] = $read;
            }
        }

        $requests = $this->comparisonRequests($listings, $context);
        $now = time();
        $kept = $this->comparisons->known(array_values($requests));
        $compared = [];
        foreach ($requests as $request) {
            if (isset($kept[$request->key()]) || count($compared) >= SubtitleComparisonService::COMPARE_LIMIT) {
                continue;
            }
            $compared[$request->key()] = $this->comparisons->compare($request, $now);
        }
        $unanswered = array_filter($requests, static fn(SubtitleComparisonRequest $request): bool => !isset($kept[$request->key()])
            && ($compared[$request->key()] ?? null)?->status->isSettled() !== true);
        // A check against the speech of every subtitle that has cues is only asked for here,
        // whatever its timing check found. Read Audio for Subtitle Checks reads the video's speech
        // later, one file at a time and never while a library scan runs, and a check whose video's
        // speech is kept already runs from it.
        // A track whose text cannot be read has no lines to check, so nothing is asked for it.
        $byId = array_column(array_map(static fn(NewSubtitleListing $listing): array => [$listing->id, $listing], $listings), 1, 0);
        foreach ($requests as $listingId => $request) {
            if (self::textUnreadable($byId[$listingId], $compared[$request->key()] ?? $kept[$request->key()] ?? null)) {
                continue;
            }
            $this->speech->askForNewSubtitle(SpeechCheckSubject::ofComparison($request, $listingId))->log($this->resultHandler, __METHOD__);
        }
        $rows = $this->rows($listings, $ignoredAt, $trackReads, $compared);
        $this->keepAlertKinds($rows, $context, $unanswered);

        return $rows;
    }

    /**
     * Reads these rows as {@see self::readMissing()} does, for Read New Subtitles, and answers
     * the ids of the rows that wait for the tracks of a video to be extracted. Nobody waits on
     * these reads, so the extractions they start wait while a library scan runs, which
     * {@see EmbeddedTextCache::inBackground()} says. However many rows it is handed, such as those
     * of every video whose check against the audio ended, it reads them all, in parts of as many as
     * one request compares.
     *
     * @param list<NewSubtitleListing> $listings
     * @return list<int>
     */
    public function readRows(array $listings): array
    {
        $waiting = [];
        foreach (array_chunk($listings, SubtitleComparisonService::COMPARE_LIMIT) as $part) {
            foreach ($this->extractions->inBackground(fn(): array => $this->readMissing($part)) as $row) {
                if ($row->factsWaitVideo !== null) {
                    $waiting[] = $row->listing->id;
                }
            }
        }

        return $waiting;
    }

    /**
     * Asks for a check of each listing's subtitle against the speech of its video, for Check
     * Speech, and answers how many were asked. A subtitle with no video to listen to is left out.
     * A check that no person asked for, as the Bazarr hook's, leaves a subtitle checked or waiting
     * already as it is.
     *
     * @param list<NewSubtitleListing> $listings
     * @return Result<int>
     */
    public function askSpeech(array $listings, bool $byPerson = true): Result
    {
        $asked = 0;
        foreach (self::speechSubjects($this->comparisonRequests($listings, $this->context($listings))) as $subject) {
            $result = ($byPerson ? $this->speech->ask($subject) : $this->speech->askUnlessKept($subject))->log($this->resultHandler, __METHOD__);
            if ($result->isFailure()) {
                return Result::databaseFailure('Could not ask for a check against the audio')->withCause($result);
            }
            $asked++;
        }

        return Result::successWithInt($asked, '', LogLevel::Debug);
    }

    /**
     * The subject of a check against the speech of each listing that asks for a comparison, by
     * listing id.
     *
     * @param array<int, SubtitleComparisonRequest> $requests
     * @return array<int, SpeechCheckSubject>
     */
    private static function speechSubjects(array $requests): array
    {
        $subjects = [];
        foreach ($requests as $listingId => $request) {
            $subjects[$listingId] = SpeechCheckSubject::ofComparison($request, $listingId);
        }

        return $subjects;
    }

    /**
     * Keeps the kinds of alert of each row, with the subtitle hash and the time it was listed
     * that the row was read with. A row that waits for an extraction, or whose comparison has no
     * answer yet, stays owed, and the Alerts filter finds it by the alerts it shows meanwhile.
     *
     * @param list<NewSubtitlePageRow> $rows
     * @param Context $context
     * @param array<int, SubtitleComparisonRequest> $unanswered the requests with no answer, by listing id
     */
    private function keepAlertKinds(array $rows, array $context, array $unanswered): void
    {
        $kept = [];
        foreach ($rows as $row) {
            $hash = $context['rows'][$row->listing->id]['hash'] ?? '';
            if ($hash === '') {
                continue;
            }
            $kept[] = new NewSubtitleAlertRow($row->listing->id, $hash, $row->listing->listedAt, $row->alerts->kinds, $row->factsWaitVideo !== null || isset($unanswered[$row->listing->id]));
        }
        $this->alertKinds->save($kept, $this->facts->rulesKey())->log($this->resultHandler, __METHOD__);
    }

    /**
     * The comparison each listing's subtitle asks for, by listing id. A subtitle whose video is
     * not known, an image track, and a file whose cues Tabularr cannot read have nothing to
     * compare, so they ask for none.
     *
     * @param list<NewSubtitleListing> $listings
     * @param Context $context
     * @return array<int, SubtitleComparisonRequest>
     */
    private function comparisonRequests(array $listings, array $context): array
    {
        $requests = [];
        foreach ($listings as $listing) {
            $detail = $context['rows'][$listing->id] ?? ['contentKey' => '', 'videoId' => null];
            $videoId = $detail['videoId'];
            if ($detail['contentKey'] === '' || $videoId === null) {
                continue;
            }
            $video = $context['videos'][$videoId] ?? null;
            $stamp = SubtitleComparisonRequest::stamp($video['size'] ?? null, $video['mtime'] ?? null);
            $language = $this->languageOf($listing, $context)[0];
            if ($listing->isTrack()) {
                $track = self::trackSource($listing, $context);
                if ($track === null || !$track->format->isText()) {
                    continue;
                }
                $requests[$listing->id] = new SubtitleComparisonRequest($detail['contentKey'], $videoId, $stamp, $language, null, (int) $listing->trackNumber, $track->uniqueId);
            } elseif (CueListLoader::canRead(FileExtension::of($listing->filePath))) {
                $requests[$listing->id] = new SubtitleComparisonRequest($detail['contentKey'], $videoId, $stamp, $language, $listing->filePath);
            }
        }

        return $requests;
    }

    /**
     * Whether a track's own cues are read before its row says where they stop: when MediaInfo
     * read no length for a track that holds cues, or a length under half the video's.
     * MediaInfo's length runs from the first cue to the end of the last, so a short one can mean
     * a first cue that comes late as well as cues that stop early, and only the cues tell which.
     * A video whose length is unknown measures nothing, so its tracks are not read.
     *
     * @param int|null $lengthMs the length MediaInfo read for the track, or null
     * @param int|null $cues how many cues MediaInfo counted, or null
     * @param int|null $videoMs the video's length, or null when no scan has read it
     */
    public static function readsTrackCues(?int $lengthMs, ?int $cues, ?int $videoMs): bool
    {
        if ($cues === 0 || $videoMs === null || $videoMs <= 0) {
            return false;
        }

        return $lengthMs === null || $lengthMs <= 0 || $lengthMs * 2 < $videoMs;
    }

    /** Why the cleaner and the checks of the text have not run on a text track whose text is not read yet. */
    public const string TRACK_NOT_CLEANED = 'Tabularr has not read the text of this track yet, so the cleaner, the checks for long lines and text errors, and the language check have not run on it. It reads the text when it checks the track against the audio.';

    /**
     * Why the cleaner and the checks of the text have not run on a text track whose text Tabularr
     * failed to read from its video, and when New Subtitles reads it again, which it does for a
     * first failure of a track whose cues it reads once {@see SettingsRegistry::EMBEDDED_TEXT_FAILURE_RETRY_SECONDS}
     * have passed. The track's read is not one that waits for the check against the audio, so the
     * sentence of {@see self::TRACK_NOT_CLEANED} would be wrong.
     */
    public const string TRACK_READ_FAILED = 'Tabularr could not read the text of this track from the video, so the cleaner, the checks for long lines and text errors, and the language check have not run on it. ' . self::READS_AGAIN;

    /**
     * What the row of such a track says where it would say that its cues or its lines are not read
     * yet, as Read failed, because they wait for that read.
     */
    public const string TRACK_READ_FAILED_AGAIN = 'Tabularr could not read this track from the video. ' . self::READS_AGAIN;

    /** When New Subtitles reads a track again after a first failed read. */
    private const string READS_AGAIN = NameMark::OPEN . 'New Subtitles' . NameMark::CLOSE . ' reads it again once ' . (SettingsRegistry::EMBEDDED_TEXT_FAILURE_RETRY_SECONDS / 60) . ' minutes have passed since the read failed.';

    /** Why the cleaner and the checks of the text cannot run on a text track whose text no tool can extract. */
    public const string TRACK_UNREADABLE = 'Tabularr could not read the text of this track from the video, so the cleaner, the checks for long lines and text errors, and the language check cannot run on it.';

    /** Why nothing says where a track whose text no tool can extract ends, after the sentence that its cues could not be read. */
    private const string TRACK_NO_TEXT = 'No text could be read from this track of the video.';

    /** Why the cleaner and the checks of the text cannot run on an image track. */
    public const string IMAGE_NOT_CHECKED = 'This subtitle is made of pictures, so the cleaner, the checks for long lines and text errors, and the language check cannot run on it.';

    /**
     * The facts of a subtitle track inside a video, from what MediaInfo read for it, and the
     * cleaner says it did not run, because the text of the track is not read yet, or, for an
     * image track, because the track holds no text.
     *
     * A track MediaInfo counted no cue in holds no cues. Otherwise the facts need its length,
     * and a track without one is not read yet. MediaInfo's length runs from the first cue to the
     * end of the last, and MediaInfo reads no time for the first cue, so the facts start the
     * cues at the video's start. The last cue then ends no later than it really does, so a track
     * is never said to end late when it does not, and one whose first cue comes late in the video
     * could be said to stop earlier than it does, which is why a track whose length is under half
     * the video's has its own cues read, as {@see self::readsTrackCues()} says.
     *
     * @param int|null $lengthMs the length MediaInfo read, or null
     * @param int|null $cues how many cues MediaInfo counted, or null when it counted none
     * @param bool $image whether the track is made of pictures, such as PGS
     * @param bool $unreadable whether the text of the track cannot be read, as {@see self::textUnreadable()} says
     * @param bool $readFailed whether Tabularr's read of the track's text from its video failed
     */
    public static function trackFacts(?int $lengthMs, ?int $cues, bool $image = false, bool $unreadable = false, bool $readFailed = false): ?SubtitleContentFacts
    {
        $note = match (true) {
            $image       => self::IMAGE_NOT_CHECKED,
            $unreadable  => self::TRACK_UNREADABLE,
            $readFailed  => self::TRACK_READ_FAILED,
            default      => self::TRACK_NOT_CLEANED,
        };
        if ($cues === 0) {
            return new SubtitleContentFacts(0, null, null, null, $note, '');
        }

        if ($lengthMs === null || $lengthMs <= 0) {
            // Neither MediaInfo nor the track's own cues say where it ends, and nothing ever will.
            return $unreadable ? new SubtitleContentFacts(0, null, null, null, $note, self::TRACK_NO_TEXT) : null;
        }

        return new SubtitleContentFacts($cues ?? 1, 0, $lengthMs, null, $note, '');
    }

    /**
     * Whether the text of a listed track cannot be read, because its comparison ended and read no
     * line of it. No tool could extract the video's tracks, or the track holds no text.
     */
    private static function textUnreadable(NewSubtitleListing $listing, ?SubtitleComparison $comparison): bool
    {
        return $listing->isTrack() && $comparison !== null && $comparison->readNoLines();
    }

    /**
     * The key a subtitle's facts and its comparison are kept by: its content hash, or, for a
     * subtitle file whose size or modified time is not what the library holds, the hash with the
     * file's size and time now, because another program rewrote it and the hash is of its old
     * text until the next scan. A track, a file the library holds no time for, and a file that
     * cannot be looked at keep the hash.
     *
     * @param array{hash: string, videoId: int|null, path: string, stamp: string} $row
     */
    public static function contentKey(array $row): string
    {
        if ($row['hash'] === '' || $row['stamp'] === '' || $row['path'] === '') {
            return $row['hash'];
        }
        $now = SubtitleComparisonService::fileStamp($row['path']);

        return $now === SubtitleComparisonService::GONE || $now === $row['stamp'] ? $row['hash'] : SubtitleContentFactsService::versionKey($row['hash'], $now);
    }

    /**
     * @param list<NewSubtitleListing> $listings
     * @return Context
     */
    private function context(array $listings): array
    {
        $ids = array_map(static fn(NewSubtitleListing $listing): int => $listing->id, $listings);
        $rows = $this->details->rows($ids, $this->videoExtensions())->log($this->resultHandler, __METHOD__);
        $rowsById = array_map(
            static fn(array $row): array => [...$row, 'contentKey' => self::contentKey($row)],
            $rows->isSuccess() ? $rows->getValue() : [],
        );
        $videoIds = array_values(array_filter(array_column($rowsById, 'videoId'), static fn(?int $id): bool => $id !== null));
        $videos = $this->details->videos($videoIds, $this->videoExtensions())->log($this->resultHandler, __METHOD__);
        $episodes = $this->inventoryRepository->findEpisodes(array_map(static fn(NewSubtitleListing $listing): int => $listing->mediaFileId, $listings))->log($this->resultHandler, __METHOD__);
        $trackVideos = array_values(array_unique(array_map(
            static fn(NewSubtitleListing $listing): int => $listing->mediaFileId,
            array_filter($listings, static fn(NewSubtitleListing $listing): bool => $listing->isTrack()),
        )));
        $tracks = $trackVideos === [] ? null : $this->inventory->tracksOf($trackVideos)->log($this->resultHandler, __METHOD__);
        $trackReadings = $this->details->trackReadings($trackVideos)->log($this->resultHandler, __METHOD__);

        return [
            'rows' => $rowsById,
            'videos' => $videos->isSuccess() ? $videos->getValue() : [],
            'episodes' => $episodes->isSuccess() ? $episodes->getValue() : [],
            'tracks' => $tracks !== null && $tracks->isSuccess() ? $tracks->getValue() : [],
            'trackReadings' => $trackReadings->isSuccess() ? $trackReadings->getValue() : [],
        ];
    }

    /**
     * @param Context $context
     * @param array<string, SubtitleContentFacts> $known
     * @param array<string, EmbeddedTrackCueRead> $trackReads
     * @param SubtitleComparison|null $comparison how the subtitle's timing compares, or null when it asks for no comparison
     * @param int|null $comparedVideo the video the comparison belongs to
     */
    private function row(NewSubtitleListing $listing, array $context, array $known, ?string $ignoredAt, array $trackReads, ?SubtitleComparison $comparison, ?int $comparedVideo, ?SubtitleDownloadRecord $download = null, ?SubtitleManagerRequest $managerRequest = null, bool $asksManager = false, string $refusal = '', ?SpeechCheckRow $speech = null, SpeechCheckSetting $speechSetting = SpeechCheckSetting::EveryNewSubtitle): NewSubtitlePageRow
    {
        $detail = $context['rows'][$listing->id] ?? ['hash' => '', 'videoId' => null];
        $video = $detail['videoId'] === null ? null : ($context['videos'][$detail['videoId']] ?? null);
        $episode = SubtitleInventoryRepository::titleOf($context['episodes'][$listing->mediaFileId] ?? []);

        [$languageCode, $language, $forced, $default, $hearingImpaired, $commentary, $trackTitle, $trackKey] = $this->languageOf($listing, $context);

        $content = $known[$detail['contentKey'] ?? ''] ?? null;
        $waitsFor = '';
        $waitsForVideo = null;
        $unreadable = false;
        $readFailed = '';
        if ($listing->isTrack()) {
            $reading = $context['trackReadings'][$listing->mediaFileId][(int) $listing->trackNumber] ?? ['lengthMs' => null, 'cues' => null];
            $read = $trackReads[$detail['hash']] ?? null;
            $readsCues = $this->readsCuesOf($listing, $context);
            // A read of its cues that runs now, as after a person had the video tried again, may still
            // find the text that an earlier comparison could not read.
            $unreadable = $content === null && !($readsCues && $read?->pending === true) && self::textUnreadable($listing, $comparison);
            $measured = self::trackFacts($reading['lengthMs'], $reading['cues'], self::trackSource($listing, $context)?->format->isText() === false, $unreadable);
            if ($unreadable || !$readsCues) {
                // The facts of its text, once read from its extracted video, or MediaInfo's until then.
                $content ??= $measured;
            } elseif ($content === null && $read !== null && $read->failedToRead()) {
                // The failed read is carried into the facts, so the row says the read failed and when it
                // comes again rather than that it waits.
                $content = self::trackFacts($reading['lengthMs'], $reading['cues'], self::trackSource($listing, $context)?->format->isText() === false, readFailed: true);
                $readFailed = self::TRACK_READ_FAILED_AGAIN;
            } elseif ($content === null && $read !== null && $read->pending) {
                $waitsFor = $this->mercure->subscribeUrl([MercureTopics::embeddedText($listing->mediaFileId)]);
                $waitsForVideo = $listing->mediaFileId;
            }
        }
        if ($waitsFor === '' && $comparison !== null && $comparison->status->waitsForExtraction() && $comparedVideo !== null) {
            $waitsFor = $this->mercure->subscribeUrl([MercureTopics::embeddedText($comparedVideo)]);
            $waitsForVideo = $comparedVideo;
        }
        // A movie's video that nothing gives a quality or a resolution is named by its file name, and
        // its row is drawn again when MediaInfo's read of the video is stored.
        $namedByFile = $video !== null && NewSubtitleRowText::episode($listing) === ''
            && NewSubtitleRowText::release($video['quality'], $video['resolution']) === '' && $video['fileName'] !== '';
        // A check against the audio that has run, whatever it found, answers what a comparison
        // that is not sure leaves open, so the row says nothing of such a comparison.
        $audioChecked = $speech !== null && $speech->check->kind() !== SpeechCheckKind::Waiting;
        // Fix repairs a text it cannot tell the language of by the language its file's name claims,
        // so the row keeps the text errors Fix would repair in a file of this name. A track is
        // fixed as a copy named with its language tag, as Fix Embedded Subtitles names it.
        $content = $content?->forName(OcrMisreadings::listLanguage($this->repairNames->languageOf(
            $listing->isTrack() ? 'video_track' . (int) $listing->trackNumber . '_[' . $languageCode . '].srt' : $listing->fileName,
        )));
        $facts = SubtitleRowFacts::describe($content, $video['lengthMs'] ?? null, $video['fps'] ?? null, SubtitleLineCoverage::runsTheWholeVideo($forced, $trackTitle), $comparison, $this->textLanguage($content, $languageCode), $readFailed, $audioChecked);
        $alerts = NewSubtitleAlerts::of($listing->reason, $facts, $speech?->check, $speechSetting, $comparedVideo !== null && !$unreadable, $video !== null);
        // Whether the timing of the subtitle is in question: a comparison found it off, or could
        // not say, or had nothing to compare with. Such a row also links to the setting that
        // checks every new subtitle by itself, until a check is kept.
        $timingInQuestion = $comparedVideo !== null && $speech === null
            && (($alerts->kinds & NewSubtitleAlertKind::Timing->bit()) !== 0
                || in_array($comparison?->status, [SubtitleComparisonStatus::Unsure, SubtitleComparisonStatus::NoReference], true));

        return new NewSubtitlePageRow(
            listing: $listing,
            status: $ignoredAt !== null ? NewSubtitlesView::Ignored : ($listing->isWaiting() ? NewSubtitlesView::Waiting : NewSubtitlesView::Checked),
            episodeTitle: $episode,
            languageCode: $languageCode,
            languageName: $languageCode === '' ? '' : $this->languages->displayName($language !== '' ? $language : $languageCode),
            forced: $forced,
            default: $default,
            hearingImpaired: $hearingImpaired,
            trackTitle: $trackTitle,
            trackKey: $trackKey,
            alerts: $alerts,
            ignoredAt: $ignoredAt,
            videoId: $detail['videoId'],
            commentary: $commentary,
            factsWaitUrl: $waitsFor,
            factsWaitVideo: $waitsForVideo,
            download: $download,
            request: $managerRequest,
            asksManager: $asksManager,
            refusal: $refusal,
            videoFileName: $video['fileName'] ?? '',
            videoEdition: trim((string) ($video['edition'] ?? '')),
            videoRelease: NewSubtitleRowText::release($video['quality'] ?? null, $video['resolution'] ?? null, $video['group'] ?? null, $video['codec'] ?? null, $namedByFile ? $video['fileName'] : ''),
            videoNamedByFile: $namedByFile,
            labelWaitUrl: $namedByFile ? $this->mercure->subscribeUrl([MercureTopics::mediaInfoRead()]) : '',
            speech: $speech?->check,
            // Any row the audio has not checked offers the check, because its green check waits for it.
            offersSpeechCheck: $comparedVideo !== null && $speech === null && !$unreadable,
            speechHint: $timingInQuestion && $speechSetting !== SpeechCheckSetting::EveryNewSubtitle
                && ($comparison?->status !== SubtitleComparisonStatus::NoReference || ($alerts->kinds & NewSubtitleAlertKind::Timing->bit()) !== 0),
            fileLanguages: $this->languagesOfVobSub($listing, $languageCode),
        );
    }

    /**
     * How the language the subtitle's text reads as compares with its tag, under the rule of the
     * task that checks subtitle languages, or null when its text was not read, as for an image
     * subtitle or a track whose cues are measured from MediaInfo alone.
     */
    private function textLanguage(?SubtitleContentFacts $content, string $languageCode): ?SubtitleTextLanguage
    {
        $detection = $content?->language;
        if ($detection === null) {
            return null;
        }
        $name = fn(string $iso2): string => $this->languages->getNameFromIso2($iso2) ?? $iso2;

        return SubtitleTextLanguage::of(
            $this->languageTags->checkDetection($detection, $languageCode),
            fn(string $tag): string => ($iso2 = $this->languages->normalizeToIso2($tag)) !== null ? $name($iso2) : $tag,
            $name,
        );
    }

    /**
     * The subtitle's language and flags as Edit Subtitles reads them: a track's from its video's
     * MediaInfo, and a file's from its name. A track MediaInfo no longer lists has none.
     *
     * @param Context $context
     * @return array{string, string, bool, bool, bool, bool, string, string} the language code, the language, forced, default, hearing impaired, commentary, the track's title, and the track's key
     */
    private function languageOf(NewSubtitleListing $listing, array $context): array
    {
        $track = self::trackSource($listing, $context);
        if ($track !== null) {
            return [$track->languageCode, $track->language, $track->forced, $track->default, $track->hearingImpaired, $track->commentary, $track->title, $track->key()];
        }
        if ($listing->isTrack()) {
            return ['', '', false, false, false, false, '', ''];
        }
        $detail = $context['rows'][$listing->id] ?? ['hash' => '', 'videoId' => null];
        $video = $detail['videoId'] === null ? null : ($context['videos'][$detail['videoId']] ?? null);
        $stem = $video === null ? null : pathinfo($video['fileName'], PATHINFO_FILENAME);
        $tags = $this->names->parse($listing->fileName, $stem);

        return [$tags->languageCode, $tags->language, $tags->forced, $tags->default, $tags->hearingImpaired, $tags->commentary, '', ''];
    }

    /**
     * The name of each language of a VobSub file that goes by its own languages, by lowercase code,
     * as the row in the database holds them, or none for a subtitle that goes by its name.
     *
     * @return array<string, string>
     */
    private function languagesOfVobSub(NewSubtitleListing $listing, string $nameCode): array
    {
        $codes = array_map(strtolower(...), $listing->languages());
        if ($listing->isTrack() || $codes === [$nameCode] || strtolower(FileExtension::of($listing->fileName)) !== 'idx') {
            return [];
        }

        return array_combine($codes, array_map($this->languages->displayName(...), $codes));
    }

    /**
     * Whether this listing is a track whose own cues are read, as {@see self::readsTrackCues()} says.
     *
     * @param Context $context
     */
    private function readsCuesOf(NewSubtitleListing $listing, array $context): bool
    {
        if (!$listing->isTrack()) {
            return false;
        }
        $detail = $context['rows'][$listing->id] ?? ['hash' => '', 'videoId' => null];
        $video = $detail['videoId'] === null ? null : ($context['videos'][$detail['videoId']] ?? null);
        $reading = $context['trackReadings'][$listing->mediaFileId][(int) $listing->trackNumber] ?? ['lengthMs' => null, 'cues' => null];

        return self::readsTrackCues($reading['lengthMs'], $reading['cues'], $video['lengthMs'] ?? null);
    }

    /**
     * The track a listing names, as Edit Subtitles reads it from the video's MediaInfo, or null
     * for a subtitle file or a track MediaInfo no longer lists.
     *
     * @param Context $context
     */
    private static function trackSource(NewSubtitleListing $listing, array $context): ?SubtitleSource
    {
        if (!$listing->isTrack()) {
            return null;
        }
        foreach ($context['tracks'][$listing->mediaFileId] ?? [] as $track) {
            if ($track->streamOrder === $listing->trackNumber) {
                return $track;
            }
        }

        return null;
    }

    /** @return list<string> */
    private function videoExtensions(): array
    {
        return array_values(array_map(strtolower(...), $this->extensionGroups->getMergedGroups()['video'] ?? []));
    }
}
