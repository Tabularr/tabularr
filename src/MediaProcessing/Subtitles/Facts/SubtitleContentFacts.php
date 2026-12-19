<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Facts;

use App\MediaProcessing\Subtitles\Analysis\Language\LanguageDetection;

/**
 * What Tabularr read once from one subtitle's content, so the New Subtitles page can describe a
 * subtitle without opening its file while it draws: the extent of its cues, how many cues the
 * cleaner would remove, what each further {@see SubtitleContentCheck} found, and the language its
 * text reads as.
 *
 * The facts belong to the bytes alone and never to the file's name or its video, which is why
 * they are kept by the subtitle's content hash and why the cleaner count runs for every
 * language. The video's length comes from MediaInfo when the row is drawn, so a video that is
 * replaced changes the timing reading without a new read of the subtitle.
 */
final readonly class SubtitleContentFacts
{
    /**
     * @param int $cueCount the cues the parser read
     * @param int|null $firstStartMs the earliest cue start, or null when there are no cues
     * @param int|null $lastEndMs the latest cue end, or null when there are no cues
     * @param int|null $cleanRemovals the cues the cleaner would remove, or null when it could not tell
     * @param string $cleanNote why there is no count, a whole sentence, or empty when there is one
     * @param string $unreadable why the cues could not be read, a whole sentence, or empty when they were
     * @param LanguageDetection|null $language the language the text of the cues reads as, as the task that checks subtitle languages reads it, or null when no text was read, as for an image subtitle
     * @param list<SubtitleContentFinding> $findings what each check found, with one example each: the cleaner's count as {@see SubtitleContentCheck::Ads} and {@see SubtitleContentCheck::Credits}, then the checks of {@see SubtitleFixChecks}
     */
    public function __construct(
        public int $cueCount,
        public ?int $firstStartMs,
        public ?int $lastEndMs,
        public ?int $cleanRemovals,
        public string $cleanNote,
        public string $unreadable,
        public ?LanguageDetection $language = null,
        public array $findings = [],
    ) {}

    /**
     * The facts as they hold for a file whose name claims the language given, as
     * {@see \App\MediaProcessing\Subtitles\Fixing\OcrMisreadings::listLanguage()} gives it, which
     * keeps the findings that hold whatever the name claims and those that hold for that language.
     */
    public function forName(string $nameLanguage): self
    {
        $findings = array_values(array_filter($this->findings, static fn(SubtitleContentFinding $finding): bool => $finding->holdsForName($nameLanguage)));

        return $findings === $this->findings ? $this : new self(
            $this->cueCount,
            $this->firstStartMs,
            $this->lastEndMs,
            $this->cleanRemovals,
            $this->cleanNote,
            $this->unreadable,
            $this->language,
            $findings,
        );
    }

    /** What one check found, or null when it found nothing or did not run. */
    public function finding(SubtitleContentCheck $check): ?SubtitleContentFinding
    {
        foreach ($this->findings as $finding) {
            if ($finding->check === $check) {
                return $finding;
            }
        }

        return null;
    }

    /**
     * The findings of the checks other than the cleaner's, which the row shows after the cleaner's.
     *
     * @return list<SubtitleContentFinding>
     */
    public function fixFindings(): array
    {
        return array_values(array_filter(
            $this->findings,
            static fn(SubtitleContentFinding $finding): bool => $finding->check !== SubtitleContentCheck::Ads && $finding->check !== SubtitleContentCheck::Credits,
        ));
    }

    /**
     * The row's sentence about the cleaner, which never reads the file again: how many cues it
     * would remove as advertisements, then how many credit the subtitle's makers, which Ads found
     * leaves out.
     *
     * @param bool $inEditSubtitles whether the sentence stands in the strip of Edit Subtitles, where Clean is named without the dialog the person is already in
     */
    public function cleanSentence(bool $inEditSubtitles = false): string
    {
        if ($this->cleanRemovals === null) {
            return $this->cleanNote !== '' ? $this->cleanNote : 'Tabularr could not tell how many cues the cleaner would remove.';
        }
        $credits = $this->finding(SubtitleContentCheck::Credits)?->sentence($inEditSubtitles);
        if ($this->cleanRemovals === 0) {
            return $credits === null ? 'The cleaner would remove no cues.' : 'The cleaner found no advertisements. ' . $credits;
        }
        $ads = SubtitleContentCheck::Ads->sentence($this->cleanRemovals, $this->finding(SubtitleContentCheck::Ads)->example ?? '', $inEditSubtitles);

        return $credits === null ? $ads : $ads . ' ' . $credits;
    }

    /**
     * The row's short label for the cleaner, Ads found when it would remove cues, whose tooltip is
     * {@see cleanSentence()} with the count and an example.
     */
    public function cleanLabel(): string
    {
        if ($this->cleanRemovals === null) {
            return 'Not cleaned';
        }
        if ($this->cleanRemovals === 0) {
            return 'Nothing to clean';
        }

        return SubtitleContentCheck::Ads->label();
    }

    /** Whether the cleaner sentence asks for a look, which a count above zero does. */
    public function cleanerWouldRemove(): bool
    {
        return $this->cleanRemovals !== null && $this->cleanRemovals > 0;
    }
}
