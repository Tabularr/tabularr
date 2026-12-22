<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogText;
use App\Core\Utils\NameMark;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Each log line that names a count and then refers back to what it counted reads in the singular
 * when the count is 1, as its verb already does: "1 title without a kind took the type of its
 * path, so it is matched now", never "their path, so they are". Each line is drawn by a builder
 * of its own class, which this test calls with a count of 1.
 */
final class PronounsAfterACountOfOneTest extends TestCase
{
    /**
     * @param class-string $class
     * @param list<mixed> $arguments
     */
    #[DataProvider('linesOfOne')]
    public function testALineReadsInTheSingularAfterACountOfOne(string $class, string $builder, array $arguments, string $line): void
    {
        $method = new ReflectionMethod($class, $builder);

        self::assertSame($line, $method->invoke(null, ...$arguments));
    }

    /** @return iterable<string, array{class-string, string, list<mixed>, string}> */
    public static function linesOfOne(): iterable
    {
        yield 'backup rows' => [\App\Backup\BackupService::class, 'droppedRowsLine', [1], 'Dropped 1 backup row superseded by the compressed archive it names.'];
        yield 'Jellyfin people' => [\App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient::class, 'readWithPeopleLine', [1, 1], '1 of 1 item read with its people.'];
        yield 'Plex albums by artist' => [\App\Connections\Plex\Services\PlexSyncService::class, 'albumsByArtistLine', ['Music', 1], 'section "Music": Plex did not answer the read of 1 album by ID with that album alone, so the album is read by artist folder.'];
        yield 'Plex albums by ID' => [\App\Connections\Plex\Services\PlexSyncService::class, 'albumsByIdLine', ['Music', 1, 1, 1, 1, ''], 'section "Music": the read of 1 album by its Plex ID in 1 request covered 1 of 1 album, with no walk.'];
        yield 'Servarr file fields' => [\App\Connections\Servarr\Clients\ServarrFilesClient::class, 'unknownFieldsLine', ['sonarr', 'http://sonarr', ['sizeOnDisk2']], 'Unknown sonarr file field from http://sonarr: sizeOnDisk2. The files are ingested with unmapped fields ignored. Add that field to the type metadata to store it.'];
        yield 'Lidarr probe' => [\App\Connections\Servarr\Resolution\LidarrArtistResolver::class, 'probingLine', [1], 'Probing 1 Lidarr artist for its real file locations '];
        yield 'Servarr wave 2' => [\App\Connections\Servarr\Services\ServarrSyncService::class, 'deferredLine', [1], 'Deferred 1 title to wave 2 — its media info is still being read this scan.'];
        yield 'Lidarr unplaced' => [\App\Connections\Servarr\Services\ServarrSyncService::class, 'unplacedLine', [1], 'Left 1 album title with no Lidarr artist and no probe answer unrecorded, so a later pass looks for it again.'];
        yield 'Servarr incomplete' => [\App\Connections\Servarr\Sync\ServarrSyncWrites::class, 'incompleteLine', [1, 'Movies'], 'Incomplete sync for 1 title under ' . LogText::name('Movies') . '. A Servarr fetch failed, so its satellite data may be missing rows. Freshness stamps are withdrawn. The next quick sync retries it.'];
        yield 'MediaInfo values' => [\App\Core\Database\Migration\Steps\V351MediaInfoDerivationVersions::class, 'waitingLine', [1], '1 file waits for the background runner to work out its MediaInfo values.'];
        yield 'absolute numbers' => [\App\Library\Identity\AbsoluteEpisodeLinks::class, 'joinedLine', [1, 7], 'Joined 1 video named in absolute numbers of title 7 to its episodes.'];
        yield 'title kind' => [\App\Library\Identity\TitleKindFill::class, 'filledLine', [1], '1 title without a kind took the type of its path, so it is matched now.'];
        yield 'side files' => [\App\Library\Scanner\CompanionItemReclaimer::class, 'reclaimedLine', [1], 'Gave 1 side file the video, the episode, or the extra it names.'];
        yield 'wave 2 lanes' => [\App\Library\Scanner\Parallel\ParallelEnrichmentCoordinator::class, 'waveTwoLine', [1], 'Wave 2 reads 1 source in a lane of its own'];
        yield 'owed fetches' => [\App\Library\Scanner\ScanEnrichmentRunner::class, 'owesLine', ['TMDB', 1, 1, 1], LogText::name('TMDB') . ' owes 1 of the 1 title of its pass. Of what it owes, 1 title is a series.'];
        yield 'abandoned merges' => [\App\Library\Scanner\ScanEnrichmentRunner::class, 'abandonedMergesLine', [1], '1 earlier scan stopped before its canonical merge; this scan merges the whole library.'];
        yield 'early merge' => [\App\Library\Scanner\ScanEnrichmentRunner::class, 'earlyMergeLine', [1, '2 seconds'], 'Merged 1 title the connection lanes finished in 2 seconds, before media info ended. The final merge covers it again.'];
        yield 'media manager reads' => [\App\MediaManager\MediaManagerOwedReads::class, 'droppedLine', [1, 5, 'Alien'], NameMark::fromStars('Read 1 title 5 times without its media manager listing every file, so it is no longer read on each scan. A change its media manager reports, or *Scan & Update*, reads it again: Alien.')];
        yield 'metadata cache' => [\App\MediaProcessing\Metadata\Cache\MkvMergeMetadataCache::class, 'keptLine', [1, 'mkvmerge'], "Kept 1 row in metadata cache '" . LogText::name('mkvmerge') . "' because its parent folder is unreachable. The drive may be offline. This row is not pruned."];
        yield 'black screens' => [\App\MediaProcessing\Splitting\FaintCutDetector::class, 'foundLine', [1, 1, 1], 'Found 1 nearly black screen during a silence or in a file with no sound, out of 1 in all, and 1 scene change during a silence.'];
        yield 'unresolved titles' => [\App\MediaServer\Support\MediaServerScopeDispatch::class, 'splitLine', [1], '1 unresolved title — walking only the libraries covering it'];
        yield 'change feed' => [\App\MediaServer\Sync\MediaServerOwedReads::class, 'unnamedLine', [1], "1 changed file waits on a library a media server has scanned since, but the server's change feed did not name its title, so it is not read and the scan counts toward its end."];
        yield 'outside the library folders' => [\App\MediaServer\Sync\MediaServerOwedReads::class, 'outsideLine', ['Plex', 1, 3], LogText::name('Plex') . ': 1 of 3 changed files lies outside its library folders, so no read waits on it.'];
        yield 'not listed yet' => [\App\MediaServer\Sync\MediaServerOwedReads::class, 'notListedLine', [1, 1, '2026-12-21 10:00:00'], '1 changed file not listed by a media server yet, 1 read in all; its title is read again from 2026-12-21 10:00:00.'];
        yield 'first fill answered' => [\App\MediaServer\Sync\MediaServerOwedReads::class, 'firstFillLine', ['Plex', 1, 0, 0, 0], LogText::name('Plex') . ': 1 changed file lies in a library this scan filled for the first time and the server has scanned, so no read waits on it; 0 newer than that scan wait, 0 of titles the server holds at another folder wait, and 0 wait for a library state the server did not give.'];
        yield 'first fill waits' => [\App\MediaServer\Sync\MediaServerOwedReads::class, 'firstFillLine', ['Plex', 2, 1, 1, 1], LogText::name('Plex') . ': 2 changed files lie in a library this scan filled for the first time and the server has scanned, so no read waits on them; 1 newer than that scan waits, 1 of titles the server holds at another folder waits, and 1 waits for a library state the server did not give.'];
        yield 'first fill ended' => [\App\MediaServer\Sync\MediaServerOwedReads::class, 'endedFirstFillLine', [1], 'Ended 1 media-server read of a first fill, because the server scanned the library after its file arrived and did not list it.'];
        yield 'read again' => [\App\MediaServer\Sync\MediaServerOwedReads::class, 'movedLine', [1], '1 changed file waits on a library a media server has scanned or changed since, so its title is read again.'];
        yield 'not located' => [\App\MediaServer\Sync\MediaServerSyncPipeline::class, 'notLocatedLine', ['3', 1], '3: 1 title was not located at its folder, so no library was read.'];
        yield 'unplaced episodes' => [\App\MediaServer\Sync\MediaServerSyncPipeline::class, 'unplacedLine', ['Plex', 'TV', 1, 'TMDB'], LogText::name('Plex') . ' library "' . LogText::name('TV') . '": 1 episode or track names a number no file of its own holds, so it carries no ' . LogText::name('TMDB') . ' data.'];
        yield 'owed fetches settled' => [\App\MetadataProvider\MetadataProviderTitleSync::class, 'settledLine', ['TMDB', 1], NameMark::fromStars(LogText::name('TMDB') . ' answered 1 title with a failure ' . SettingsRegistry::METADATA_PROVIDER_OWED_FETCH_FAILURE_LIMIT . ' times, so it is no longer owed. *Scan & Update* asks for it again.')];
        yield 'idle release' => [\App\Scheduling\IdleMemoryReleaser::class, 'releasedLine', [1, 3], 'Idle release: 1 of 3 workers released its caches'];
        yield 'processes ended' => [\App\Tasks\Execution\TaskLifecycleService::class, 'endedOutsideLine', [1, 42, 1], 'terminateProcess: ended 1 process the worker pid=42 started outside its process group, and ended 1 with SIGKILL.'];
        yield 'rollups' => [\App\Web\Query\CalculatedRollupMaterializer::class, 'materializedLine', [['size'], 1, 0, 1.5], 'Materialized 1 rollup (size), and found 1 stored, 0 after waiting for another worker, in 1.5ms.'];
        yield 'first fill queued' => [\App\Web\Services\ConnectionFirstFill::class, 'queuedLine', [1, 'Scan'], 'A connection started serving 1 library, so ' . LogText::name('Scan') . ' is queued over it.'];
        yield 'unresolved filter names' => [\App\Web\Services\MediaFilterRuleResolver::class, 'unresolvedLine', ['Genre', ['Foo']], LogText::name('Genre') . ' filter has unresolved name: Foo — it will match no rows.'];
    }
}
