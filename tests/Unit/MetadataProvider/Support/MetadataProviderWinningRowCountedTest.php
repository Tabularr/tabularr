<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\Support;

use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Support\MetadataProviderWinningRow;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Every column of the main database that the subqueries of {@see MetadataProviderWinningRow} read
 * moves a change count, so a kept set of the media table that reads a provider's columns stays
 * kept across a fetch that writes its times again. A subquery that asks whether a row was fetched
 * reads the generated `fetched` or `episodes_fetched`, because the fetch times themselves are not
 * counted.
 */
final class MetadataProviderWinningRowCountedTest extends LibraryMutationDatabaseTest
{
    public function testEveryColumnTheSubqueriesReadIsCounted(): void
    {
        $title = 'mt.id';
        $type = 'themoviedb';
        $service = "'" . $type . "'";
        $sql = 'SELECT ' . implode(', ', [
            MetadataProviderWinningRow::rowIdSql($title, $service),
            MetadataProviderWinningRow::episodesRowIdSql($title, $service),
            MetadataProviderWinningRow::episodesFirstRowIdSql($title, $service),
            MetadataProviderWinningRow::titleIdSubquery($title, $type),
            MetadataProviderWinningRow::shownIdSql(ExternalIdScheme::Tvdb, $title, 'mt.tvdb_id'),
            MetadataProviderWinningRow::linkedExists($title, $type),
            MetadataProviderWinningRow::matchStateSql($title, $type, 'matched'),
            MetadataProviderWinningRow::matchStateSql($title, $type, 'not_on_provider'),
            MetadataProviderWinningRow::volumeIdSubquery($title, '1', $type),
            MetadataProviderWinningRow::entryIdSubquery($title, '1', $type),
        ]) . ' FROM media_titles mt';
        $probe = new ConnectionChangeProbe($this->main, $this->factory, $this->logger, new ResultHandler($this->logger));
        $reads = $probe->readsOf([$sql]);
        $counts = $probe->changeCounts();
        self::assertNotNull($reads);
        self::assertNotNull($counts);

        self::assertNotNull(ConnectionChangeProbe::watchedCounts($reads, $counts), 'Every column the subqueries read is counted.');
        $titles = $reads['.metadataprovider_titles'] ?? $reads['main.metadataprovider_titles'] ?? [];
        self::assertArrayHasKey('fetched', $titles);
        self::assertArrayHasKey('episodes_fetched', $titles);
    }
}
