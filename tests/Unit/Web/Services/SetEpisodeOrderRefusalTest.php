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
