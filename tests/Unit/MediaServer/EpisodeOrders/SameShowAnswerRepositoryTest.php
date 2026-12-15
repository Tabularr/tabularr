<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EpisodeOrders;

use App\Core\Utils\RowCast;
use App\MediaServer\EpisodeOrders\SameShowAnswerRepository;
use Tests\Support\EpisodeOrderDatabaseTest;

/**
 * What a sync found of each new GUID it held back, which {@see SameShowAnswerRepository} keeps so a
 * later sync reads Plex's list again only where Plex gives the item another GUID or other IDs.
 */
final class SameShowAnswerRepositoryTest extends EpisodeOrderDatabaseTest
{
    /** An answer counts only for the GUID and the IDs it was found for, and one item keeps one answer. */
    public function testAnAnswerHoldsForItsGuidAndIdsAlone(): void
    {
        $answers = $this->sameShowAnswers();
        self::assertSucceeded($answers->keep(2, '900', 'plex://show/a', 'tmdb:1 tvdb: imdb:', SameShowAnswerRepository::FAILED));
        self::assertSucceeded($answers->keep(2, '900', 'plex://show/a', 'tmdb:1 tvdb: imdb:', SameShowAnswerRepository::ANOTHER));

        self::assertSame(SameShowAnswerRepository::ANOTHER, self::assertSucceeded($answers->answer(2, '900', 'plex://show/a', 'tmdb:1 tvdb: imdb:')));
        self::assertSame('', self::assertSucceeded($answers->answer(2, '900', 'plex://show/b', 'tmdb:1 tvdb: imdb:')), 'Another GUID is asked again.');
        self::assertSame('', self::assertSucceeded($answers->answer(2, '900', 'plex://show/a', 'tmdb:2 tvdb: imdb:')), 'Other IDs are asked again.');
        self::assertSucceeded($answers->forget(2, '900'));
        self::assertSame('', self::assertSucceeded($answers->answer(2, '900', 'plex://show/a', 'tmdb:1 tvdb: imdb:')));
    }

    /**
     * The Set Episode Order dialog's service reaches the repository, though only a sync asks it, and
     * its one read finds an item by the table's key, so it stays as quick as one row.
     */
    public function testTheAnswerOfAnItemIsReadByTheKey(): void
    {
        $plan = $this->db->query('EXPLAIN QUERY PLAN SELECT answer FROM "runtime"."mediaserver_same_show_checks"
            WHERE connection_id = 2 AND remote_id = \'900\' AND guid = \'g\' AND ids = \'i\'');
        self::assertNotFalse($plan);
        $details = [];
        while (($row = $plan->fetchArray(SQLITE3_ASSOC)) !== false) {
            $details[] = RowCast::string($row['detail'] ?? null);
        }

        self::assertCount(1, $details, implode("\n", $details));
        self::assertMatchesRegularExpression('/^SEARCH (runtime\.)?mediaserver_same_show_checks USING PRIMARY KEY \(connection_id=\? AND remote_id=\?\)/', $details[0]);
    }
}
