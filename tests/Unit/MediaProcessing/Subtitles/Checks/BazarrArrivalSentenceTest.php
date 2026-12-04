<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Checks;

use App\MediaProcessing\Subtitles\Checks\BazarrArrivalSentence;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleListing;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReason;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSource;
use PHPUnit\Framework\TestCase;

/**
 * The toast's sentence for one subtitle Bazarr downloaded names the language and what the
 * subtitle belongs to, as the approved toast writes it.
 */
final class BazarrArrivalSentenceTest extends TestCase
{
    public function testAnEpisodeNamesItsLanguageTitleSeasonAndEpisode(): void
    {
        self::assertSame(
            'Bazarr downloaded English subtitles for Copper Valley (2019), Season 2, Episode 3.',
            BazarrArrivalSentence::of(self::listing('Copper Valley', 2019, 2, 3), 'English'),
        );
    }

    public function testAMovieNamesItsTitleAlone(): void
    {
        self::assertSame(
            'Bazarr downloaded French subtitles for Hollow Station (2020).',
            BazarrArrivalSentence::of(self::listing('Hollow Station', 2020, null, null), 'French'),
        );
    }

    public function testASubtitleWithNoLanguageSaysSubtitles(): void
    {
        self::assertSame(
            'Bazarr downloaded subtitles for Hollow Station.',
            BazarrArrivalSentence::of(self::listing('Hollow Station', null, null, null), ''),
        );
    }

    public function testASeasonWithoutAnEpisodeNamesTheSeason(): void
    {
        self::assertSame(
            'Bazarr downloaded English subtitles for Copper Valley (2019), Season 2.',
            BazarrArrivalSentence::of(self::listing('Copper Valley', 2019, 2, null), 'English'),
        );
    }

    private static function listing(string $title, ?int $year, ?int $season, ?int $episode): NewSubtitleListing
    {
        return new NewSubtitleListing(7, 16, null, 'a.en.srt', '/media/a.en.srt', NewSubtitleSource::Bazarr, NewSubtitleReason::New, '2026-11-28 10:00:00', null, 1, $title, $year, $season === null ? 'movies' : 'series', $season, $episode);
    }
}
