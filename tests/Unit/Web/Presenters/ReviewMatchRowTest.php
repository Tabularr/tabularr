<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\Model\MediaKind;
use App\MetadataProvider\Matching\MatchEvidence;
use App\Web\Presenters\ReviewMatchRow;
use PHPUnit\Framework\TestCase;

/** One title on Metadata Matches: its state badge, its facts and its id links. */
final class ReviewMatchRowTest extends TestCase
{
    public function testASeriesStatesItsRuntimeLanguagesAndEpisodes(): void
    {
        $row = self::row(MediaKind::Series, new MatchEvidence([1 => 10, 2 => 8], 2580.0, ['en', 'ja', 'fr', 'de']));

        self::assertSame(['43m', 'EN, JA, FR', '2 seasons, 18 episodes'], $row->facts());
        self::assertSame('Series', $row->kindLabel());
    }

    public function testAMovieStatesNoEpisodesAndNothingItsFilesDoNotSay(): void
    {
        self::assertSame([], self::row(MediaKind::Movie, new MatchEvidence())->facts());
        self::assertSame(['2h 16m'], self::row(MediaKind::Movie, new MatchEvidence([1 => 3], 8160.0))->facts());
    }

    public function testTheBadgeNamesTheProviderAndADecisionStands(): void
    {
        $notOn = self::row(MediaKind::Movie, new MatchEvidence(), 'not_on_provider');
        self::assertSame('Not on TMDB', $notOn->stateLabel());
        self::assertTrue($notOn->decided());

        self::assertTrue(self::row(MediaKind::Movie, new MatchEvidence(), 'confirmed')->decided());
        self::assertFalse(self::row(MediaKind::Movie, new MatchEvidence(), 'review')->decided());
        self::assertSame('Fetch Failed', self::row(MediaKind::Movie, new MatchEvidence(), 'fetch_failed')->stateLabel());
        self::assertSame('Not Searched', self::row(MediaKind::Movie, new MatchEvidence(), 'unknown')->stateLabel());
    }

    public function testEachIdLinksToItsSiteUnderTheProvidersName(): void
    {
        $row = self::row(MediaKind::Movie, new MatchEvidence(), ids: ['tmdb_id' => '603', 'imdb_id' => 'tt0133093']);

        $links = $row->idLinks();

        self::assertSame(['TMDB', 'IMDb'], array_column($links, 'label'));
        self::assertSame(['603', 'tt0133093'], array_column($links, 'id'));
        self::assertStringContainsString('themoviedb.org/movie/603', $links[0]['url']);
        self::assertStringContainsString('imdb.com/title/tt0133093', $links[1]['url']);
    }

    /** @param array<string, string> $ids */
    private static function row(MediaKind $kind, MatchEvidence $evidence, string $state = 'review', array $ids = []): ReviewMatchRow
    {
        return new ReviewMatchRow(
            titleId: 1,
            service: 'themoviedb',
            label: 'TMDB',
            title: 'The Matrix',
            folder: '/media/Movies/The Matrix (1999)',
            kind: $kind,
            year: 1999,
            poster: '',
            evidence: $evidence,
            ids: $ids,
            otherNames: [],
            state: $state,
            posters: false,
            candidates: [],
            idLabels: ['tmdb_id' => 'TMDB', 'tvdb_id' => 'TheTVDB'],
        );
    }
}
