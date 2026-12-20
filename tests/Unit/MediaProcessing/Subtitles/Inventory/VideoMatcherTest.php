<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Inventory;

use App\MediaProcessing\Subtitles\Inventory\EpisodeEvidenceParser;
use App\MediaProcessing\Subtitles\Inventory\MatchEvidenceKind;
use App\MediaProcessing\Subtitles\Inventory\MatchOutcome;
use App\MediaProcessing\Subtitles\Inventory\VideoMatch;
use App\MediaProcessing\Subtitles\Inventory\VideoMatchCandidate;
use App\MediaProcessing\Subtitles\Inventory\VideoMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The matcher over the mockup's season: eight episodes of one show, plus a second season's
 * episode 5 where a test needs a name that names no season to meet two videos.
 */
final class VideoMatcherTest extends TestCase
{
    private VideoMatcher $matcher;

    protected function setUp(): void
    {
        $this->matcher = new VideoMatcher(new EpisodeEvidenceParser());
    }

    /** @return iterable<string, array{string, int, MatchEvidenceKind, string}> */
    public static function evidenceCases(): iterable
    {
        yield 'exact stem' => ['Harbor Lights - S01E04 - The Tide Table.en.srt', 4, MatchEvidenceKind::ExactStem, 'Same name as the video'];
        yield 'SxxEyy' => ['Harbor.Lights.S01E04.English.SDH.srt', 4, MatchEvidenceKind::SeasonEpisode, 'S01E04 in the name'];
        yield 'NxNN' => ['Harbor Lights 1x03 [English].srt', 3, MatchEvidenceKind::CrossNotation, '1x03 in the name'];
        yield 'E number' => ['Harbor Lights E07.srt', 7, MatchEvidenceKind::EpisodeNumber, 'E07 in the name'];
        yield 'bare number' => ['HL_07_forced.srt', 7, MatchEvidenceKind::EpisodeNumber, '07 in the name'];
    }

    #[DataProvider('evidenceCases')]
    public function testMatchesWithEachEvidenceKind(string $name, int $videoId, MatchEvidenceKind $kind, string $label): void
    {
        $match = $this->matcher->match($name, self::season());

        self::assertTrue($match->isMatched(), $match->reason);
        self::assertSame([$videoId], self::ids($match));
        self::assertSame($kind, $match->evidence?->kind);
        self::assertSame($label, $match->evidence->label());
    }

    public function testEpisodeWordMatchesWithinOneSeason(): void
    {
        $match = $this->matcher->match('harbor lights ep 5.ass', self::season());

        self::assertSame([5], self::ids($match));
        self::assertSame('ep 5 in the name', $match->evidence?->label());
    }

    public function testAUserPlacementWinsOverTheName(): void
    {
        $match = $this->matcher->match('Harbor.Lights.S01E04.srt', self::season(), placedVideoId: 8);

        self::assertSame([8], self::ids($match));
        self::assertSame(MatchEvidenceKind::UserPlacement, $match->evidence?->kind);
        self::assertSame('Placed by you', $match->evidence->label());
    }

    public function testAPlacementOnAVideoOutsideTheCandidatesIsIgnored(): void
    {
        $match = $this->matcher->match('Harbor.Lights.S01E04.srt', self::season(), placedVideoId: 99);

        self::assertSame(MatchEvidenceKind::SeasonEpisode, $match->evidence?->kind);
    }

    public function testTheStemWinsOverAnEpisodeCodeThatDisagrees(): void
    {
        // A sidecar follows its video's name even when a stray code inside it names another.
        $match = $this->matcher->match('Harbor Lights - S01E04 - The Tide Table.S01E05.en.srt', self::season());

        self::assertSame([4], self::ids($match));
        self::assertTrue($match->evidence?->followsVideoName());
    }

    public function testTheLongestStemWins(): void
    {
        $candidates = [
            new VideoMatchCandidate(1, 'Film', []),
            new VideoMatchCandidate(2, 'Film.Part2', []),
        ];

        self::assertSame([2], self::ids($this->matcher->match('Film.Part2.en.srt', $candidates)));
        self::assertSame([1], self::ids($this->matcher->match('Film.en.srt', $candidates)));
    }

    public function testVideosSharingAStemAllClaimTheFile(): void
    {
        $candidates = [
            new VideoMatchCandidate(1, 'Film', []),
            new VideoMatchCandidate(2, 'film', []),
        ];

        self::assertSame([1, 2], self::ids($this->matcher->match('FILM.en.srt', $candidates)));
    }

    public function testAStemNeedsADotAfterIt(): void
    {
        $candidates = [new VideoMatchCandidate(1, 'Film', [])];

        $match = $this->matcher->match('Film 2.en.srt', $candidates);

        self::assertFalse($match->isMatched());
    }

    public function testTwoEpisodesInOneNameAreAmbiguous(): void
    {
        $match = $this->matcher->match('Harbor.Lights.S01E06E07.srt', self::season());

        self::assertSame(MatchOutcome::Ambiguous, $match->outcome);
        self::assertSame('The name holds 2 episodes, S01E06 and S01E07.', $match->reason);
        self::assertSame([], $match->videos);
        self::assertNull($match->evidence);
    }

    public function testTwoEpisodesMatchADoubleEpisodeVideo(): void
    {
        $candidates = [...self::season(), new VideoMatchCandidate(67, 'Harbor Lights - S01E06-E07', [[1, 6], [1, 7]])];

        self::assertSame([67], self::ids($this->matcher->match('Harbor.Lights.S01E06E07.srt', $candidates)));
    }

    public function testOneEpisodeOfADoubleEpisodeVideoMatchesIt(): void
    {
        $candidates = [new VideoMatchCandidate(67, 'Double', [[1, 6], [1, 7]])];

        self::assertSame([67], self::ids($this->matcher->match('Harbor.Lights.S01E07.srt', $candidates)));
    }

    /** Episode 1 of two seasons is two episodes, so the name matches only a video of those two. */
    public function testANameOfOneEpisodeNumberInTwoSeasonsNamesTwoEpisodes(): void
    {
        $name = 'Harbor.Lights.S01E01.S02E01.srt';

        self::assertSame([67], self::ids($this->matcher->match($name, [new VideoMatchCandidate(67, 'Premieres', [[1, 1], [2, 1]])])));
        self::assertNotSame(MatchOutcome::Matched, $this->matcher->match($name, [new VideoMatchCandidate(68, 'More', [[1, 1], [2, 1], [2, 2]])])->outcome);
    }

    /** A video of S01E24 and S02E01 holds neither S01E01 nor S02E24. */
    public function testAVideoOfTwoSeasonsMatchesEachEpisodeInItsOwnSeason(): void
    {
        $candidates = [new VideoMatchCandidate(67, 'Finale', [[1, 24], [2, 1]])];

        self::assertSame([67], self::ids($this->matcher->match('Harbor.Lights.S01E24.srt', $candidates)));
        self::assertSame([67], self::ids($this->matcher->match('Harbor.Lights.S02E01.srt', $candidates)));
        self::assertSame(MatchOutcome::NoVideo, $this->matcher->match('Harbor.Lights.S01E01.srt', $candidates)->outcome);
        self::assertSame(MatchOutcome::NoVideo, $this->matcher->match('Harbor.Lights.S02E24.srt', $candidates)->outcome);
    }

    public function testTwoVideosOfOneEpisodeAreAmbiguous(): void
    {
        $candidates = [...self::season(), new VideoMatchCandidate(40, 'Harbor Lights - S01E04 - 720p', [[1, 4]])];

        $match = $this->matcher->match('Harbor.Lights.S01E04.srt', $candidates);

        self::assertSame(MatchOutcome::Ambiguous, $match->outcome);
        self::assertSame('2 videos match S01E04.', $match->reason);
    }

    public function testAnEpisodeWithoutASeasonIsAmbiguousAcrossSeasons(): void
    {
        $candidates = [...self::season(), new VideoMatchCandidate(205, 'Harbor Lights - S02E05', [[2, 5]])];

        $match = $this->matcher->match('harbor lights ep 5.ass', $candidates);

        self::assertSame(MatchOutcome::Ambiguous, $match->outcome);
        self::assertSame('2 videos match episode 5.', $match->reason);
    }

    public function testTheSeasonMustAgree(): void
    {
        $match = $this->matcher->match('Harbor.Lights.S02E04.srt', self::season());

        self::assertSame(MatchOutcome::NoVideo, $match->outcome);
        self::assertSame('No video matches S02E04.', $match->reason);
    }

    public function testTwoSeasonsInOneNameAreAmbiguous(): void
    {
        $match = $this->matcher->match('Show.S01E04.S02E04.srt', self::season());

        self::assertSame(MatchOutcome::Ambiguous, $match->outcome);
        self::assertSame('The name holds 2 episodes, S01E04 and S02E04.', $match->reason);
    }

    public function testThreeEpisodesAreListed(): void
    {
        $match = $this->matcher->match('Show.S01E01-E03.srt', self::season());

        self::assertSame('The name holds 3 episodes, S01E01, S01E02, and S01E03.', $match->reason);
    }

    public function testANameWithNoEpisodeNeedsAVideo(): void
    {
        $match = $this->matcher->match('subs_final.srt', self::season());

        self::assertSame(MatchOutcome::NoEvidence, $match->outcome);
        self::assertSame('No episode number in the name.', $match->reason);
    }

    public function testAMovieIsNeverMatchedByNumber(): void
    {
        $candidates = [new VideoMatchCandidate(1, 'Toy Story 3 (2010)', [])];

        $match = $this->matcher->match('Toy.Story.3.en.srt', $candidates);

        self::assertSame(MatchOutcome::NoVideo, $match->outcome);
    }

    public function testMatchManyAnswersEveryFileByName(): void
    {
        $matches = $this->matcher->matchMany(
            ['Harbor Lights - S01E02 - Low Water.en.srt', 'subs_final.srt', 'Harbor.Lights.S01E08.spa.srt'],
            self::season(),
        );

        self::assertSame(['Harbor Lights - S01E02 - Low Water.en.srt', 'subs_final.srt', 'Harbor.Lights.S01E08.spa.srt'], array_keys($matches));
        self::assertSame([2], self::ids($matches['Harbor Lights - S01E02 - Low Water.en.srt']));
        self::assertFalse($matches['subs_final.srt']->isMatched());
        self::assertSame([8], self::ids($matches['Harbor.Lights.S01E08.spa.srt']));
    }

    /** @return list<VideoMatchCandidate> */
    private static function season(): array
    {
        $titles = [1 => 'Pilot Light', 'Low Water', "The Keeper's Log", 'The Tide Table', 'Fog Signal', 'Salt', 'Undertow', 'Landfall'];
        $candidates = [];
        foreach ($titles as $episode => $title) {
            $candidates[] = new VideoMatchCandidate($episode, sprintf('Harbor Lights - S01E%02d - %s', $episode, $title), [[1, $episode]]);
        }

        return $candidates;
    }

    /** @return list<int|null> */
    private static function ids(VideoMatch $match): array
    {
        return array_map(static fn(VideoMatchCandidate $candidate): ?int => $candidate->videoId, $match->videos);
    }
}
