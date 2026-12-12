<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Connections\Registry\Connection;
use App\Library\EpisodeGuard\HeldEpisodesRead;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderScore;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\EpisodeOrderUser;
use App\Web\Presenters\EpisodeServerShows;
use App\Web\Services\SetEpisodeOrderPreview;
use PHPUnit\Framework\TestCase;

/**
 * An Episode Matching card counted by several media servers from the reads Set Episode Order kept
 * reads the episodes its series' files hold once for the whole card, because each server's count
 * would otherwise read every provider episode of a long series again.
 */
final class SetEpisodeOrderPreviewKeptReadsTest extends TestCase
{
    public function testEveryMediaServerOfACardCountsFromOneReadOfTheSeriesFiles(): void
    {
        $line = new EpisodeOrderLine('themoviedb', 'TMDB', 'Aired', 'aired:', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, EpisodeOrderLine::OFFERED, true);
        $plex = (new EpisodeOrderUser('plex', 'Plex', 'Plex shows this series.', 0))->asServer(EpisodeOrderUser::SHOW_ORDER, 2, 'Plex', [0], true, connectionKey: 'plex-1');
        $jellyfin = (new EpisodeOrderUser('jellyfin', 'Jellyfin', 'Jellyfin shows this series.', 0))->asServer(EpisodeOrderUser::DISPLAY_ORDER, 3, 'Jellyfin', [0], true, connectionKey: 'jellyfin-1');
        $row = new EpisodeOrderReviewRow(1, 'Some Show', 2019, '/tv/Some Show', 'ended', EpisodeOrderGroup::Switch, [1 => 2], [$line], 'tmdbAiring', '', '', true, tmdbService: 'themoviedb', usedBy: [$plex, $jellyfin], keptReads: [2, 3]);
        $reads = [];
        $preview = $this->getMockBuilder(SetEpisodeOrderPreview::class)->disableOriginalConstructor()->onlyMethods(['keptConnection', 'keptShows'])->getMock();
        $preview->method('keptConnection')->willReturnCallback(static fn(string $key): Connection => new Connection($key, $key === 'plex-1' ? 'Plex' : 'Jellyfin', $key === 'plex-1' ? 'plex' : 'jellyfin', true, '127.0.0.1', 9, false, '', 'key', ''));
        $preview->expects($this->exactly(2))->method('keptShows')->willReturnCallback(static function (Connection $connection, int $titleId, ?HeldEpisodesRead $read) use (&$reads): EpisodeServerShows {
            $reads[$connection->id] = $read;

            return new EpisodeServerShows($connection->id === 'plex-1' ? 2 : 3, $connection->name, $connection->type, 2, 0, 0, false, $connection->name);
        });

        $preview->withKeptReads($row);

        self::assertSame(['plex-1', 'jellyfin-1'], array_keys($reads), 'Both servers count from their kept reads.');
        self::assertNotNull($reads['plex-1'], 'The card passes its one read of the series\' files.');
        self::assertSame($reads['plex-1'], $reads['jellyfin-1'], 'Both servers count from the same read of the series\' files.');
    }
}
