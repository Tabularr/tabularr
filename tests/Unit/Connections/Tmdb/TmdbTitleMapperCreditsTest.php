<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Tmdb;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Connections\Tmdb\TmdbTitleMapper;
use App\MetadataProvider\Models\MetadataProviderCredit;
use PHPUnit\Framework\TestCase;

/**
 * How a TMDB answer's artwork paths and credits map onto the provider title: actors in billing
 * order up to the cast limit, then directors, writers and producers in the roles Plex writes.
 */
final class TmdbTitleMapperCreditsTest extends TestCase
{
    public function testActorsFollowTheirBillingOrderAndKeepEveryCharacterTheyPlay(): void
    {
        $credits = TmdbTitleMapper::credits([
            'cast' => [
                ['id' => 2, 'name' => 'Second', 'character' => 'B', 'order' => 1, 'profile_path' => '/b.jpg'],
                ['id' => 1, 'name' => 'First', 'character' => 'A', 'order' => 0, 'profile_path' => null],
                ['id' => 2, 'name' => 'Second', 'character' => 'C', 'order' => 4],
                ['id' => 0, 'name' => 'No Id', 'order' => 2],
                ['id' => 3, 'name' => '', 'order' => 3],
            ],
        ]);

        self::assertEquals([
            new MetadataProviderCredit('1', 'First', 'actor', 'A', ''),
            new MetadataProviderCredit('2', 'Second', 'actor', 'B / C', '/b.jpg'),
        ], $credits);
    }

    public function testTheCastStopsAtTheLimit(): void
    {
        $cast = [];
        for ($i = 1; $i <= SettingsRegistry::METADATA_PROVIDER_CAST_LIMIT + 5; $i++) {
            $cast[] = ['id' => $i, 'name' => 'Actor ' . $i, 'order' => $i];
        }

        self::assertCount(SettingsRegistry::METADATA_PROVIDER_CAST_LIMIT, TmdbTitleMapper::credits(['cast' => $cast]));
    }

    public function testDirectorsProducersAndTheWritingDepartmentBecomeCreditsAndOtherCrewDoesNot(): void
    {
        $credits = TmdbTitleMapper::credits([
            'crew' => [
                ['id' => 10, 'name' => 'Director', 'job' => 'Director', 'department' => 'Directing'],
                ['id' => 11, 'name' => 'Writer', 'job' => 'Screenplay', 'department' => 'Writing'],
                ['id' => 11, 'name' => 'Writer', 'job' => 'Novel', 'department' => 'Writing'],
                ['id' => 12, 'name' => 'Producer', 'job' => 'Producer', 'department' => 'Production'],
                ['id' => 13, 'name' => 'Executive', 'job' => 'Executive Producer', 'department' => 'Production'],
                ['id' => 14, 'name' => 'Composer', 'job' => 'Original Music Composer', 'department' => 'Sound'],
            ],
        ]);

        self::assertSame(
            [['10', 'director'], ['11', 'writer'], ['12', 'producer']],
            array_map(static fn(MetadataProviderCredit $credit): array => [$credit->personId, $credit->role], $credits),
        );
    }

    public function testAnAnswerCarriesItsArtworkPathsAndCreditsOnlyWhenAsked(): void
    {
        $answer = ['id' => 550, 'title' => 'Fight Club', 'poster_path' => '/poster.jpg', 'backdrop_path' => 'not-a-path'];

        $without = TmdbTitleMapper::title($answer, MediaKind::Movie, 'US');
        $with = TmdbTitleMapper::title($answer + ['credits' => ['cast' => [], 'crew' => []]], MediaKind::Movie, 'US');

        self::assertSame('/poster.jpg', $without->posterPath);
        self::assertSame('', $without->backdropPath);
        self::assertNull($without->credits);
        self::assertSame([], $with->credits);
    }

    public function testTheAppendsAskForCreditsOnlyWhenWanted(): void
    {
        self::assertSame('external_ids,alternative_titles,release_dates', TmdbTitleMapper::appendsFor(MediaKind::Movie));
        self::assertSame('external_ids,alternative_titles,content_ratings,episode_groups,credits', TmdbTitleMapper::appendsFor(MediaKind::Series, true));
    }

    /** An answer that leaves its episode groups out says nothing of the groups. */
    public function testARecordWithoutItsGroupsIsNotWhole(): void
    {
        self::assertTrue(TmdbTitleMapper::title(['id' => 1, 'episode_groups' => ['results' => []]], MediaKind::Series, 'US')->episodeOrdersWhole);
        self::assertFalse(TmdbTitleMapper::title(['id' => 1], MediaKind::Series, 'US')->episodeOrdersWhole);
        self::assertFalse(TmdbTitleMapper::title(['id' => 1, 'episode_groups' => []], MediaKind::Series, 'US')->episodeOrdersWhole);
        self::assertTrue(TmdbTitleMapper::title(['id' => 1], MediaKind::Movie, 'US')->episodeOrdersWhole);
    }
}
