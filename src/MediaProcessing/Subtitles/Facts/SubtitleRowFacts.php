<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Facts;

/**
 * What a row of New Subtitles says about its subtitle: how its cues measure against the video's
 * length, how its timing compares with another subtitle of the video, whether its text is in a
 * language other than its tag's or reads as one language while it has no tag, how many cues
 * the cleaner would remove, and what each further {@see SubtitleContentCheck} found, such as
 * lines longer than the wrap length.
 *
 * Each fact is a short label, which the row and the strip of Edit Subtitles show, and the whole
 * sentence, which the label's tooltip shows. It is built from kept facts and the video's MediaInfo,
 * so drawing a row reads no file. A row whose facts are not kept yet says so in one fact, and
 * the page reads them in a request of its own.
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

    public const string NOT_READ_LABEL = 'Not read yet';
    public const string NOT_READ_YET = 'Tabularr has not read the cues of this subtitle yet.';

    private function __construct(
        public bool $read,
        public ?SubtitleTimingReading $timing,
        public ?SubtitleContentFacts $content,
        public ?SubtitleComparison $comparison = null,
        public ?SubtitleTextLanguage $language = null,
    ) {}

    /**
     * @param int|null $videoMs the video's length from MediaInfo
     * @param float|null $videoFps the video's frame rate from MediaInfo
     * @param bool $wholeVideo whether the subtitle should run the whole video, as {@see SubtitleTimingFit::measure()} reads it
     * @param SubtitleComparison|null $comparison how the timing compares with another subtitle of the video, or null when it is not compared, as for a subtitle with no readable cues
     * @param SubtitleTextLanguage|null $language how the language of the text compares with the tag's, or null when the text was not read, as for an image subtitle
     */
    public static function describe(?SubtitleContentFacts $facts, ?int $videoMs, ?float $videoFps, bool $wholeVideo = true, ?SubtitleComparison $comparison = null, ?SubtitleTextLanguage $language = null): self
    {
        if ($facts === null) {
            return new self(false, null, null);
        }
        $timing = SubtitleTimingFit::measure($facts, $videoMs, $videoFps, $wholeVideo);
        if ($comparison !== null && $timing->speed !== null && $comparison->status === SubtitleComparisonStatus::Found) {
            // The comparison reads the speed from every line, so the length's guess at a frame
            // rate pair keeps its words but offers no Basic Sync of its own.
            $timing = new SubtitleTimingReading($timing->kind, $timing->label, $timing->sentence);
        }

        return new self($comparison === null || !$comparison->isPending(), $timing, $facts, $comparison, $language);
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
            return [self::fact(self::NOT_READ_KIND, self::NOT_READ_LABEL, self::NOT_READ_YET, false, true)];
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
        if ($comparison !== null && $comparison->shows() && $timing->kind !== SubtitleTimingKind::Unreadable && $timing->kind !== SubtitleTimingKind::NoCues) {
            $sync = $comparison->basicSync();
            $facts[] = self::fact(self::COMPARE_KIND, $comparison->label(), $comparison->sentence(), $comparison->warns(), $comparison->isPending(), $sync['speed']->value ?? null, $comparison->isNote(), $sync['offset'] ?? null);
        }
        // A text in the language of its tag says nothing, as the task that checks languages lists
        // nothing then, and a text with no tag that reads clearly as one language is a note.
        if ($this->language !== null && ($this->language->warns() || $this->language->notes())) {
            $facts[] = self::fact(self::LANGUAGE_KIND, $this->language->label(), $this->language->sentence(), $this->language->warns(), false, notes: $this->language->notes());
        }
        // A subtitle whose cues cannot be read says why once, in the timing fact.
        if ($timing->kind !== SubtitleTimingKind::Unreadable) {
            $facts[] = self::fact(self::CLEAN_KIND, $this->content->cleanLabel(), $this->content->cleanSentence(), $this->content->cleanerWouldRemove(), false);
            foreach ($this->content->fixFindings() as $finding) {
                $facts[] = self::fact(self::CHECK_KIND_PREFIX . $finding->check->value, $finding->check->label(), $finding->sentence(), true, false);
            }
        }

        return $facts;
    }

    /** @return array{kind: string, label: string, sentence: string, warns: bool, pending: bool, speed: ?string, notes: bool, offset: ?int} */
    private static function fact(string $kind, string $label, string $sentence, bool $warns, bool $pending, ?string $speed = null, bool $notes = false, ?int $offset = null): array
    {
        return ['kind' => $kind, 'label' => $label, 'sentence' => $sentence, 'warns' => $warns, 'pending' => $pending, 'speed' => $speed, 'notes' => $notes, 'offset' => $offset];
    }
}
