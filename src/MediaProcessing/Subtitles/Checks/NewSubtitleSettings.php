<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

/**
 * The settings of the New Subtitles section on the Scanning settings page, read at once.
 *
 * Beside List New Subtitles, they decide which subtitles the page holds at all: a subtitle file,
 * or a track inside a video while List Embedded Subtitles is on, in one of Languages to List, or
 * with no language while List Subtitles with No Language is on. {@see SubtitleChecks} applies the
 * same rule when a subtitle arrives and when the page reads its rows, so a language taken out of
 * Languages to List leaves the page at once.
 */
final readonly class NewSubtitleSettings
{
    /**
     * @param list<string> $languages Uppercase two-letter codes, never empty.
     */
    public function __construct(
        public bool $listing,
        public array $languages,
        public bool $listNoLanguage,
        public bool $listEmbedded,
    ) {}

    /**
     * Whether a subtitle with these languages, as {@see SubtitleLanguageList} holds them, or with
     * none, may be on the page. One of them in Languages to List is enough.
     */
    public function listsLanguage(?string $language): bool
    {
        return $language === null ? $this->listNoLanguage : array_intersect(SubtitleLanguageList::codes($language), $this->languages) !== [];
    }

    /** Whether a subtitle file, or a track inside a video, in this language may be on the page. */
    public function lists(bool $isTrack, ?string $language): bool
    {
        return (!$isTrack || $this->listEmbedded) && $this->listsLanguage($language);
    }

    /**
     * Whether the page shows its Language filter, which it does when it can list more than one
     * language, counting subtitles with no language as one while List Subtitles with No Language
     * is on, so a person with one language can still list the subtitles that have none.
     */
    public function showsLanguageFilter(): bool
    {
        return count($this->languages) + ($this->listNoLanguage ? 1 : 0) > 1;
    }

    /** Whether the page shows its Origin filter, which it does while tracks are listed. */
    public function showsOriginFilter(): bool
    {
        return $this->listEmbedded;
    }
}
