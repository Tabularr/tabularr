<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Facts;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Analysis\Embedded\EmbeddedSubtitleAnalysis;
use App\MediaProcessing\Subtitles\Analysis\Embedded\EmbeddedSubtitleAnalysisService;
use App\MediaProcessing\Subtitles\Cues\CueListLoader;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextCache;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextState;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryService;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckKind;
use App\MediaProcessing\Subtitles\Speech\SpeechChecks;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSetting;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSubject;
use App\MediaProcessing\Subtitles\Timing\DialogueCues;
use App\MediaProcessing\Subtitles\Timing\SubtitleTimingComparison;

/**
 * Compares a new subtitle's timing with another subtitle of its video, which New Subtitles and
 * Edit Subtitles' strip show, and keeps the answer so the page never reads a file while it draws.
 *
 * The subtitle compared with, the reference, is chosen in this order, because each costs more
 * than the one before it or pairs its lines less surely:
 *
 * 1. A text track inside the video whose text Tabularr has already extracted, which Edit Tracks'
 *    analysis keeps with each line's text key, so nothing is read again.
 * 2. Another subtitle file beside the video, which is one small file to read.
 * 3. An image subtitle inside the video, a PGS track, whose images Tabularr has already timed. It
 *    has no text, so its lines pair only by when each image appears and disappears, which is
 *    right less often than pairing by text.
 * 4. A text track inside the video that has not been extracted yet, and then a PGS track not
 *    timed yet. The extraction reads the whole video once for every track, which takes seconds
 *    for an episode and minutes for a large film over a network share, so it runs in a detached
 *    worker through {@see EmbeddedTextCache}, and the row says it waits until the worker
 *    publishes the extraction's end and the page asks again.
 *
 * Within each kind, a subtitle in the same language comes first, because lines with the same text
 * pair far more surely than lines that only start together, then one that is neither forced nor
 * for the hearing impaired, then the one with the most lines. A text subtitle with so few lines
 * beside the subtitle that it may be a forced one answers only when the subtitle lines up with it,
 * because it holds only signs and foreign speech, and having too few lines in common with it says
 * nothing about the subtitle's timing. A commentary, and an image subtitle
 * other than PGS, such as VobSub, whose images Tabularr cannot time, is never a reference. Up to
 * {@see MAX_REFERENCES} references that need no extraction are tried until one gives a sure
 * answer. A video with no reference at all answers that it has none.
 *
 * Any other subtitle of the video can be out of sync with the audio too, and two subtitles that are
 * off by the same amount line up with each other, so a comparison with one nobody checked would
 * call the new subtitle right, or offer a Basic Sync that copies the other's error. So a subtitle
 * is a reference only once a check against the speech found it in sync, whatever kind it is: a
 * subtitle file, a text track, or a PGS track. {@see SpeechChecks} keeps that check, which reads
 * the video's speech once for all its subtitles. While Check New Subtitles Against the Audio is
 * For Every New Subtitle, a text reference not checked yet is asked for, and it is passed over
 * meanwhile. A reference the check found off, or could not line up, is never one. A PGS track has
 * no text whose times a check reads, so no check finds it in sync and it is never a reference.
 * Where no checked reference is left, the comparison answers that it has none, and the subtitle's
 * own check against the speech decides.
 *
 * A sure answer is kept until the subtitle, the video, or the subtitle file it was compared with
 * changes, so a reference that a sync moved, such as Ask Bazarr to Sync, is compared with again
 * and named as it is now. An unsure one and one with no reference are compared again after
 * {@see RECHECK_SECONDS}, because another subtitle may arrive beside the video in the meantime.
 *
 * It is non-final so a test of the page can answer for it.
 */
class SubtitleComparisonService
{
    /** Raise this when the comparison or its words change, so every kept answer is compared again. */
    public const string RULES_KEY = '6';

    /** How long an unsure answer or one with no reference is kept before the subtitle is compared again. */
    public const int RECHECK_SECONDS = 3600;

    /** The most subtitles one request compares, so the page's request answers within a few seconds. */
    public const int COMPARE_LIMIT = 20;

    /** The most references, among those that need no extraction, one subtitle is compared with. */
    public const int MAX_REFERENCES = 3;

    /** The stamp of a subtitle file that cannot be looked at, which no kept answer carries. */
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
     * {@see SubtitleComparisonRequest::key()}. An answer made with a subtitle file is current only
     * while that file has the size and modified time it had then, which costs one look at the
     * file and no read of it. A read that fails answers none, so the rows say the timing is not
     * compared yet rather than fail.
     *
     * @param list<SubtitleComparisonRequest> $requests
     * @return array<string, SubtitleComparison>
     */
    public function known(array $requests, int $now): array
    {
        if ($requests === []) {
            return [];
        }
        $found = $this->repository->find($requests, self::RULES_KEY)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return [];
        }

        return array_filter(
            $found->getValue(),
            static fn(SubtitleComparison $comparison): bool => ($comparison->status === SubtitleComparisonStatus::Found || $now - $comparison->comparedAt < self::RECHECK_SECONDS)
                && ($comparison->referenceFile() === null || self::fileStamp($comparison->referenceFile()) === $comparison->referenceStamp),
        );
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
     * Compares one subtitle and keeps a settled answer. It answers a waiting comparison while
     * the reference is extracted, and null when the subtitle itself cannot be read, such as an
     * image subtitle or a file that is gone, which has no timing to compare.
     */
    public function compare(SubtitleComparisonRequest $request, int $now): ?SubtitleComparison
    {
        $inventory = $this->inventory->forVideos([$request->videoId])->log($this->resultHandler, __METHOD__);
        $video = $inventory->isSuccess() ? ($inventory->getValue()->videos[0] ?? null) : null;
        if ($video === null) {
            return null;
        }
        $analysisByTrack = $this->analysisService->ready($request->videoId, $video->path);

        if ($request->isTrack()) {
            $subject = $analysisByTrack[$request->trackKey()] ?? null;
            if ($subject === null) {
                $lookup = $this->extractions->lookup($request->videoId, $video->path);
                if ($lookup->state === EmbeddedTextState::Pending) {
                    return SubtitleComparison::waiting('the subtitles inside the video');
                }
                if ($lookup->manifest === null) {
                    return null;
                }
                $analysisByTrack = $this->analysisService->analyze($lookup->manifest, $analysisByTrack);
                $subject = $analysisByTrack[$request->trackKey()] ?? null;
            }
            if ($subject === null || !$subject->readableText || $subject->placeholder) {
                return null;
            }
            $lines = $subject->dialogue;
        } else {
            $lines = $this->fileLines((string) $request->filePath);
            if ($lines === null) {
                return null;
            }
        }

        $comparison = $this->withReferences($request, $video, $lines, $analysisByTrack, $now);
        if ($comparison->status->isSettled()) {
            $comparison = $comparison->withLines($this->lineCounts($request, $video, $lines, $comparison, $analysisByTrack));
            $this->repository->save($request, self::RULES_KEY, $comparison)->log($this->resultHandler, __METHOD__);
        }

        return $comparison;
    }

    /**
     * The answer of the first reference that gives a sure one, in the order the class says.
     *
     * @param list<array{start: int, end: int, text: string}> $lines
     * @param array<string, EmbeddedSubtitleAnalysis> $analysisByTrack the analysis of each track at hand, to which it adds each track of an extraction it reads
     */
    private function withReferences(SubtitleComparisonRequest $request, VideoSubtitles $video, array $lines, array &$analysisByTrack, int $now): SubtitleComparison
    {
        $extracted = [];
        $files = [];
        $timed = [];
        $unextracted = [];
        $untimed = [];
        foreach ($video->sources as $source) {
            if ($source->commentary || $this->isSubject($request, $source)) {
                continue;
            }
            if ($source->isExternal()) {
                if (CueListLoader::canRead(pathinfo($source->path, PATHINFO_EXTENSION))) {
                    $files[] = $source;
                }
                continue;
            }
            $analysis = $analysisByTrack[self::trackKey($source)] ?? null;
            if ($source->format === SubtitleFormat::Pgs) {
                if ($analysis === null || $analysis->images === null) {
                    $untimed[] = $source;
                } elseif ($analysis->images !== []) {
                    $timed[] = $source;
                }
            } elseif ($source->format->isText()) {
                if ($analysis === null) {
                    $unextracted[] = $source;
                } elseif (self::referenceLines($analysis) !== []) {
                    $extracted[] = $source;
                }
            }
        }
        $rank = fn(SubtitleSource $a, SubtitleSource $b): int => $this->rank($request, $a) <=> $this->rank($request, $b);
        usort($extracted, $rank);
        usort($files, $rank);
        usort($timed, $rank);
        usort($unextracted, $rank);
        usort($untimed, $rank);
        $extracted = $this->inSyncReferences($request, $extracted);
        $files = $this->inSyncReferences($request, $files);
        $timed = $this->inSyncReferences($request, $timed);

        $unsure = null;
        $tried = 0;
        foreach ([...$extracted, ...$files, ...$timed] as $source) {
            if ($tried >= self::MAX_REFERENCES) {
                break;
            }
            // The stamp is read before the file, so a file that changes while it is read is compared again.
            $stamp = $source->isExternal() ? self::fileStamp($source->path) : '';
            $reference = $source->isExternal() ? $this->fileLines($source->path) : self::referenceLines($analysisByTrack[self::trackKey($source)]);
            if ($reference === null) {
                continue;
            }
            $comparison = SubtitleComparison::of(SubtitleTimingComparison::compare($lines, $reference), $this->name($source, $video), $this->key($source), $now, $stamp);
            if ($comparison->status === SubtitleComparisonStatus::Found) {
                return $comparison;
            }
            if (self::mayBeForcedBeside($source, $reference, $lines)) {
                continue;
            }
            $tried++;
            $unsure ??= $comparison;
        }

        // Only a track a check found in sync is extracted for, because the extraction reads the
        // whole video and a reference no check found in sync is passed over once it is extracted.
        $toExtract = $this->inSyncReferences($request, [...$unextracted, ...$untimed]);
        if ($toExtract !== []) {
            $lookup = $this->extractions->lookup($request->videoId, $video->path);
            if ($lookup->state === EmbeddedTextState::Pending) {
                return SubtitleComparison::waiting($this->name($toExtract[0], $video));
            }
            if ($lookup->manifest !== null) {
                $analysisByTrack = $this->analysisService->analyze($lookup->manifest, $analysisByTrack);
                foreach (array_slice($toExtract, 0, self::MAX_REFERENCES) as $source) {
                    $analysis = $analysisByTrack[self::trackKey($source)] ?? null;
                    $reference = $analysis === null ? [] : self::referenceLines($analysis);
                    if ($reference === []) {
                        continue;
                    }
                    $comparison = SubtitleComparison::of(SubtitleTimingComparison::compare($lines, $reference), $this->name($source, $video), $this->key($source), $now);
                    if ($comparison->status === SubtitleComparisonStatus::Found) {
                        return $comparison;
                    }
                    if (!self::mayBeForcedBeside($source, $reference, $lines)) {
                        $unsure ??= $comparison;
                    }
                }
            } else {
                $this->logger->verbose('New Subtitles could not extract the subtitles of ' . LogText::path($video->path) . ' to compare timing: ' . $lookup->reason, LogCategory::forClass(self::class));
            }
        }

        return $unsure ?? SubtitleComparison::noReference($now);
    }

    /**
     * What the comparison counts of the subtitle's lines beside the other subtitles of its video,
     * from what it has at hand and reading no video: the subtitle's spoken lines, the most spoken
     * lines of another subtitle in its language that is not marked as one of some lines, and the
     * stretches where the subtitle has no lines while the subtitle it lined up with, when that one
     * is a text subtitle in its language, has many.
     *
     * A sibling counts only when its lines are at hand: a subtitle file beside the video, which is
     * one small file to read, or a text track whose text Edit Tracks' analysis already holds. A
     * track not extracted yet is left out rather than extracted for this, so a subtitle whose only
     * sibling waits for an extraction is judged by its lines a minute until the sibling is read.
     *
     * @param list<array{start: int, end: int, text: string}> $lines
     * @param array<string, EmbeddedSubtitleAnalysis> $analysisByTrack
     */
    private function lineCounts(SubtitleComparisonRequest $request, VideoSubtitles $video, array $lines, SubtitleComparison $comparison, array $analysisByTrack): SubtitleLineCounts
    {
        $sibling = null;
        $gaps = [];
        foreach ($video->sources as $source) {
            if ($source->commentary || $this->isSubject($request, $source) || !$source->format->isText()
                || $request->languageCode === '' || !$this->sameLanguage($request->languageCode, $source->languageCode)) {
                continue;
            }
            $theirs = $this->textLinesOf($source, $analysisByTrack);
            if ($theirs === null) {
                continue;
            }
            if (SubtitleLineCoverage::runsTheWholeVideo($source->forced, $source->isExternal() ? '' : $source->title)) {
                $sibling = max($sibling ?? 0, self::distinct($theirs));
            }
            $match = $comparison->match;
            if ($comparison->status === SubtitleComparisonStatus::Found && $match !== null && $comparison->referenceKey === $this->key($source)) {
                $factor = $match->speed->factor(1.0);
                $moved = array_map(static fn(array $line): array => [
                    'start' => (int) round(($line['start'] - $match->offsetMs) / $factor),
                    'end' => (int) round(($line['end'] - $match->offsetMs) / $factor),
                ], $theirs);
                $gaps = SubtitleLineGaps::find($lines, $moved);
            }
        }

        return new SubtitleLineCounts(self::distinct($lines), $sibling, $gaps);
    }

    /**
     * The spoken lines of a text subtitle of the video that are at hand: a file's, read now, or a
     * track's from its analysis, or null for a track not extracted yet or a subtitle whose text
     * cannot be read.
     *
     * @param array<string, EmbeddedSubtitleAnalysis> $analysisByTrack
     * @return list<array{start: int, end: int, text: string}>|null
     */
    private function textLinesOf(SubtitleSource $source, array $analysisByTrack): ?array
    {
        if ($source->isExternal()) {
            return CueListLoader::canRead(pathinfo($source->path, PATHINFO_EXTENSION)) ? $this->fileLines($source->path) : null;
        }
        $analysis = $analysisByTrack[self::trackKey($source)] ?? null;

        return $analysis === null || $analysis->images !== null || !$analysis->readableText || $analysis->placeholder ? null : $analysis->dialogue;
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
     * Whether a text reference has so few spoken lines beside the subtitle that it may be a forced
     * subtitle, as {@see SubtitleLineCoverage::mayBeForced()} says of a subtitle beside its sibling.
     * Such a reference holds only signs and foreign speech, so an answer other than the subtitle
     * lining up with it is no answer about the subtitle: it is not kept, and the reference does not
     * count toward the {@see MAX_REFERENCES} tried. A subtitle that does line up with it is in sync
     * with it, as the corpus shows. An image subtitle is timed by its images, which say nothing of
     * its lines, and is never treated this way.
     *
     * @param list<array{start: int, end: int, text: string}> $reference
     * @param list<array{start: int, end: int, text: string}> $lines
     */
    private static function mayBeForcedBeside(SubtitleSource $source, array $reference, array $lines): bool
    {
        return $source->format->isText() && SubtitleLineCoverage::mayBeForced(new SubtitleLineCounts(self::distinct($reference), self::distinct($lines)), null);
    }

    /**
     * The subtitles among these that may be a reference, in their order: each that a check
     * against the speech found in sync. A text subtitle not checked yet is asked for while Check
     * New Subtitles Against the Audio is For Every New Subtitle, and is passed over meanwhile, and
     * none of this reads the video. A file is known to its check by its size and modified time, so
     * a file changed since its check is checked again.
     *
     * @param list<SubtitleSource> $sources
     * @return list<SubtitleSource>
     */
    private function inSyncReferences(SubtitleComparisonRequest $request, array $sources): array
    {
        if ($sources === []) {
            return [];
        }
        $subjects = array_map(static fn(SubtitleSource $source): SpeechCheckSubject => $source->isExternal()
            ? new SpeechCheckSubject($request->videoId, $request->videoStamp, $source->languageCode, $source->path, self::fileStamp($source->path))
            : new SpeechCheckSubject($request->videoId, $request->videoStamp, $source->languageCode, null, '', $source->streamOrder ?? -1, $source->uniqueId), $sources);
        $known = $this->speech->known($subjects);
        $asks = $this->speech->setting() === SpeechCheckSetting::EveryNewSubtitle;
        $kept = [];
        foreach ($sources as $i => $source) {
            $check = ($known[$subjects[$i]->key()] ?? null)?->check;
            if ($check === null && $asks && $source->format !== SubtitleFormat::Pgs) {
                $this->speech->askUnlessKept($subjects[$i])->log($this->resultHandler, __METHOD__);
            }
            if ($check?->kind() === SpeechCheckKind::InSync) {
                $kept[] = $source;
            }
        }

        return $kept;
    }

    /**
     * The lines a track's analysis gives the comparison: a text track's spoken lines, or a PGS
     * track's images with no text, which pair only by when they show. A placeholder or a track
     * whose text cannot be read gives none.
     *
     * @return list<array{start: int, end: int, text: string}>
     */
    private static function referenceLines(EmbeddedSubtitleAnalysis $analysis): array
    {
        if ($analysis->images !== null) {
            return $analysis->imageLines();
        }

        return $analysis->readableText && !$analysis->placeholder ? $analysis->dialogue : [];
    }

    private static function trackKey(SubtitleSource $source): string
    {
        return SubtitleComparisonRequest::trackKeyOf($source->uniqueId, $source->streamOrder ?? -1);
    }

    /**
     * The spoken lines of a subtitle file, or null when it cannot be read.
     *
     * @return list<array{start: int, end: int, text: string}>|null
     */
    private function fileLines(string $path): ?array
    {
        $cues = $this->cueLoader->fromPath($path);
        if ($cues->isFailure()) {
            $this->logger->verbose('New Subtitles could not read ' . LogText::path($path) . ' to compare timing: ' . $cues->getMessage(), LogCategory::forClass(self::class));

            return null;
        }

        return DialogueCues::of($cues->getValue());
    }

    private function isSubject(SubtitleComparisonRequest $request, SubtitleSource $source): bool
    {
        if ($request->isTrack()) {
            return !$source->isExternal() && SubtitleComparisonRequest::trackKeyOf($source->uniqueId, $source->streamOrder ?? -1) === $request->trackKey();
        }

        return $source->isExternal() && $source->path === $request->filePath;
    }

    /**
     * Where a reference sorts among its kind: the subtitle's own language first, then one that
     * is neither forced nor for the hearing impaired, then the most lines.
     *
     * @return array{int, int, int}
     */
    private function rank(SubtitleComparisonRequest $request, SubtitleSource $source): array
    {
        $same = $request->languageCode !== '' && $this->sameLanguage($request->languageCode, $source->languageCode);

        return [$same ? 0 : 1, ($source->forced ? 1 : 0) + ($source->hearingImpaired ? 1 : 0), -($source->cueCount ?? 0)];
    }

    private function sameLanguage(string $one, string $other): bool
    {
        $first = $this->languages->normalizeToIso2($one) ?? strtolower($one);
        $second = $this->languages->normalizeToIso2($other) ?? strtolower($other);

        return $first !== '' && $first === $second;
    }

    /**
     * The reference as a sentence names it, such as "the English subtitle inside the video". A
     * track that shares its language with another track of its kind, text or image, is named by
     * its number as well, and a PGS track is called an image subtitle, as in "the English image
     * subtitle inside the video". A file that shares its language with another file is named by
     * the flags that tell it from the others, such as "the English subtitle file for the hearing
     * impaired beside the video", and by its name when its flags are those of another file, or
     * when it has no language.
     */
    private function name(SubtitleSource $source, VideoSubtitles $video): string
    {
        $language = $source->languageCode === '' ? '' : $this->languages->displayName($source->language !== '' ? $source->language : $source->languageCode);
        $image = !$source->isExternal() && $source->format === SubtitleFormat::Pgs;
        $shared = 0;
        /** @var list<SubtitleSource> $sameLanguageFiles */
        $sameLanguageFiles = [];
        foreach ($video->sources as $other) {
            $sameKind = $source->isExternal()
                ? $other->isExternal()
                : !$other->isExternal() && ($image ? $other->format === SubtitleFormat::Pgs : $other->format->isText());
            if ($sameKind && $this->sameLanguage($other->languageCode, $source->languageCode)) {
                $shared++;
                if ($other->path !== $source->path) {
                    $sameLanguageFiles[] = $other;
                }
            }
        }
        if ($source->isExternal()) {
            $flags = $language === '' ? null : self::flagWords($source, $sameLanguageFiles);

            return match (true) {
                $language !== '' && $shared <= 1 => 'the ' . $language . ' subtitle file beside the video',
                $flags !== null => 'the ' . $flags[0] . $language . ' subtitle file' . $flags[1] . ' beside the video',
                default => 'the subtitle file ' . $source->fileName . ' beside the video',
            };
        }
        $number = (string) ($source->streamOrder ?? 0);
        $kind = $image ? 'image subtitle' : 'subtitle';
        if ($language === '') {
            return 'the ' . $kind . ' in track ' . $number . ' inside the video';
        }

        return $shared > 1 ? 'the ' . $language . ' ' . $kind . ' in track ' . $number . ' inside the video' : 'the ' . $language . ' ' . $kind . ' inside the video';
    }

    /**
     * The words before and after "subtitle file" that tell a file from the other files of its
     * language by its forced and hearing impaired flags, such as "forced " and " for the hearing
     * impaired", or null when another file has the same flags, so only its name tells it apart.
     * A flag the file lacks while another file has it is said too, as in "that is not forced".
     *
     * @param list<SubtitleSource> $others
     * @return array{string, string}|null
     */
    private static function flagWords(SubtitleSource $source, array $others): ?array
    {
        $forcedDiffers = false;
        $hearingDiffers = false;
        foreach ($others as $other) {
            if ($other->forced === $source->forced && $other->hearingImpaired === $source->hearingImpaired) {
                return null;
            }
            $forcedDiffers = $forcedDiffers || $other->forced !== $source->forced;
            $hearingDiffers = $hearingDiffers || $other->hearingImpaired !== $source->hearingImpaired;
        }
        $not = array_values(array_filter([
            $forcedDiffers && !$source->forced ? 'forced' : '',
            $hearingDiffers && !$source->hearingImpaired ? 'for the hearing impaired' : '',
        ], static fn(string $word): bool => $word !== ''));

        return [
            $source->forced ? 'forced ' : '',
            ($source->hearingImpaired ? ' for the hearing impaired' : '')
                . match (count($not)) {
                    0 => '',
                    1 => ' that is not ' . $not[0],
                    default => ' that is neither ' . $not[0] . ' nor ' . $not[1],
                },
        ];
    }

    private function key(SubtitleSource $source): string
    {
        return $source->isExternal() ? 'file:' . $source->path : 'track:' . SubtitleComparisonRequest::trackKeyOf($source->uniqueId, $source->streamOrder ?? -1);
    }
}
