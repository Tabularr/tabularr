<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Facts;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\ListWords;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagVerdict;

/**
 * What a row of New Subtitles says about its subtitle: how its cues measure against the video's
 * length, how its timing compares with a subtitle track inside the video, whether it has so few
 * lines that it may be a forced subtitle nobody marked as one, whether it has no lines in a
 * stretch where a track in its language has many, whether its text is in a language
 * other than its tag's or reads as one language while it has no tag, how many cues the cleaner
 * would remove, and what each further {@see SubtitleContentCheck} found, such as lines longer
 * than the wrap length.
 *
 * A subtitle that may be forced says so in place of the timing reading that its cues stop
 * early, because a forced subtitle stops wherever its last sign or foreign line is, and in place
 * of the timing comparison's note that it has too few lines, which May be forced says already. It
 * never says that lines are missing, because a forced subtitle has none in most of the video.
 *
 * A timing comparison that is not sure, Too few lines or Timing unclear, is a note only until the
 * audio has checked the subtitle. Once a check against the audio has run, whatever it found, the
 * row says nothing of the comparison, because the check against the audio answers what the note
 * leaves open, and its own alert or the green check says what it found. A comparison that found
 * an offset or a speed change stays, because it names a change Basic Sync makes.
 *
 * A check of the text that did not run, or that could not decide, is a fact too, drawn muted,
 * because the row's green check says that every check ran and found nothing: Not all checked
 * where the cleaner did not run, as on a track whose text is not read yet or a picture subtitle,
 * and Language unclear, Language not checked, or Blank subtitle where the language check could
 * not tell the language of the text, cannot read the language of the tag, or found no visible text.
 *
 * Each fact is a short label, which the row and the strip of Edit Subtitles show, and the whole
 * sentence, which the label's tooltip shows. It is built from kept facts and the video's MediaInfo,
 * so drawing a row reads no file. A row whose facts are not kept yet says so in one fact, and
 * the page reads them in a request of its own. A row with no track to compare its subtitle with
 * says Not read yet too until the lines of the subtitle are counted, because May be forced needs
 * them, and it never says that a timing check waits, because none is coming.
 */
final readonly class SubtitleRowFacts
{
    /** The kind of the one fact of a row whose facts are not kept yet. */
    public const string NOT_READ_KIND = 'not_read';

    /** The kind of the cleaner's fact. */
    public const string CLEAN_KIND = 'clean';

    /** What the kind of a further check's fact starts with, before the check's value, such as `check:long_lines`. */
    public const string CHECK_KIND_PREFIX = 'check:';

    /** The kind of the timing comparison's fact. */
    public const string COMPARE_KIND = 'compare';

    /** The kind of the fact that the text is not in the language of the subtitle's tag, or reads as one while it has none. */
    public const string LANGUAGE_KIND = 'language';

    /** The kind of the fact that a subtitle nobody marked as forced has so few lines that it may be forced. */
    public const string FORCED_KIND = 'may_be_forced';

    /** The kind of the fact that a subtitle has no lines in a stretch where a track inside the video in its language has many. */
    public const string GAP_KIND = 'lines_missing';

    /** The kind of the fact that a check of the text did not run or could not decide: the cleaner, the text checks, or the language check. */
    public const string NOT_ALL_CHECKED_KIND = 'not_all_checked';

    /** The label of a row whose cleaner did not run, and with it the checks of its text. */
    public const string NOT_ALL_CHECKED_LABEL = 'Not all checked';

    /** The label and sentence of a row whose text the language check never read. */
    public const string LANGUAGE_NOT_CHECKED_LABEL = 'Language not checked';
    public const string LANGUAGE_NOT_CHECKED = 'Tabularr has not checked the language of the text of this subtitle yet.';

    /** The most stretches without lines a sentence names, the longest ones, in the order of the video. */
    private const int GAPS_NAMED = 3;

    public const string NOT_READ_LABEL = 'Not read yet';
    public const string NOT_READ_YET = 'Tabularr has not read the cues of this subtitle yet.';

    /** The label of a fact that says Not read yet otherwise, for a subtitle whose read failed and comes again. */
    public const string READ_FAILED_LABEL = 'Read failed';

    private function __construct(
        public bool $read,
        public ?SubtitleTimingReading $timing,
        public ?SubtitleContentFacts $content,
        public ?SubtitleComparison $comparison = null,
        public ?SubtitleTextLanguage $language = null,
        public bool $mayBeForced = false,
        public ?int $videoMs = null,
        public bool $wholeVideo = true,
        public string $readFailed = '',
        public bool $audioChecked = false,
    ) {}

    /**
     * @param int|null $videoMs the video's length from MediaInfo
     * @param float|null $videoFps the video's frame rate from MediaInfo
     * @param bool $wholeVideo whether the subtitle should run the whole video, as {@see SubtitleTimingFit::measure()} reads it
     * @param SubtitleComparison|null $comparison how the timing compares with a track inside the video, or null when it is not compared, as for a subtitle with no readable cues
     * @param SubtitleTextLanguage|null $language how the language of the text compares with the tag's, or null when the text was not read, as for an image subtitle
     * @param string $readFailed why the cues or the lines are not read, and when they are read again, after a read that failed and comes again, or ''
     * @param bool $audioChecked whether a check against the audio has run on the subtitle, whatever it found, which a check that waits has not
     */
    public static function describe(?SubtitleContentFacts $facts, ?int $videoMs, ?float $videoFps, bool $wholeVideo = true, ?SubtitleComparison $comparison = null, ?SubtitleTextLanguage $language = null, string $readFailed = '', bool $audioChecked = false): self
    {
        if ($facts === null) {
            return new self(false, null, null, readFailed: $readFailed, audioChecked: $audioChecked);
        }
        $counts = $comparison?->lines;
        $mayBeForced = $wholeVideo && $counts !== null && $facts->unreadable === '' && $facts->cueCount > 0
            && SubtitleLineCoverage::mayBeForced($counts, $videoMs);
        $timing = SubtitleTimingFit::measure($facts, $videoMs, $videoFps, $wholeVideo && !$mayBeForced);
        if ($comparison !== null && $timing->speed !== null && $comparison->status === SubtitleComparisonStatus::Found) {
            // The comparison reads the speed from every line, so the length's guess at a frame
            // rate pair keeps its words but offers no Basic Sync of its own.
            $timing = new SubtitleTimingReading($timing->kind, $timing->label, $timing->sentence);
        }

        return new self($comparison === null || !$comparison->isPending(), $timing, $facts, $comparison, $language, $mayBeForced, $videoMs, $wholeVideo, $readFailed, $audioChecked);
    }

    /**
     * The row's facts in the order it shows them. `warns` asks for a look, which the page draws in
     * the warning color. `pending` says Tabularr has not measured it yet, which the page draws
     * muted. `notes` is a plain note the row shows without asking for a look, such as a timing
     * comparison that is not sure. `speed` is the Basic Sync speed a fact names,
     * such as `23.976_25`, and `offset` the Basic Sync offset in milliseconds, for the button
     * beside its label, and each is null otherwise.
     *
     * @return list<array{kind: string, label: string, sentence: string, warns: bool, pending: bool, speed: ?string, notes: bool, offset: ?int}>
     */
    public function facts(): array
    {
        if ($this->timing === null || $this->content === null) {
            return [$this->notRead(self::NOT_READ_YET)];
        }
        $timing = $this->timing;
        $facts = [self::fact(
            $timing->kind->value,
            $timing->label,
            $timing->sentence,
            $timing->isWarning(),
            $timing->kind === SubtitleTimingKind::NoVideoLength,
            $timing->speed?->value,
        )];
        $comparison = $this->comparison;
        // A subtitle that may be forced shows no note that the comparison found too few lines,
        // because May be forced says that already, and a comparison that is not sure says nothing
        // once the audio has checked the subtitle.
        if ($comparison !== null && $comparison->shows() && $timing->kind !== SubtitleTimingKind::Unreadable && $timing->kind !== SubtitleTimingKind::NoCues
            && !($this->mayBeForced && $comparison->hadTooFewLines()) && !($this->audioChecked && $comparison->isNote())) {
            $sync = $comparison->basicSync();
            $facts[] = self::fact(self::COMPARE_KIND, $comparison->label(), $comparison->sentence(), $comparison->warns(), $comparison->isPending(), $sync['speed']->value ?? null, $comparison->isNote(), $sync['offset'] ?? null);
        }
        if ($comparison !== null && $comparison->countsLinesOnly() && $timing->kind !== SubtitleTimingKind::Unreadable && $timing->kind !== SubtitleTimingKind::NoCues) {
            $facts[] = $this->notRead($comparison->countingSentence());
        }
        $counts = $comparison?->lines;
        if ($this->mayBeForced && $counts !== null) {
            $facts[] = self::fact(self::FORCED_KIND, 'May be forced', self::forcedSentence($counts, $this->videoMs), true, false);
        } elseif ($this->wholeVideo && $counts !== null && $counts->gaps !== [] && $comparison !== null && $timing->kind !== SubtitleTimingKind::Unreadable) {
            $facts[] = self::fact(self::GAP_KIND, self::gapLabel($counts->gaps), self::gapSentence($counts->gaps, $comparison->referenceName), true, false);
        }
        // A text in the language of its tag says nothing, as the task that checks languages lists
        // nothing then, and a text with no tag that reads clearly as one language is a note. A
        // language the check could not tell, a tag whose language it cannot read, or a subtitle
        // with no visible text is a check that did not decide, so it takes the green check away.
        // A subtitle with no cues at all says so in its timing fact, so it says Blank subtitle once.
        $blankSaidAlready = $this->language?->verdict === LanguageTagVerdict::Blank && $timing->kind === SubtitleTimingKind::NoCues;
        if ($this->language !== null && ($this->language->warns() || $this->language->notes())) {
            $facts[] = self::fact(self::LANGUAGE_KIND, $this->language->label(), $this->language->sentence(), $this->language->warns(), false, notes: $this->language->notes());
        } elseif ($this->language !== null && $this->language->undecided() && !$blankSaidAlready) {
            $facts[] = self::fact(self::NOT_ALL_CHECKED_KIND, $this->language->label(), $this->language->sentence(), false, true);
        } elseif ($this->language === null && $this->content->cleanRemovals !== null && $this->content->cueCount > 0) {
            // Text the cleaner read but the language check never did, which Not all checked names
            // for a subtitle whose text was not read at all.
            $facts[] = self::fact(self::NOT_ALL_CHECKED_KIND, self::LANGUAGE_NOT_CHECKED_LABEL, self::LANGUAGE_NOT_CHECKED, false, true);
        }
        // A subtitle whose cues cannot be read says why once, in the timing fact. One the cleaner
        // did not run on says why in its place, because the text checks did not run either.
        if ($timing->kind !== SubtitleTimingKind::Unreadable && $timing->kind !== SubtitleTimingKind::NoCues && $this->content->cleanRemovals === null) {
            $facts[] = self::fact(self::NOT_ALL_CHECKED_KIND, self::NOT_ALL_CHECKED_LABEL, $this->content->cleanSentence(), false, true);
        } elseif ($timing->kind !== SubtitleTimingKind::Unreadable) {
            $facts[] = self::fact(self::CLEAN_KIND, $this->content->cleanLabel(), $this->content->cleanSentence(), $this->content->cleanerWouldRemove(), false);
            foreach ($this->content->fixFindings() as $finding) {
                $facts[] = self::fact(self::CHECK_KIND_PREFIX . $finding->check->value, $finding->check->label(), $finding->sentence(), true, false);
            }
        }

        return $facts;
    }

    /**
     * The sentence of the row's fact of the kind as the strip of Edit Subtitles words it, which
     * names the step without the dialog the person is already in, such as "Fix wraps them", or
     * null when the strip words the fact as the row does. Ads found, Long lines, Text errors, and
     * May be forced name a step of Edit Subtitles.
     */
    public function sentenceInEditSubtitles(string $kind): ?string
    {
        if ($kind === self::CLEAN_KIND) {
            return $this->content?->cleanSentence(inEditSubtitles: true);
        }
        if ($kind === self::FORCED_KIND) {
            $counts = $this->comparison?->lines;

            return $counts === null ? null : self::forcedSentence($counts, $this->videoMs, inEditSubtitles: true);
        }
        if (str_starts_with($kind, self::CHECK_KIND_PREFIX)) {
            foreach ($this->content?->fixFindings() ?? [] as $finding) {
                if (self::CHECK_KIND_PREFIX . $finding->check->value === $kind) {
                    return $finding->sentence(inEditSubtitles: true);
                }
            }
        }

        return null;
    }

    /**
     * Why the subtitle may be forced, with the count it was judged by and where a person marks a
     * subtitle as forced.
     *
     * @param bool $inEditSubtitles whether the sentence stands in Edit Subtitles, where Label is named without the dialog the person is already in
     */
    private static function forcedSentence(SubtitleLineCounts $counts, ?int $videoMs, bool $inEditSubtitles = false): string
    {
        $spoken = 'This subtitle has ' . CountFormatter::withNoun($counts->spokenLines, 'spoken line', 'spoken lines');
        $because = $counts->trackLines !== null
            ? $spoken . ', and the subtitle track inside the video in its language has ' . CountFormatter::format($counts->trackLines)
            : $spoken . ' over a video of ' . CountFormatter::withNoun(max(1, (int) round(($videoMs ?? 0) / 60_000)), 'minute', 'minutes')
                . ', fewer than ' . (int) SubtitleLineCoverage::LINES_PER_MINUTE . ' a minute';

        return $because . ', so it may be a forced subtitle, which shows only signs and dialogue in another language. If it is one, ' . ($inEditSubtitles ? 'Label' : 'Label in Edit Subtitles') . ' marks it as forced.';
    }

    /**
     * The label of the stretches without lines: how long they last together, in minutes, and from
     * a hundred minutes up in hours to a tenth, because "Lines missing 100 min" runs past the
     * 20 characters CODING_STANDARDS "Alert labels" gives a label.
     *
     * @param non-empty-list<SubtitleLineGap> $gaps
     */
    private static function gapLabel(array $gaps): string
    {
        $ms = array_sum(array_map(static fn(SubtitleLineGap $gap): int => $gap->lengthMs(), $gaps));

        return 'Lines missing ' . DurationFormatter::alertLabelCoarse($ms);
    }

    /**
     * Where the subtitle has no lines and how many the track inside the video has there. A subtitle with
     * more stretches than {@see GAPS_NAMED} names the longest, and says how many more there are.
     *
     * @param non-empty-list<SubtitleLineGap> $gaps
     */
    private static function gapSentence(array $gaps, string $reference): string
    {
        $named = $gaps;
        usort($named, static fn(SubtitleLineGap $a, SubtitleLineGap $b): int => $b->lengthMs() <=> $a->lengthMs());
        $named = array_slice($named, 0, self::GAPS_NAMED);
        usort($named, static fn(SubtitleLineGap $a, SubtitleLineGap $b): int => $a->fromMs <=> $b->fromMs);
        $spans = array_map(static fn(SubtitleLineGap $gap): string => 'from ' . DurationFormatter::position($gap->fromMs / 1000) . ' to ' . DurationFormatter::position($gap->toMs / 1000), $named);
        $counts = array_map(static fn(SubtitleLineGap $gap): string => CountFormatter::format($gap->referenceLines), $named);
        $more = count($gaps) - count($named);
        $one = count($named) === 1;

        return 'This subtitle has no lines ' . ListWords::joined($spans) . ', where ' . $reference . ' has '
            . ListWords::joined($counts) . ' spoken lines, so it may be missing the dialogue of ' . ($one ? 'that part' : 'those parts') . '.'
            . ($more > 0 ? ' It has ' . CountFormatter::withNoun($more, 'more such stretch', 'more such stretches') . '.' : '');
    }

    /**
     * The muted fact of cues or lines not read yet, with `$sentence`, or Read failed with what the
     * read that failed says, because those cues and lines wait for that read to come again.
     *
     * @return array{kind: string, label: string, sentence: string, warns: bool, pending: bool, speed: ?string, notes: bool, offset: ?int}
     */
    private function notRead(string $sentence): array
    {
        return $this->readFailed === ''
            ? self::fact(self::NOT_READ_KIND, self::NOT_READ_LABEL, $sentence, false, true)
            : self::fact(self::NOT_READ_KIND, self::READ_FAILED_LABEL, $this->readFailed, false, true);
    }

    /** @return array{kind: string, label: string, sentence: string, warns: bool, pending: bool, speed: ?string, notes: bool, offset: ?int} */
    private static function fact(string $kind, string $label, string $sentence, bool $warns, bool $pending, ?string $speed = null, bool $notes = false, ?int $offset = null): array
    {
        return ['kind' => $kind, 'label' => $label, 'sentence' => $sentence, 'warns' => $warns, 'pending' => $pending, 'speed' => $speed, 'notes' => $notes, 'offset' => $offset];
    }
}
