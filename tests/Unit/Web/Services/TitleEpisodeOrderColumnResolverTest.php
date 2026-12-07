<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\Registry\ProviderAvailability;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\EpisodeOrderChain;
use App\MetadataProvider\MetadataProviderEpisodesRegistry;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\EpisodeOrderSource;
use App\MetadataProvider\Models\ResolvedEpisodeOrder;
use App\Web\Models\MediaTableRow;
use App\Web\Services\TitleEpisodeOrderColumnResolver;
use PHPUnit\Framework\TestCase;
use Tests\Support\MetadataProvider\FakeMetadataProviderEpisodes;
use Tests\Support\StubConnectionRegistry;

/**
 * The Title group's Episode Order column names the order Tabularr uses for each series, as its
 * detail panel resolves it, once when every metadata provider resolves the same order and per
 * provider when they differ, with a tooltip that says where each order comes from.
 */
final class TitleEpisodeOrderColumnResolverTest extends TestCase
{
    private const string KEY = 'col_title_episode_order';

    public function testEachSeriesShowsTheOrderTabularrUsesAndWhereItComesFrom(): void
    {
        $resolver = $this->resolver(['thetvdb', 'themoviedb'], [
            'thetvdb'    => [
                1 => new ResolvedEpisodeOrder(EpisodeOrder::Dvd, EpisodeOrderSource::MediaManager),
                2 => new ResolvedEpisodeOrder(EpisodeOrder::Aired, EpisodeOrderSource::Default),
            ],
            'themoviedb' => [
                1 => new ResolvedEpisodeOrder(EpisodeOrder::Dvd, EpisodeOrderSource::MediaManager),
                2 => new ResolvedEpisodeOrder(EpisodeOrder::Alternate, EpisodeOrderSource::MediaServer, 'Netflix', 'group-1'),
            ],
        ]);

        $rows = $resolver->resolve([self::row(1, '1'), self::row(2, '2'), self::row(3, null)], ['file.filename', 'title.episode_order']);

        self::assertSame('DVD', $rows[0]->extra[self::KEY]);
        self::assertSame("TVDB fetches this series in the DVD order (matches Sonarr).\nTMDB fetches this series in the DVD order (matches Sonarr).", $rows[0]->extra[self::KEY . '_why']);
        self::assertSame('TVDB: Aired; TMDB: Netflix', $rows[1]->extra[self::KEY], 'Providers that differ are each named.');
        self::assertSame("TVDB fetches this series in the Aired order (the default).\nTMDB fetches this series in the Netflix order (from the media server).", $rows[1]->extra[self::KEY . '_why'], 'The media server named this TMDB episode group by its id.');
        self::assertSame(['', ''], [$rows[2]->extra[self::KEY], $rows[2]->extra[self::KEY . '_why']], 'A movie or a file of no title shows nothing.');
    }

    public function testWithNoProviderTheCellShowsWhatTheChainResolvesWithoutOne(): void
    {
        $resolver = $this->resolver([], ['' => [1 => new ResolvedEpisodeOrder(EpisodeOrder::Absolute, EpisodeOrderSource::Library)]]);

        $rows = $resolver->resolve([self::row(1, '1')], ['title.episode_order']);

        self::assertSame(['Absolute', 'Tabularr uses the Absolute order for this series (the library\'s default).'], [$rows[0]->extra[self::KEY], $rows[0]->extra[self::KEY . '_why']]);
    }

    public function testAPageWithoutTheColumnIsLeftAsItIs(): void
    {
        $chain = $this->createMock(EpisodeOrderChain::class);
        $chain->expects(self::never())->method('resolve');
        $resolver = new TitleEpisodeOrderColumnResolver($chain, new MetadataProviderEpisodesRegistry([]), new ProviderAvailability(StubConnectionRegistry::of([])), new ResultHandler(self::createStub(LoggerInterface::class)));

        $rows = $resolver->resolve([self::row(1, '1')], ['file.filename']);

        self::assertSame('1', $rows[0]->extra[self::KEY]);
    }

    /**
     * @param list<string> $providers the metadata provider types with a usable connection
     * @param array<string, array<int, ResolvedEpisodeOrder>> $orders the chain's answer per provider type
     */
    private function resolver(array $providers, array $orders): TitleEpisodeOrderColumnResolver
    {
        $chain = self::createStub(EpisodeOrderChain::class);
        $chain->method('resolve')->willReturnCallback(static fn(string $service, array $titleIds): Result => Result::successWithArray(
            array_filter($orders[$service] ?? [], static fn(int $id): bool => in_array($id, $titleIds, true), ARRAY_FILTER_USE_KEY),
            'Resolved.',
            LogLevel::Debug,
        ));
        $episodes = [];
        foreach ($providers as $type) {
            $episodes[$type] = new FakeMetadataProviderEpisodes();
        }

        return new TitleEpisodeOrderColumnResolver(
            $chain,
            new MetadataProviderEpisodesRegistry($episodes),
            new ProviderAvailability(StubConnectionRegistry::of(array_map(StubConnectionRegistry::connection(...), $providers))),
            new ResultHandler(self::createStub(LoggerInterface::class)),
        );
    }

    private static function row(int $id, ?string $titleId): MediaTableRow
    {
        return MediaTableRow::fromRow(['id' => $id, 'filename' => 'f' . $id . '.mkv', self::KEY => $titleId]);
    }
}
