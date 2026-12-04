<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\Config;
use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\TitleSearch;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\EpisodeGuard\ShownEpisodeRepository;
use App\Library\EpisodeGuard\ShownEpisodeSeries;
use App\Web\Services\MediaRowEnricher;
use App\Web\Services\WrongEpisodeReview;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * The notice on a series' Order tab says what one media server shows wrong, in the words of the
 * Shows Another Episode switch on the Metadata page of Settings, and what each media server shows is kept
 * until the database changes.
 *
 * Mirrors: src/Web/Services/WrongEpisodeReview.php
 */
final class WrongEpisodeReviewTest extends LibraryMutationDatabaseTest
{
    use \Tests\Support\Database\SharedCountsOnTheDatabase;

    public function testTheNoticeSaysTheServerShowsTheWrongEpisode(): void
    {
        self::assertSame('Plex shows the wrong episode for 2 files and no episode for 1 file.', WrongEpisodeReview::sentence('Plex', 2, 1));
        self::assertSame('Emby shows the wrong episode for 1 file.', WrongEpisodeReview::sentence('Emby', 1, 0));
        self::assertSame('Jellyfin shows no episode for 3 files.', WrongEpisodeReview::sentence('Jellyfin', 0, 3));
        self::assertSame('', WrongEpisodeReview::sentence('Plex', 0, 0));
    }

    /**
     * The overview and the Matches list read what each media server shows on every page of Metadata
     * Matches, and adding up each server's episodes reads every series row the server holds, so
     * the answer is kept until the database changes, and a failed read is never kept.
     */
    public function testWhatEachMediaServerShowsIsKeptUntilTheDatabaseChanges(): void
    {
        $state = new \stdClass();
        $state->reads = 0;
        $state->fails = false;
        $shown = self::createStub(ShownEpisodeRepository::class);
        $shown->method('servers')->willReturnCallback(function () use ($state): Result {
            $this->standInRead();
            $state->reads++;

            return $state->fails
                ? Result::databaseFailure('The servers could not be read.')
                : Result::successWithArray([['connectionId' => 2, 'name' => 'Plex', 'shown' => 100 + $state->reads, 'wrong' => 3]]);
        });
        $review = new WrongEpisodeReview(
            $shown,
            self::createStub(MediaRowEnricher::class),
            self::createStub(Config::class),
            $this->sharedCounts($this->main, $this->logger),
        );

        $first = $review->servers()->getValue();
        self::assertSame($first, $review->servers()->getValue());
        self::assertSame(1, $state->reads, 'The second page is answered from what the first read.');

        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'plex-2', 'Plex', 'plex')");
        self::assertSame(102, $review->servers()->getValue()[0]['shown'], 'A write to the database has the servers read again.');

        $state->fails = true;
        $this->exec("UPDATE connections SET name = 'Plex Main' WHERE id = 2");
        $failed = $review->servers();
        self::assertTrue($failed->isFailure());
        $state->fails = false;
        $again = $review->servers();
        self::assertSame(104, $again->getValue()[0]['shown'], 'A failed read is not kept.');
        self::assertSame(4, $state->reads);
    }

    /**
     * The Matches list counts the files of each view of Media Server Episodes on every page of
     * Metadata Matches, so the count of every series, of a set of series, and of every series but
     * a set is each kept until the database changes. Another set of series is counted afresh,
     * and a count of one series or under a search is read each time.
     */
    public function testTheCountsOfTheViewsAreKeptUntilTheDatabaseChanges(): void
    {
        $state = new \stdClass();
        $state->reads = 0;
        $shown = self::createStub(ShownEpisodeRepository::class);
        $shown->method('counts')->willReturnCallback(function (?int $titleId = null, ?TitleSearch $search = null, ?ShownEpisodeSeries $series = null) use ($state): Result {
            $this->standInRead();
            $state->reads++;

            return Result::successWithArray(['another' => count($series->titleIds ?? []), 'unmatched' => 600]);
        });
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturn(true);
        $review = new WrongEpisodeReview(
            $shown,
            self::createStub(MediaRowEnricher::class),
            $config,
            $this->sharedCounts($this->main, $this->logger),
        );
        $count = static fn(?ShownEpisodeSeries $series = null, ?int $titleId = null): array => $review->counts($titleId, null, $series)->getValue();

        self::assertSame(['another' => 0, 'unmatched' => 600], $count());
        self::assertSame(['another' => 2, 'unmatched' => 600], $count(ShownEpisodeSeries::only([4, 5])));
        self::assertSame(['another' => 2, 'unmatched' => 600], $count(ShownEpisodeSeries::except([4, 5])));
        self::assertSame(3, $state->reads);
        $count();
        $count(ShownEpisodeSeries::only([4, 5]));
        $count(ShownEpisodeSeries::except([4, 5]));
        self::assertSame(3, $state->reads, 'Each of the three counts is answered from what the first page read.');

        self::assertSame(['another' => 3, 'unmatched' => 600], $count(ShownEpisodeSeries::only([4, 5, 6])), 'Another set of series is never answered with the kept count.');
        $count(null, 7);
        $count(null, 7);
        self::assertSame(6, $state->reads, 'The count of one series is read each time.');

        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'plex-2', 'Plex', 'plex')");
        $count();
        self::assertSame(7, $state->reads, 'A write to the database has the count read again.');
    }

    /**
     * Reads the names of the connections, as a stand-in repository's count does in place of its
     * own statements, so the stored count depends on a table a change count covers and a write to
     * a connection leaves it stale.
     */
    private function standInRead(): void
    {
        self::assertTrue($this->factory->createStatementRunner($this->db, $this->logger)->fetchScalarInt("SELECT COUNT(*) FROM connections WHERE name <> ''", [], 'stand-in count')->isSuccess());
    }
}
