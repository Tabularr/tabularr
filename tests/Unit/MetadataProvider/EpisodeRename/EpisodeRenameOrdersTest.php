<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\EpisodeRename;

use App\Core\Models\Result;
use App\MetadataProvider\EpisodeOrderChain;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderRepository;
use App\MetadataProvider\EpisodeRename\EpisodeRenameOrders;
use App\MetadataProvider\MetadataProviderTitles;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\EpisodeOrderSource;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\ResolvedEpisodeOrder;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\Support\EpisodeRenameDatabaseTest;

/** Which of TMDB's stored orders a series is renamed to. */
#[CoversClass(EpisodeRenameOrders::class)]
final class EpisodeRenameOrdersTest extends EpisodeRenameDatabaseTest
{
    private ?ResolvedEpisodeOrder $own = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, position, provider_id, fetched_at, created_at, updated_at)
            VALUES (1, 3, 'themoviedb', 1, 13, 1, 'e', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
    }

    public function testTheListAPassFetchedIsTheOrderItWasAskedIn(): void
    {
        self::assertSame(['TMDB Aired', '1:13', ''], $this->found('aired'));
        self::assertSame(['TMDB Aired', '1:13', ''], $this->found('series'));
        self::assertSame(['', null, 'TMDB\'s DVD order was not fetched for this series'], $this->found('dvd'));
    }

    public function testAStoredOrderIsTakenByItsKindAndAGroupByItsId(): void
    {
        $this->stored('dvd', 'd1', 'DVD Order', 4);
        $this->stored('alternate', 'g1', 'Seasons', 2);
        $this->stored('alternate', 'g2', 'Arcs', 3);
        self::assertSame(['TMDB DVD Order', '4:1', ''], $this->found('dvd'));

        $this->own = new ResolvedEpisodeOrder(EpisodeOrder::Alternate, EpisodeOrderSource::User, 'Arcs', 'g2');
        self::assertSame(['TMDB Arcs', '3:1', ''], $this->found('series'));
        $this->own = new ResolvedEpisodeOrder(EpisodeOrder::Alternate, EpisodeOrderSource::MediaServer, 'seasons');
        self::assertSame(['TMDB Seasons', '2:1', ''], $this->found('series'));
        $this->own = new ResolvedEpisodeOrder(EpisodeOrder::Alternate, EpisodeOrderSource::User, 'Gone', 'g9');
        self::assertSame(['', null, 'TMDB\'s Gone order was not fetched for this series'], $this->found('series'));
    }

    public function testAnOrderThatOnlyFailedIsNoOrder(): void
    {
        $this->stored('dvd', 'd1', 'DVD Order', 4);
        $this->exec("UPDATE metadataprovider_episode_orders SET members_json = '[]', seasons_json = '{}', failure = 'TMDB did not answer', failures = 1");

        self::assertSame(['', null, 'TMDB\'s DVD order was not fetched for this series'], $this->found('dvd'));
    }

    public function testAGroupOfAKindIsNotTmdbsOwnOrderOfThatKind(): void
    {
        $this->stored('absolute', 'g1', 'Fan Absolute', 2);

        self::assertNull($this->found('absolute')[1]);
    }

    public function testAnOrderTmdbDoesNotOfferIsNoneAndNoOtherTakesItsPlace(): void
    {
        $this->exec("UPDATE metadataprovider_titles SET episode_order_request = 'dvd', episode_order_fell_back = 1");

        self::assertNull($this->found('dvd')[1]);
    }

    public function testASeriesWithoutTmdbsEpisodesSaysSo(): void
    {
        $this->exec('UPDATE metadataprovider_titles SET episodes_fetched_at = NULL');

        self::assertSame(['', null, 'TMDB has no episodes of this series'], $this->found('aired'));
    }

    private function stored(string $order, string $id, string $name, int $season): void
    {
        $this->exec("INSERT INTO metadataprovider_episode_orders (media_title_id, connection_id, service, episode_order, order_id, name, members_json, seasons_json, fetched_at, created_at, updated_at)
            VALUES (1, 3, 'themoviedb', '{$order}', '{$id}', '{$name}', '[[{$season},1,null,\"e\"]]', '{\"{$season}\":1}', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
    }

    /** @return array{0: string, 1: string|null, 2: string} The label, the place of episode e, and the reason. */
    private function found(string $choice): array
    {
        $chain = self::createStub(EpisodeOrderChain::class);
        $chain->method('resolve')->willReturn(Result::successWithArray([1 => $this->own ?? new ResolvedEpisodeOrder(EpisodeOrder::Aired, EpisodeOrderSource::Default)]));
        $titles = self::createStub(MetadataProviderTitles::class);
        $titles->method('idScheme')->willReturn(ExternalIdScheme::Tmdb);
        $orders = new EpisodeRenameOrders($this->renameRepository(), new EpisodeOrderRepository($this->main, $this->logger, $this->factory), $chain, $this->map(), new MetadataProviderTitlesRegistry(['themoviedb' => $titles]));
        $found = $orders->of(1, $choice);
        self::assertTrue($found->isSuccess(), $found->getMessage());
        ['label' => $label, 'members' => $members, 'reason' => $reason] = $found->getValue();

        return [$label, $members?->places()['e'][0] ?? null, $reason];
    }
}
