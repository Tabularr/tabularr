<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Facts;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Analysis\Embedded\EmbeddedSubtitleAnalysis;
use App\MediaProcessing\Subtitles\Analysis\Embedded\EmbeddedSubtitleAnalysisService;
use App\MediaProcessing\Subtitles\Cues\CueListLoader;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextCache;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextLookup;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextState;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryService;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckKind;
use App\MediaProcessing\Subtitles\Speech\SpeechChecks;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSetting;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSubject;
use App\MediaProcessing\Subtitles\Timing\DialogueCues;
use App\MediaProcessing\Subtitles\Timing\SubtitleTimingComparison;

/**
 * Compares a new subtitle with a subtitle track inside its video, which New Subtitles and Edit
 * Subtitles' strip show, and keeps the answer so the page never reads a file while it draws.
 *
 * The subtitle compared with, the reference, is always a {@see SubtitleReferenceTrack}: a text
 * track inside the video, never a subtitle file beside it, whatever a check found of that file,
 * because nobody knows whether another file is any good. The service reads the tracks from the
 * video's stored MediaInfo and never lists the video's folder, so it does not even learn which
 * other files are there.
 *
 * A track can be out of sync with the audio too, and two subtitles that are off by the same amount
 * line up with each other, so the timing is compared only with a track whose own check against the
 * speech found it in sync. {@see SpeechChecks} keeps that check, which reads the video's speech once for
 * all its subtitles. While Check New Subtitles Against the Audio is For Every New Subtitle, a track
 * not checked yet is asked for, and it is passed over meanwhile. The end of any check of the video
 * deletes the video's answers through {@see SubtitleComparisonRepository::deleteOfVideo()}, so the
 * subtitle is compared again when a track becomes a reference or stops being one.
 *
 * A track whose text Tabularr has already extracted comes first, because Edit Tracks' analysis
 * keeps each of its lines and nothing is read again. Only when none of those gives a sure answer is
 * a track not extracted yet tried. Its extraction reads the whole video once for every track, which
 * takes seconds for an episode and minutes for a large film over a network share, so it runs in a
 * detached worker through {@see EmbeddedTextCache}, and the row says it waits until the worker
 * publishes the extraction's end and the page asks again. Within each of the two, a track in the
 * subtitle's language comes first, because lines with the same text pair far more surely than lines
 * that only start together, then one that is neither forced nor for the hearing impaired, then the
 * one with the most lines. A track with so few lines beside the subtitle that it may be a forced
 * one answers only when the subtitle lines up with it, because it holds only signs and foreign
 * speech, and having too few lines in common with it says nothing about the subtitle's timing. Up
 * to {@see MAX_REFERENCES} tracks are tried until one gives a sure answer.
 *
 * A video with no reference answers that it has none, and the subtitle's own check against the
 * speech decides. An answer is kept until the subtitle or the video changes, or until a check of
 * one of the video's subtitles ends. A read that failed, such as one of a drive that did not
 * answer, is not kept as an answer, so the subtitle is still owed its comparison. A video whose
 * tracks cannot be extracted however often it is read is settled instead, as one with no reference.
 *
 * It is non-final so a test of the page can answer for it.
 */
class SubtitleComparisonService
{
    /** Raise this when the comparison or its words change, so every kept answer is compared again. */
    public const string RULES_KEY = '7';

    /** The most subtitles one request compares, so the page's request answers within a few seconds. */
    public const int COMPARE_LIMIT = 20;

    /** The most tracks of one kind, extracted or not, that one subtitle is compared with. */
    public const int MAX_REFERENCES = 3;

    /** How many times one call compares a subtitle whose references change while it compares, before it leaves the subtitle owed. */
    private const int COMPARE_ATTEMPTS = 3;

    /** The stamp of a subtitle file that cannot be looked at. */
    public const string GONE = 'gone';

    public function __construct(
        private readonly SubtitleComparisonRepository $repository,
        private readonly SubtitleInventoryService $inventory,
        private readonly EmbeddedSubtitleAnalysisService $analysisService,
        private readonly EmbeddedTextCache $extractions,
        private readonly CueListLoader $cueLoader,
        private readonly LanguageUtils $languages,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly SpeechChecks $speech,
    ) {}

    /**
     * The kept answers of these subtitles that are still current, by
     * {@see SubtitleComparisonRequest::key()}. A read that fails answers none, so the rows say they
     * are not read yet rather than fail.
     *
     * @param list<SubtitleComparisonRequest> $requests
     * @return array<string, SubtitleComparison>
     */
    public function known(array $requests): array
    {
        if ($requests === []) {
            return [];
        }
        $found = $this->repository->find($requests, self::RULES_KEY)->log($this->resultHandler, __METHOD__);

        return $found->isSuccess() ? $found->getValue() : [];
    }

    /**
     * What each of these subtitles with no kept answer says until it has one, by
     * {@see SubtitleComparisonRequest::key()}: that its timing check waits when its video holds a
     * track to compare with, and otherwise only that its lines are not counted yet, because no
     * timing check is coming. It reads the database and no file.
     *
     * @param list<SubtitleComparisonRequest> $requests
     * @return array<string, SubtitleComparison>
     */
    public function unanswered(array $requests): array
    {
        if ($requests === []) {
            return [];
        }
        $tracks = $this->inventory->tracksOf(array_values(array_unique(array_map(static fn(SubtitleComparisonRequest $request): int => $request->videoId, $requests))))
            ->log($this->resultHandler, __METHOD__);
        $tracksByVideo = $tracks->isSuccess() ? $tracks->getValue() : [];
        $answers = [];
        foreach ($requests as $request) {
            $references = $this->inSync($request, self::referencesAmong($request, $tracksByVideo[$request->videoId] ?? []), false) ?? [];
            $answers[$request->key()] = self::unfinished($references);
        }

        return $answers;
    }

    /**
     * A subtitle file's size and modified time as one value, or {@see GONE} when the file cannot
     * be looked at. The look is made fresh, because a long-lived worker would otherwise answer
     * from what PHP remembers of an earlier look. The path is spelled for PHP's long paths, so a
     * subtitle on a Windows share past MAX_PATH is not taken for gone.
     */
    public static function fileStamp(string $path): string
    {
        clearstatcache(true, WindowsLongPath::forPhp($path));
        $size = @filesize(WindowsLongPath::forPhp($path));
        $mtime = @filemtime(WindowsLongPath::forPhp($path));

        return $size === false || $mtime === false ? self::GONE : $size . ':' . $mtime;
    }

    /**
     * Compares one subtitle and keeps a settled answer. While the video's tracks are extracted for
     * it, and when a read failed, such as one of a drive that did not answer, it answers one that is
     * not settled and keeps nothing. A subtitle whose text holds no lines to read, such as a
     * blank track, is settled with no reference and no lines counted, and so is a track of a video
     * whose tracks cannot be extracted, as {@see EmbeddedTextLookup::$lasting} tells, because another
     * read of the same video would end the same way.
     */
    public function compare(SubtitleComparisonRequest $request, int $comparedAt): SubtitleComparison
    {
        return $this->compareWithin($request, $comparedAt, self::COMPARE_ATTEMPTS);
    }

    private function compareWithin(SubtitleComparisonRequest $request, int $comparedAt, int $attempts): SubtitleComparison
    {
        $read = $this->inventory->tracksOf([$request->videoId])->log($this->resultHandler, __METHOD__);
        $tracks = $read->isSuccess() ? ($read->getValue()[$request->videoId] ?? null) : null;
        if ($tracks === null) {
            return SubtitleComparison::uncounted();
        }
        $candidates = self::referencesAmong($request, $tracks);
        $references = $this->inSync($request, $candidates, $this->speech->setting() === SpeechCheckSetting::EveryNewSubtitle);
        if ($references === null) {
            return SubtitleComparison::uncounted();
        }
        usort($references, fn(SubtitleReferenceTrack $a, SubtitleReferenceTrack $b): int => $this->rank($request, $a->track) <=> $this->rank($request, $b->track));
        // A track's path is its video's, so a video with no track has nothing to look up there.
        $videoPath = $tracks === [] ? '' : $tracks[0]->path;
        $analysisByTrack = $tracks === [] ? [] : $this->analysisService->ready($request->videoId, $videoPath);

        if ($request->isTrack()) {
            $subject = $analysisByTrack[$request->trackKey()] ?? null;
            if ($subject === null) {
                if ($tracks === []) {
                    return SubtitleComparison::uncounted();
                }
                $lookup = $this->extractions->lookup($request->videoId, $videoPath, retriesLasting: false);
                if ($lookup->state === EmbeddedTextState::Pending) {
                    return $references === [] ? SubtitleComparison::counting() : SubtitleComparison::waiting($this->name($references[0], $tracks));
                }
                if ($lookup->manifest === null && !$lookup->lasting) {
                    return self::unfinished($references);
                }
                $analysisByTrack = $lookup->manifest === null ? $analysisByTrack : $this->analysisService->analyze($lookup->manifest, $analysisByTrack);
                $subject = $analysisByTrack[$request->trackKey()] ?? null;
            }
            $lines = $subject === null || !$subject->readableText || $subject->blank ? null : $subject->dialogue;
        } else {
            $cues = $this->cueLoader->fromPath((string) $request->filePath);
            if ($cues->isFailure()) {
                $this->logger->verbose(NameMark::fromStars('*New Subtitles* could not read ') . LogText::path((string) $request->filePath) . ' to compare timing: ' . $cues->getMessage(), LogCategory::forClass(self::class));
                if ($cues->isFileSystemFailure()) {
                    return self::unfinished($references);
                }
            }
            $lines = $cues->isFailure() ? null : DialogueCues::of($cues->getValue());
        }
        if ($lines === null) {
            $unreadable = SubtitleComparison::noReference($comparedAt);
            $this->repository->save($request, self::RULES_KEY, $unreadable)->log($this->resultHandler, __METHOD__);

            return $unreadable;
        }

        $comparison = $this->withReferences($request->videoId, $tracks, $references, $videoPath, $lines, $analysisByTrack, $comparedAt);
        $comparison = $comparison->withLines($this->lineCounts($request, $candidates, $lines, $comparison, $analysisByTrack));
        if (!$comparison->status->isSettled()) {
            return $comparison;
        }
        $this->repository->save($request, self::RULES_KEY, $comparison)->log($this->resultHandler, __METHOD__);
        // A check of a track can end while this compares. Its end deletes the video's answers, so an
        // answer saved after that delete would stay although the references are others now. The
        // check is stored before the delete, so reading the checks again after the save finds it.
        $inSyncNow = $this->inSync($request, $candidates, false);
        if ($inSyncNow !== null && self::keysOf($inSyncNow) === self::keysOf($references)) {
            return $comparison;
        }
        if ($inSyncNow !== null && $attempts > 1) {
            return $this->compareWithin($request, $comparedAt, $attempts - 1);
        }
        // The checks could not be read again, or they changed each time, so the answer may rest on a
        // track that is no reference any more. It is not kept, and the subtitle is compared later.
        $this->repository->forget($request)->log($this->resultHandler, __METHOD__);

        return self::unfinished($inSyncNow ?? $references);
    }

    /**
     * What a subtitle with no answer yet says: that its timing check waits when it has a track to
     * be compared with, and otherwise only that its lines are not counted.
     *
     * @param list<SubtitleReferenceTrack> $references the tracks a check found in sync
     */
    private static function unfinished(array $references): SubtitleComparison
    {
        return $references === [] ? SubtitleComparison::uncounted() : SubtitleComparison::pending();
    }

    /**
     * The answer of the first reference that gives a sure one, in the order the class says.
     *
     * @param list<SubtitleSource> $tracks every track of the video, which the name of a reference is told apart from
     * @param list<SubtitleReferenceTrack> $references the tracks a check found in sync, the one to try first at the front
     * @param list<array{start: int, end: int, text: string}> $lines
     * @param array<string, EmbeddedSubtitleAnalysis> $analysisByTrack the analysis of each track at hand, to which it adds each track of an extraction it reads
     */
    private function withReferences(int $videoId, array $tracks, array $references, string $videoPath, array $lines, array &$analysisByTrack, int $now): SubtitleComparison
    {
        $extracted = array_values(array_filter($references, static fn(SubtitleReferenceTrack $reference): bool => isset($analysisByTrack[$reference->analysisKey()])));
        $unextracted = array_values(array_filter($references, static fn(SubtitleReferenceTrack $reference): bool => !isset($analysisByTrack[$reference->analysisKey()])));

        $unsure = null;
        $answer = $this->firstSure($extracted, $tracks, $lines, $analysisByTrack, $now, $unsure);
        if ($answer !== null) {
            return $answer;
        }
        if ($unextracted === []) {
            return $unsure ?? SubtitleComparison::noReference($now);
        }
        $lookup = $this->extractions->lookup($videoId, $videoPath, retriesLasting: false);
        if ($lookup->state === EmbeddedTextState::Pending) {
            return SubtitleComparison::waiting($this->name($unextracted[0], $tracks));
        }
        if ($lookup->manifest === null) {
            $this->logger->verbose(NameMark::fromStars('*New Subtitles* could not extract the subtitles of ') . LogText::path($videoPath) . ' to compare timing: ' . $lookup->reason, LogCategory::forClass(self::class));

            return $lookup->lasting ? $unsure ?? SubtitleComparison::noReference($now) : SubtitleComparison::pending();
        }
        $analysisByTrack = $this->analysisService->analyze($lookup->manifest, $analysisByTrack);

        return $this->firstSure($unextracted, $tracks, $lines, $analysisByTrack, $now, $unsure) ?? $unsure ?? SubtitleComparison::noReference($now);
    }

    /**
     * The first sure answer among at most {@see MAX_REFERENCES} of these references, or null when
     * none is sure. `$unsure` takes the first answer that is not.
     *
     * @param list<SubtitleReferenceTrack> $references
     * @param list<SubtitleSource> $tracks
     * @param list<array{start: int, end: int, text: string}> $lines
     * @param array<string, EmbeddedSubtitleAnalysis> $analysisByTrack
     */
    private function firstSure(array $references, array $tracks, array $lines, array $analysisByTrack, int $now, ?SubtitleComparison &$unsure): ?SubtitleComparison
    {
        $tried = 0;
        foreach ($references as $reference) {
            if ($tried >= self::MAX_REFERENCES) {
                break;
            }
            $analysis = $analysisByTrack[$reference->analysisKey()] ?? null;
            $theirs = $analysis === null ? [] : self::linesOf($analysis);
            if ($theirs === []) {
                continue;
            }
            $comparison = SubtitleComparison::of(SubtitleTimingComparison::compare($lines, $theirs), $this->name($reference, $tracks), $reference->key(), $now);
            if ($comparison->status === SubtitleComparisonStatus::Found) {
                return $comparison;
            }
            if (self::mayBeForcedBeside($theirs, $lines)) {
                continue;
            }
            $tried++;
            $unsure ??= $comparison;
        }

        return null;
    }

    /**
     * What the comparison counts of the subtitle's lines beside the tracks in its language, from
     * what it has at hand and reading no video: the subtitle's spoken lines, the most spoken lines of
     * such a track that is not marked as one of some lines, and the stretches where the subtitle has
     * no lines while the track it lined up with, when that one is in its language, has many.
     *
     * The most spoken lines come from any of the tracks, whatever its check against the speech found
     * or whether it ran, because a count of lines does not read when they show. The stretches compare
     * times, so they come only from the reference the comparison found, which a check found in sync.
     * A track counts only when its lines are at hand, which Edit Tracks' analysis holds once its video
     * is extracted. One not extracted yet is left out rather than extracted for this, so the subtitle
     * is then judged by its lines a minute.
     *
     * @param list<SubtitleReferenceTrack> $tracks
     * @param list<array{start: int, end: int, text: string}> $lines
     * @param array<string, EmbeddedSubtitleAnalysis> $analysisByTrack
     */
    private function lineCounts(SubtitleComparisonRequest $request, array $tracks, array $lines, SubtitleComparison $comparison, array $analysisByTrack): SubtitleLineCounts
    {
        $most = null;
        $gaps = [];
        foreach ($tracks as $track) {
            $analysis = $analysisByTrack[$track->analysisKey()] ?? null;
            $theirs = $analysis === null ? [] : self::linesOf($analysis);
            if ($theirs === [] || $request->languageCode === '' || !$this->sameLanguage($request->languageCode, $track->track->languageCode)) {
                continue;
            }
            if (SubtitleLineCoverage::runsTheWholeVideo($track->track->forced, $track->track->title)) {
                $most = max($most ?? 0, self::distinct($theirs));
            }
            $match = $comparison->match;
            if ($comparison->status === SubtitleComparisonStatus::Found && $match !== null && $comparison->referenceKey === $track->key()) {
                $factor = $match->speed->factor(1.0);
                $moved = array_map(static fn(array $line): array => [
                    'start' => (int) round(($line['start'] - $match->offsetMs) / $factor),
                    'end' => (int) round(($line['end'] - $match->offsetMs) / $factor),
                ], $theirs);
                $gaps = SubtitleLineGaps::find($lines, $moved);
            }
        }

        return new SubtitleLineCounts(self::distinct($lines), $most, $gaps);
    }

    /**
     * How many spoken lines say a text of their own, so a line that a typeset subtitle draws again
     * on every frame counts once.
     *
     * @param list<array{start: int, end: int, text: string}> $lines
     */
    private static function distinct(array $lines): int
    {
        return count(array_unique(array_column($lines, 'text')));
    }

    /**
     * Whether a reference has so few spoken lines beside the subtitle that it may be a forced
     * subtitle, as {@see SubtitleLineCoverage::mayBeForced()} says of a subtitle beside its track.
     * Such a reference holds only signs and foreign speech, so an answer other than the subtitle
     * lining up with it is no answer about the subtitle: it is not kept, and the reference does not
     * count toward the {@see MAX_REFERENCES} tried. A subtitle that does line up with it is in sync
     * with it, as the corpus shows.
     *
     * @param list<array{start: int, end: int, text: string}> $reference
     * @param list<array{start: int, end: int, text: string}> $lines
     */
    private static function mayBeForcedBeside(array $reference, array $lines): bool
    {
        return SubtitleLineCoverage::mayBeForced(new SubtitleLineCounts(self::distinct($reference), self::distinct($lines)), null);
    }

    /**
     * The tracks of the video that another subtitle of it may be compared with, without the
     * subtitle itself.
     *
     * @param list<SubtitleSource> $tracks
     * @return list<SubtitleReferenceTrack>
     */
    private static function referencesAmong(SubtitleComparisonRequest $request, array $tracks): array
    {
        $references = [];
        foreach ($tracks as $track) {
            $reference = SubtitleReferenceTrack::of($track);
            if ($reference !== null && !($request->isTrack() && $reference->analysisKey() === $request->trackKey())) {
                $references[] = $reference;
            }
        }

        return $references;
    }

    /**
     * The tracks among these that a check against the speech found in sync, in their order. With
     * `$asks`, a track not checked yet is asked for, and is passed over meanwhile. None of this
     * reads the video.
     *
     * @param list<SubtitleReferenceTrack> $references
     * @return list<SubtitleReferenceTrack>|null null when the kept checks could not be read
     */
    private function inSync(SubtitleComparisonRequest $request, array $references, bool $asks): ?array
    {
        if ($references === []) {
            return [];
        }
        $subjects = array_map(static fn(SubtitleReferenceTrack $reference): SpeechCheckSubject => new SpeechCheckSubject(
            $request->videoId,
            $request->videoStamp,
            $reference->track->languageCode,
            null,
            '',
            $reference->track->streamOrder ?? -1,
            $reference->track->uniqueId,
        ), $references);
        $found = $this->speech->find($subjects)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return null;
        }
        $known = $found->getValue();
        $kept = [];
        foreach ($references as $i => $reference) {
            $check = ($known[$subjects[$i]->key()] ?? null)?->check;
            if ($check === null && $asks) {
                $this->speech->askUnlessKept($subjects[$i])->log($this->resultHandler, __METHOD__);
            }
            if ($check?->kind() === SpeechCheckKind::InSync) {
                $kept[] = $reference;
            }
        }

        return $kept;
    }

    /**
     * @param list<SubtitleReferenceTrack> $references
     * @return list<string>
     */
    private static function keysOf(array $references): array
    {
        $keys = array_map(static fn(SubtitleReferenceTrack $reference): string => $reference->key(), $references);
        sort($keys);

        return $keys;
    }

    /**
     * The spoken lines a track's analysis holds. A blank track or a track whose text cannot be read
     * holds none.
     *
     * @return list<array{start: int, end: int, text: string}>
     */
    private static function linesOf(EmbeddedSubtitleAnalysis $analysis): array
    {
        return $analysis->readableText && !$analysis->blank ? $analysis->dialogue : [];
    }

    /**
     * Where a track sorts among the references: the subtitle's own language first, then one that
     * is neither forced nor for the hearing impaired, then the most lines.
     *
     * @return array{int, int, int}
     */
    private function rank(SubtitleComparisonRequest $request, SubtitleSource $track): array
    {
        $same = $request->languageCode !== '' && $this->sameLanguage($request->languageCode, $track->languageCode);

        return [$same ? 0 : 1, ($track->forced ? 1 : 0) + ($track->hearingImpaired ? 1 : 0), -($track->cueCount ?? 0)];
    }

    private function sameLanguage(string $one, string $other): bool
    {
        $first = $this->languages->normalizeToIso2($one) ?? strtolower($one);
        $second = $this->languages->normalizeToIso2($other) ?? strtolower($other);

        return $first !== '' && $first === $second;
    }

    /**
     * The reference as a sentence names it, such as "the English subtitle inside the video". A
     * track that shares its language with another text track is named by its number as well, and so
     * is one with no language.
     *
     * @param list<SubtitleSource> $tracks
     */
    private function name(SubtitleReferenceTrack $reference, array $tracks): string
    {
        $track = $reference->track;
        $number = (string) ($track->streamOrder ?? 0);
        if ($track->languageCode === '') {
            return 'the subtitle in track ' . $number . ' inside the video';
        }
        $language = $this->languages->displayName($track->language !== '' ? $track->language : $track->languageCode);
        $sameLanguage = array_filter($tracks, fn(SubtitleSource $other): bool => $other->format->isText() && $this->sameLanguage($other->languageCode, $track->languageCode));

        return count($sameLanguage) > 1 ? 'the ' . $language . ' subtitle in track ' . $number . ' inside the video' : 'the ' . $language . ' subtitle inside the video';
    }
}
