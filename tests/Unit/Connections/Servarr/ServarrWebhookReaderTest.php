<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr;

use App\Connections\Servarr\ServarrWebhookReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Servarr webhook paths exclude obsolete files and unrelated payload fields. */
final class ServarrWebhookReaderTest extends TestCase
{
    public function testLidarrReadsOnlyImportedTracks(): void
    {
        $paths = (new ServarrWebhookReader())->filePaths('lidarr', [
            'eventType' => 'Download',
            'trackFiles' => [['path' => ' /music/01.flac'], null, ['path' => ''], ['path' => '/music/01.flac'], ['path' => 'C:\\Music\\02.flac']],
            'deletedFiles' => [['path' => '/music/old.mp3']],
            'episodeFile' => ['path' => '/shows/01.mkv'],
            'movieFile' => ['path' => '/movies/01.mkv'],
            'artist' => ['path' => '/music'],
            'renamedTrackFiles' => [['path' => '/music/stale.flac']],
        ]);
        self::assertSame(['/music/01.flac', 'C:\\Music\\02.flac'], $paths);
    }

    public function testLidarrReadsOnlyTheCurrentRenamedTracks(): void
    {
        self::assertSame(['/music/new.flac'], (new ServarrWebhookReader())->filePaths('lidarr', [
            'eventType' => 'Rename',
            'renamedTrackFiles' => [['path' => '/music/new.flac', 'previousPath' => '/music/old.flac']],
            'renamedMovieFiles' => [['path' => '/movies/new.mkv']],
            'renamedEpisodeFiles' => [['path' => '/shows/new.mkv']],
            'trackFiles' => [['path' => '/music/stale.flac']],
        ]));
    }

    #[DataProvider('ignoredLidarrEvents')]
    public function testLidarrDoesNotHandOverFilesForUnfinishedOrUnrelatedEvents(string $event): void
    {
        self::assertSame([], (new ServarrWebhookReader())->filePaths('lidarr', [
            'eventType' => $event,
            'trackFiles' => [['path' => '/downloads/unfinished.flac']],
            'renamedTrackFiles' => [['path' => '/music/unrelated.flac']],
        ]));
    }

    /** @return iterable<string, array{string}> */
    public static function ignoredLidarrEvents(): iterable
    {
        foreach (['ImportFailure', 'DownloadFailure', 'Grab', 'Retag', 'Test', ''] as $event) {
            yield $event === '' ? 'missing event' : $event => [$event];
        }
    }

    public function testMalformedLidarrListsContainNoPaths(): void
    {
        $reader = new ServarrWebhookReader();
        self::assertSame([], $reader->filePaths('lidarr', ['eventType' => 'Download', 'trackFiles' => 'bad']));
        self::assertSame([], $reader->filePaths('lidarr', ['eventType' => 'Rename', 'renamedTrackFiles' => [null, ['path' => []]]]));
    }

    public function testSonarrAndRadarrKeepAllFourOriginalFields(): void
    {
        $body = [
            'episodeFile' => ['path' => '/shows/import.mkv'],
            'movieFile' => ['path' => '/movies/import.mkv'],
            'renamedEpisodeFiles' => [['path' => '/shows/rename.mkv']],
            'renamedMovieFiles' => [['path' => '/movies/rename.mkv']],
            'trackFiles' => [['path' => '/music/unrelated.flac']],
        ];
        foreach (['sonarr', 'radarr'] as $type) {
            self::assertSame([
                '/shows/import.mkv', '/movies/import.mkv', '/shows/rename.mkv', '/movies/rename.mkv',
            ], (new ServarrWebhookReader())->filePaths($type, $body));
        }
    }

    public function testEachAppSuppliesItsOwnSetupEventNames(): void
    {
        $reader = new ServarrWebhookReader();
        self::assertSame(['On Release Import', 'On Upgrade'], $reader->eventNames('lidarr'));
        self::assertSame(['On File Import', 'On File Upgrade'], $reader->eventNames('sonarr'));
        self::assertSame(['On File Import', 'On File Upgrade'], $reader->eventNames('radarr'));
        self::assertSame('On Rename', $reader->renameEventName('sonarr'));
        self::assertSame('On Rename', $reader->renameEventName('lidarr'));
        self::assertSame('On Episode File Delete', $reader->missingFileEventName('sonarr'));
        self::assertSame('On Movie File Delete', $reader->missingFileEventName('radarr'));
        self::assertSame('', $reader->missingFileEventName('lidarr'));
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function fileDeletes(): iterable
    {
        yield 'sonarr, deleted for an upgrade' => ['sonarr', ['eventType' => 'EpisodeFileDelete', 'deleteReason' => 'upgrade', 'episodeFile' => ['path' => '/shows/old.mkv']]];
        yield 'sonarr, missing from disk' => ['sonarr', ['eventType' => 'EpisodeFileDelete', 'deleteReason' => 'missingFromDisk', 'episodeFile' => ['path' => '/shows/lost.mkv']]];
        yield 'radarr, deleted by hand' => ['radarr', ['eventType' => 'MovieFileDelete', 'deleteReason' => 'manual', 'movieFile' => ['path' => '/movies/old.mkv']]];
    }

    /**
     * A file delete names a file the media manager no longer tracks, so no task is launched
     * on it, whatever the reason.
     *
     * @param array<string, mixed> $body
     */
    #[DataProvider('fileDeletes')]
    public function testAFileDeleteNamesNoFileToProcess(string $type, array $body): void
    {
        self::assertSame([], (new ServarrWebhookReader())->filePaths($type, $body));
    }

    /** The payloads a lab Sonarr 4 and Radarr sent for a file their rescan could not find. */
    public function testAFileMissingFromDiskIsReadWithItsTitleFolder(): void
    {
        $reader = new ServarrWebhookReader();

        self::assertSame([['file' => '/media/Series/ANIME/Show {tvdb-1}/Season 01/E01.mkv', 'title' => '/media/Series/ANIME/Show {tvdb-1}']], $reader->missingFiles('sonarr', [
            'eventType' => 'EpisodeFileDelete',
            'deleteReason' => 'missingFromDisk',
            'series' => ['id' => 48, 'path' => '/media/Series/ANIME/Show {tvdb-1}'],
            'episodeFile' => ['id' => 9, 'relativePath' => 'Season 01/E01.mkv', 'path' => '/media/Series/ANIME/Show {tvdb-1}/Season 01/E01.mkv'],
        ]));
        self::assertSame([['file' => '/media/Videos/Movies/Film {tmdb-2}/Film.mkv', 'title' => '/media/Videos/Movies/Film {tmdb-2}']], $reader->missingFiles('radarr', [
            'eventType' => 'MovieFileDelete',
            'deleteReason' => 'missingFromDisk',
            'movie' => ['id' => 926, 'folderPath' => '/media/Videos/Movies/Film {tmdb-2}'],
            'movieFile' => ['path' => '/media/Videos/Movies/Film {tmdb-2}/Film.mkv'],
        ]));
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function notMissingFromDisk(): iterable
    {
        $series = ['path' => '/shows/Show'];
        $file = ['path' => '/shows/Show/E01.mkv'];
        yield 'deleted for an upgrade' => ['sonarr', ['eventType' => 'EpisodeFileDelete', 'deleteReason' => 'upgrade', 'series' => $series, 'episodeFile' => $file]];
        yield 'an import' => ['sonarr', ['eventType' => 'Download', 'deleteReason' => 'missingFromDisk', 'series' => $series, 'episodeFile' => $file]];
        yield 'the other manager\'s event' => ['radarr', ['eventType' => 'EpisodeFileDelete', 'deleteReason' => 'missingFromDisk', 'series' => $series, 'episodeFile' => $file]];
        yield 'no title folder' => ['sonarr', ['eventType' => 'EpisodeFileDelete', 'deleteReason' => 'missingFromDisk', 'episodeFile' => $file]];
        yield 'no file' => ['sonarr', ['eventType' => 'EpisodeFileDelete', 'deleteReason' => 'missingFromDisk', 'series' => $series, 'episodeFile' => 'bad']];
        yield 'lidarr' => ['lidarr', ['eventType' => 'EpisodeFileDelete', 'deleteReason' => 'missingFromDisk', 'series' => $series, 'episodeFile' => $file]];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('notMissingFromDisk')]
    public function testOnlyAFileDeleteForMissingFromDiskReportsAMissingFile(string $type, array $body): void
    {
        self::assertSame([], (new ServarrWebhookReader())->missingFiles($type, $body));
    }
}
