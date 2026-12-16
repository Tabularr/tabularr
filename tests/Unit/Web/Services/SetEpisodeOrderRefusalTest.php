<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Models\Result;
use App\MediaServer\EpisodeOrders\OrderWish;
use App\MetadataProvider\MetadataProviderTitles;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\Web\Presenters\OrderPrediction;
use App\Web\Presenters\OrderPreview;
use App\Web\Services\EpisodeOrderReview;
use App\Web\Services\SetEpisodeOrderPreview;
use Tests\Support\EpisodeOrderDatabaseTest;

/**
 * Review 544: where Set Episode Order reads the list of an order and refuses it, because Plex now
 * reads the series as another show, the preview says it refused, so the Set panel of an Episode
 * Matching card says only why the order is not set rather than that Tabularr could not read the
 * list. The series, Some Show, has five episodes at TMDB, T1 to T5, which its files hold.
 */
final class SetEpisodeOrderRefusalTest extends EpisodeOrderDatabaseTest
{
    public function testAListOfAnotherShowIsARefusalThePanelGivesAlone(): void
    {
        foreach ([1 => 101, 2 => 102, 3 => 201, 4 => 202, 5 => 301] as $id => $file) {
            $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, name, air_date, fetched_at, created_at, updated_at)
                VALUES (1, 0, 'themoviedb', 1, {$id}, 'T{$id}', 'Episode T{$id}', '2019-01-0{$id}', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT OR REPLACE INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, provider_ids_json, proofs_json, joined, created_at, updated_at)
                VALUES ({$file}0, 'themoviedb', 'sure', 'T{$id}', '[\"T{$id}\"]', '[\"Name\"]', 1, '" . self::NOW . "', '" . self::NOW . "')");
        }
        $this->orders->lists['tvdbDvd'] = [];
        foreach (['O1', 'O2', 'O3', 'O4'] as $index => $id) {
            $this->orders->lists['tvdbDvd']['S01E0' . ($index + 1)] = 'plex://listed/' . $id;
            $this->orders->listed['plex://listed/' . $id] = ['date' => '2019-01-01', 'ids' => ['tmdb' => [$id]]];
        }

        $preview = $this->read('order:tvdbDvd');

        self::assertTrue($preview->refused, 'The list was read, and Set Episode Order refused the order.');
        self::assertSame(
            'Plex now matches this series to another show. If that show is wrong, choose Fix Match on the series in Plex.',
            OrderPrediction::sentences($preview, 'Plex'),
        );
    }

    /**
     * A card asks Plex nothing, so for a series whose item Plex shows under a new GUID its panel says only
     * that, and names another show with the Fix Match step only once a sync found that the GUID is one
     * (lab guest 1325, 2026-12-15: the panel said another show beside a dialog that could not check).
     */
    public function testACardSaysANewIdIsAnotherShowOnlyOnceASyncFoundSo(): void
    {
        $this->read('order:tvdbDvd');
        $this->exec("UPDATE mediaserver_titles SET guid = 'plex://show/feedface' WHERE remote_id = '900'");

        self::assertSame(
            'Plex shows this series under a new ID, and Tabularr could not check whether it is still the same show, because it knows the episode IDs of too few episodes of the series. Look at the series in Plex to see which show it is.',
            $this->onTheCard(),
            'With fewer than three episodes of the series no sync can check the ID, so the card promises none.',
        );
        $this->knowsEnoughEpisodes();
        self::assertSame('Plex shows this series under a new ID. The next sync of Plex checks whether it is still the same show.', $this->onTheCard());

        self::assertSucceeded($this->sameShowAnswers()->keep(2, '900', $this->orders->guid, 'tmdb:1', \App\MediaServer\EpisodeOrders\SameShowAnswerRepository::FAILED));
        self::assertStringContainsString('under a new ID', $this->onTheCard(), 'A check that failed found no other show.');

        self::assertSucceeded($this->sameShowAnswers()->keep(2, '900', $this->orders->guid, 'tmdb:1', \App\MediaServer\EpisodeOrders\SameShowAnswerRepository::ANOTHER));
        self::assertSame('Plex now matches this series to another show. If that show is wrong, choose Fix Match on the series in Plex.', $this->onTheCard());
    }

    private function onTheCard(): string
    {
        $connection = $this->service()->connection('plex-1');
        self::assertNotNull($connection);
        $asked = count($this->orders->reads);
        $read = self::assertSucceeded($this->service()->readMany($connection, [1 => OrderWish::of('order:tvdbDvd')], keptOnly: true));
        self::assertCount($asked, $this->orders->reads, 'A card asks Plex nothing.');

        return OrderPrediction::sentences(self::assertSucceeded($read[1]), 'Plex');
    }

    public function testAServerThatDidNotAnswerIsNoRefusal(): void
    {
        $this->orders->away = true;
        $this->orders->awayAs = \App\Connections\Registry\ConnectionFailure::Refused;

        self::assertFalse($this->read('order:tvdbDvd')->refused, 'Tabularr could not read the list, so the panel says so before why.');
    }

    private function read(string $wish): OrderPreview
    {
        $connection = $this->service()->connection('plex-1');
        self::assertNotNull($connection);
        $read = $this->service()->read($connection, 1, OrderWish::of($wish));
        self::assertTrue($read->isSuccess(), $read->getMessage());

        return $read->getValue();
    }

    private function service(): SetEpisodeOrderPreview
    {
        $review = self::createStub(EpisodeOrderReview::class);
        $review->method('linesFor')->willReturn(Result::successWithArray([]));

        return $this->preview($review);
    }

    protected function providerTitles(): MetadataProviderTitlesRegistry
    {
        $tmdb = self::createStub(MetadataProviderTitles::class);
        $tmdb->method('idScheme')->willReturn(ExternalIdScheme::Tmdb);

        return new MetadataProviderTitlesRegistry(['themoviedb' => $tmdb]);
    }
}
