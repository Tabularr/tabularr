<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Inventory;

use App\MediaProcessing\Subtitles\Inventory\EpisodeEvidenceParser;
use App\MediaProcessing\Subtitles\Inventory\EpisodeNotation;
use App\MediaProcessing\Subtitles\Inventory\EpisodeReference;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EpisodeEvidenceParserTest extends TestCase
{
    /**
     * @return iterable<string, array{string, EpisodeNotation|null, int|null, list<int>, string}>
     */
    public static function cases(): iterable
    {
        yield 'SxxEyy' => ['Harbor.Lights.S01E04.English.SDH.srt', EpisodeNotation::SeasonEpisode, 1, [4], 'S01E04'];
        yield 'lower case' => ['harbor.lights.s01e08.spa.srt', EpisodeNotation::SeasonEpisode, 1, [8], 's01e08'];
        yield 'separated' => ['Show S02.E10.srt', EpisodeNotation::SeasonEpisode, 2, [10], 'S02.E10'];
        yield 'after an underscore' => ['Breadwinners_S01E03.srt', EpisodeNotation::SeasonEpisode, 1, [3], 'S01E03'];
        yield 'year season' => ['Show.S2009E01.srt', EpisodeNotation::SeasonEpisode, 2009, [1], 'S2009E01'];
        yield 'two episodes joined' => ['Harbor.Lights.S01E06E07.srt', EpisodeNotation::SeasonEpisode, 1, [6, 7], 'S01E06E07'];
        yield 'a range' => ['Show.S01E01-E03.srt', EpisodeNotation::SeasonEpisode, 1, [1, 2, 3], 'S01E01-E03'];
        yield 'a short range' => ['Show.S01E05-06.srt', EpisodeNotation::SeasonEpisode, 1, [5, 6], 'S01E05-06'];
        yield 'resolution after a dash is not a range' => ['Show.S01E04-720p.srt', EpisodeNotation::SeasonEpisode, 1, [4], 'S01E04'];
        yield 'words' => ['Show Season 1 Episode 4.srt', EpisodeNotation::SeasonEpisode, 1, [4], 'Season 1 Episode 4'];
        yield 'cross' => ['Harbor Lights 1x03 [English].srt', EpisodeNotation::CrossNotation, 1, [3], '1x03'];
        yield 'resolution is not cross' => ['Show.1920x1080.srt', null, null, [], ''];
        yield 'ep word' => ['harbor lights ep 5.ass', EpisodeNotation::EpisodeWord, null, [5], 'ep 5'];
        yield 'E number' => ['Harbor Lights E07.srt', EpisodeNotation::EpisodeWord, null, [7], 'E07'];
        yield 'episode word' => ['Show Episode 12.srt', EpisodeNotation::EpisodeWord, null, [12], 'Episode 12'];
        yield 'bare number' => ['HL_07_forced.srt', EpisodeNotation::BareNumber, null, [7], '07'];
        yield 'anime dash' => ['Show - 05 [1080p].srt', EpisodeNotation::BareNumber, null, [5], '05'];
        yield 'two bare numbers guess nothing' => ['Show 2 part 3.srt', null, null, [], ''];
        yield 'channel layout is not a number' => ['Show 07 AAC 5.1.srt', EpisodeNotation::BareNumber, null, [7], '07'];
        yield 'year is not a number' => ['Movie (2012).srt', null, null, [], ''];
        yield 'codec is not a number' => ['Movie x264.srt', null, null, [], ''];
        yield 'no number' => ['subs_final.srt', null, null, [], ''];
        yield 'the E of a release tag is not an episode' => ['Movie.WEBDL.EAC3.srt', null, null, [], ''];
        yield 'the strongest notation wins' => ['Show.S01E04.ep 9.720p.srt', EpisodeNotation::SeasonEpisode, 1, [4], 'S01E04'];
    }

    /** @param list<int> $episodes */
    #[DataProvider('cases')]
    public function testFindsTheEpisodesANameNames(string $name, ?EpisodeNotation $notation, ?int $season, array $episodes, string $text): void
    {
        $references = (new EpisodeEvidenceParser())->parse($name);

        self::assertSame($episodes, array_map(static fn(EpisodeReference $reference): int => $reference->episode, $references));
        if ($notation === null) {
            return;
        }
        foreach ($references as $reference) {
            self::assertSame($notation, $reference->notation);
            self::assertSame($season, $reference->season);
            self::assertSame($text, $reference->text);
        }
    }

    public function testARangePastTheCapIsTwoEpisodesNotAHundred(): void
    {
        $references = (new EpisodeEvidenceParser())->parse('Show.S01E01-E99.srt');

        self::assertSame([1, 99], array_map(static fn(EpisodeReference $reference): int => $reference->episode, $references));
    }
}
