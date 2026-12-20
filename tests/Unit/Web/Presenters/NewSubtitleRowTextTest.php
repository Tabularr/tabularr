<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\MediaProcessing\Subtitles\Checks\BazarrArrivalSentence;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleListing;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReason;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSource;
use App\MediaProcessing\Subtitles\Downloads\SubtitleRequestName;
use App\Web\Presenters\NewSubtitleRowText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The heading of a group on New Subtitles says Movie only for a title that is a movie. A subtitle
 * of a series whose video is not linked to an episode says so under its series, because a row
 * that read Movie there told a person that a series was a movie.
 */
final class NewSubtitleRowTextTest extends TestCase
{
    /** @return iterable<string, array{string, ?int, string, string}> */
    public static function groupHeadings(): iterable
    {
        yield 'a season' => ['series', 2, 'Season 2', 'Copper Valley (2019), Season 2'];
        yield 'the specials' => ['series', 0, 'Specials', 'Copper Valley (2019), Specials'];
        yield 'a movie' => ['movie', null, 'Movie', 'Copper Valley (2019)'];
        yield 'a series with no episode' => ['series', null, 'Episode not matched', 'Copper Valley (2019), Episode not matched'];
        yield 'an album' => ['album', null, '', 'Copper Valley (2019)'];
        yield 'a title of no kind' => ['', null, '', 'Copper Valley (2019)'];
    }

    #[DataProvider('groupHeadings')]
    public function testAGroupsHeadingFollowsTheTitlesKind(string $kind, ?int $season, string $sub, string $heading): void
    {
        $row = self::listing($kind, $season);

        self::assertSame($sub, NewSubtitleRowText::groupSub($row));
        self::assertSame($heading, NewSubtitleRowText::group($row));
    }

    /** A series subtitle with no episode is grouped with its series, apart from the seasons, and shows no episode code. */
    public function testASeriesSubtitleWithNoEpisodeIsAGroupOfItsSeries(): void
    {
        $row = self::listing('series', null);

        self::assertSame('1:', $row->groupKey());
        self::assertSame('', NewSubtitleRowText::episode($row));
    }

    /** Every reason a row waits again has a short label for the Alerts column and a whole sentence for its tooltip and the strip. */
    public function testEachReasonARowWaitsAgainHasItsLabelAndSentence(): void
    {
        self::assertSame('', NewSubtitleRowText::reasonLabel(NewSubtitleReason::New));
        self::assertSame('', NewSubtitleRowText::reasonSentence(NewSubtitleReason::New));
        self::assertSame('Video changed', NewSubtitleRowText::reasonLabel(NewSubtitleReason::VideoChanged));
        self::assertSame('The video changed since you checked this subtitle.', NewSubtitleRowText::reasonSentence(NewSubtitleReason::VideoChanged));
        self::assertSame('Video cut', NewSubtitleRowText::reasonLabel(NewSubtitleReason::VideoCut));
        self::assertSame('File replaced', NewSubtitleRowText::reasonLabel(NewSubtitleReason::SubtitleReplaced));
        self::assertSame('Timing changed', NewSubtitleRowText::reasonLabel(NewSubtitleReason::TimingChanged));
    }

    /** @return iterable<string, array{?string, ?int, string}> */
    public static function releases(): iterable
    {
        yield 'the quality Radarr holds' => ['Bluray-1080p', 720, 'Bluray-1080p'];
        yield 'the resolution when no quality is held' => [null, 1080, '1080p'];
        yield 'a blank quality counts as none' => ['  ', 2160, '2160p'];
        yield 'nothing held' => [null, null, ''];
    }

    /** A movie's video is told apart by its quality, else by its resolution, so its cell is not empty while anything holds either. */
    #[DataProvider('releases')]
    public function testAVideosReleaseIsItsQualityElseItsResolution(?string $quality, ?int $resolution, string $release): void
    {
        self::assertSame($release, NewSubtitleRowText::release($quality, $resolution));
    }

    /** @return iterable<string, array{string, ?string, string}> */
    public static function namesAfterVideos(): iterable
    {
        yield 'a name that starts with the video\'s name' => ['Copper Valley (2019) [Bluray-1080p].en.sdh.srt', 'Copper Valley (2019) [Bluray-1080p].mkv', '.en.sdh.srt'];
        yield 'a name that does not' => ['Copper.Valley.2019.English.srt', 'Copper Valley (2019) [Bluray-1080p].mkv', 'Copper.Valley.2019.English.srt'];
        yield 'no video known' => ['Copper Valley (2019).en.srt', null, 'Copper Valley (2019).en.srt'];
    }

    /** A subtitle file shows what its name says after its video's name, or its whole name when it does not start with it. */
    #[DataProvider('namesAfterVideos')]
    public function testAFileShowsTheEndOfItsNameAfterItsVideosName(string $fileName, ?string $videoFileName, string $shown): void
    {
        self::assertSame($shown, NewSubtitleRowText::nameAfterVideo($fileName, $videoFileName));
    }

    /** @return iterable<string, array{list<array{int, int}>, string, string}> */
    public static function filesOfSeveralEpisodes(): iterable
    {
        yield 'two in a row' => [[[2, 18], [2, 19]], 'S02E18-E19', ', S02E18-E19'];
        yield 'two that do not follow each other' => [[[2, 18], [2, 20]], 'S02E18, E20', ', S02E18, E20'];
        yield 'two of two seasons' => [[[1, 24], [2, 1]], 'S01E24, S02E01', ', S01E24, S02E01'];
        yield 'one' => [[[2, 3]], 'S02E03', ', Season 2, Episode 3'];
    }

    /** @param list<array{int, int}> $episodes */
    #[DataProvider('filesOfSeveralEpisodes')]
    public function testASubtitleOfSeveralEpisodesNamesEachOfThem(array $episodes, string $code, string $place): void
    {
        $listing = NewSubtitleListing::fromRow(['title' => 'Copper Valley', 'season' => $episodes[0][0], 'episode' => $episodes[0][1], 'episodes' => json_encode($episodes)]);

        self::assertSame($code, NewSubtitleRowText::episode($listing));
        self::assertSame($place, $listing->placeInTitle());
        self::assertSame('Bazarr downloaded English subtitles for Copper Valley' . $place . '.', BazarrArrivalSentence::of($listing, 'English'));
        self::assertSame('the English subtitle file ending in .en.srt of Copper Valley' . $place, SubtitleRequestName::of($listing, 'English', '.en.srt'));
    }

    private static function listing(string $kind, ?int $season): NewSubtitleListing
    {
        return new NewSubtitleListing(7, 16, null, 'Copper Valley - S02E03.en.srt', '/media/Copper Valley - S02E03.en.srt', NewSubtitleSource::Bazarr, NewSubtitleReason::New, '2026-11-28 10:00:00', null, 1, 'Copper Valley', 2019, $kind, $season, $season === null ? null : 3, language: 'EN');
    }
}
