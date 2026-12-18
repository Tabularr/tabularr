<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\Repositories;

use App\Core\Database\Schema\RuntimeSchema;
use App\Library\Owed\OwedWorkLedger;
use App\MetadataProvider\Repositories\MetadataProviderOwedFetchRepository;
use Tests\Support\LibraryMutationDatabaseTest;

/** Each connection owes its own titles, and its answer settles only its own rows. */
final class MetadataProviderOwedFetchRepositoryTest extends LibraryMutationDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        foreach (RuntimeSchema::metadataProviderOwedFetchStatements() as $sql) {
            $this->exec($sql);
        }
    }

    public function testOneConnectionsSettleLeavesAnotherConnectionsRowOfTheSameTitle(): void
    {
        $owed = new MetadataProviderOwedFetchRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory));
        self::assertTrue($owed->owe([3, 4, 0], [2, 1, 0, 2])->isSuccess());

        self::assertSame([1 => false, 2 => false], $owed->owed(3)->getValue());
        self::assertSame([1 => false, 2 => false], $owed->owed(4)->getValue());

        self::assertTrue($owed->settle(3, [1, 2])->isSuccess());

        self::assertSame([], $owed->owed(3)->getValue());
        self::assertSame([1 => false, 2 => false], $owed->owed(4)->getValue(), 'TheTVDB still owes both titles after TMDB answered.');
    }

    /**
     * A next try farther ahead than the longest wait a failure sets was set while the clock ran
     * ahead, and the fetch is due now. One within the waits still waits.
     */
    public function testATryFartherAheadThanAnyWaitIsDueAfterTheClockIsSetBack(): void
    {
        $owed = new MetadataProviderOwedFetchRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory));
        $this->exec("INSERT INTO runtime.metadataprovider_owed_fetches (connection_id, media_title_id, owed_at, failures, next_try_at) VALUES
            (3, 5, '2026-11-01 00:00:00', 1, '2027-11-01 00:00:00'), (3, 6, '2026-11-01 00:00:00', 3, '2026-11-03 00:00:00')");

        self::assertSame([5 => false], $owed->owed(3, '2026-11-01 01:00:00')->getValue());
        self::assertSame(64 * 3600, MetadataProviderOwedFetchRepository::longestWaitSeconds());
    }

    public function testOwingATitleAgainKeepsItsPlaceInTheQueue(): void
    {
        $owed = new MetadataProviderOwedFetchRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory));
        $this->exec("INSERT INTO runtime.metadataprovider_owed_fetches (connection_id, media_title_id, owed_at) VALUES (3, 5, '2026-11-01 00:00:00')");

        self::assertTrue($owed->owe([3], [4, 5])->isSuccess());

        self::assertSame([5, 4], array_keys($owed->owed(3)->getValue()), 'The older debt is worked first.');
    }

    /**
     * A title kept owed after a failure that passes keeps the failure count and the wait it
     * already has, so a provider that answers it badly every time still reaches the limit, and a
     * title not owed yet is owed.
     */
    public function testKeepingATitleOwedKeepsItsFailuresAndOwesANewOne(): void
    {
        $owed = new MetadataProviderOwedFetchRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory));
        $this->exec("INSERT INTO runtime.metadataprovider_owed_fetches (connection_id, media_title_id, owed_at, failures, next_try_at, credits) VALUES (3, 5, '2026-11-01 00:00:00', 2, '2999-01-01 00:00:00', 1)");

        self::assertTrue($owed->keepOwed(3, [5, 6])->isSuccess());

        self::assertSame(
            [['media_title_id' => 5, 'failures' => 2, 'next_try_at' => '2999-01-01 00:00:00', 'credits' => 1], ['media_title_id' => 6, 'failures' => 0, 'next_try_at' => null, 'credits' => 0]],
            $this->rows('SELECT media_title_id, failures, next_try_at, credits FROM runtime.metadataprovider_owed_fetches WHERE connection_id = 3 ORDER BY media_title_id'),
        );
    }

    /**
     * A provider turned on owes every movie and series title it holds no answer for, so the next
     * plain scan searches the ones no source names. A title it answered, a music title, and a title
     * it already owes keep their state.
     */
    public function testAConnectionOwesEveryMovieAndSeriesTitleItHoldsNoAnswerFor(): void
    {
        $owed = new MetadataProviderOwedFetchRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory));
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES
            (1, 'Answered', '/m/Answered', 'movie', '2026-11-01', '2026-11-01'),
            (2, 'Film', '/m/Film', 'movie', '2026-11-01', '2026-11-01'),
            (3, 'Show', '/s/Show', 'series', '2026-11-01', '2026-11-01'),
            (4, 'Album', '/a/Album', 'album', '2026-11-01', '2026-11-01'),
            (5, 'Owed', '/m/Owed', 'movie', '2026-11-01', '2026-11-01'),
            (6, 'Other', '/m/Other', 'movie', '2026-11-01', '2026-11-01')");
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, created_at, updated_at) VALUES
            (1, 3, 'tmdb', '10', 'search', '2026-11-01', '2026-11-01', '2026-11-01'),
            (6, 4, 'tvdb', '11', 'search', '2026-11-01', '2026-11-01', '2026-11-01')");
        $this->exec("INSERT INTO runtime.metadataprovider_owed_fetches (connection_id, media_title_id, owed_at, failures) VALUES (3, 5, '2026-10-01 00:00:00', 2)");

        $result = $owed->oweUnanswered(3);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            [['media_title_id' => 2, 'failures' => 0], ['media_title_id' => 3, 'failures' => 0], ['media_title_id' => 5, 'failures' => 2], ['media_title_id' => 6, 'failures' => 0]],
            $this->rows('SELECT media_title_id, failures FROM runtime.metadataprovider_owed_fetches WHERE connection_id = 3 ORDER BY media_title_id'),
        );
    }

    /**
     * A title owed with credits keeps the flag when an id change owes it again without them,
     * and a plain debt gains the flag when the title loses its cast.
     */
    public function testACreditsDebtSurvivesAPlainDebtOfTheSameTitle(): void
    {
        $owed = new MetadataProviderOwedFetchRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory));

        self::assertTrue($owed->owe([3], [7], credits: true)->isSuccess());
        self::assertTrue($owed->owe([3], [7, 8])->isSuccess());
        self::assertSame([7 => true, 8 => false], $owed->owed(3)->getValue());

        self::assertTrue($owed->owe([3], [8], credits: true)->isSuccess());
        self::assertSame([7 => true, 8 => true], $owed->owed(3)->getValue());
    }
}
