<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Services;

use App\Connections\Servarr\Clients\LidarrAlbumClient;
use App\Connections\Servarr\Clients\LidarrTrackClient;
use App\Connections\Servarr\Clients\LidarrTrackFileClient;
use App\Connections\Servarr\Clients\ServarrBulkClient;
use App\Connections\Servarr\Clients\ServarrCustomFormatClient;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrHistoryClient;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Clients\ServarrLookupClient;
use App\Connections\Servarr\Clients\ServarrQualityProfileClient;
use App\Connections\Servarr\Clients\ServarrTagClient;
use App\Connections\Servarr\Clients\SonarrEpisodeClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Repositories\MediaManagerArtistFolderRepository;
use App\Connections\Servarr\Resolution\LidarrArtistResolver;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrHistoryLookup;
use App\Connections\Servarr\Services\ServarrRootFolderRecorder;
use App\Connections\Servarr\Services\ServarrSyncService;
use App\Connections\Servarr\Updates\ServarrOwedPathSender;
use App\Core\Cache\VersionedCache;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\ScanExclusionPolicy;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\AbsoluteEpisodeLinks;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Merge\MetadataMergeService;
use App\Library\Scanner\ScanFence;
use App\Library\TitleNames\TitleNameRepository;
use App\MediaManager\HeldBackAlbums;
use App\MediaManager\MediaManagerOwedReads;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\Repositories\MediaManagerTitleAbsenceRepository;
use App\MediaManager\Repositories\MediaManagerTitleRepository;
use Tests\Support\Connections\ServarrSyncGraph;
use Tests\Support\Contracts\RecordedSyncDatabaseTest;
use Tests\Support\Logging\SpyLogger;

/**
 * Verifies that the albums of an artist a person deleted in Lidarr are let go by the second full sync
 * in a row that finds neither, and that a scan pass walks an album under the artist already known for it, the artist an
 * earlier read stored for the album or the artist the import in Lidarr's history names, without
 * Lidarr's whole artist list, and that every album those artists do not settle goes to the full
 * walk, over a fake Lidarr built from recorded answers and SQLite.
 */
final class LidarrKnownArtistLookupTest extends RecordedSyncDatabaseTest
{
    private const string MUSIC = '/lib/Music';
    private const string ARTIST_LIST_URL = 'http://lidarr.fixture/api/v1/artist';

    /** The tables a pass writes an album's media manager rows to. */
    private const array WRITTEN_TABLES = [
        'mediamanager_titles', 'mediamanager_files', 'mediamanager_volumes', 'mediamanager_entries', 'mediamanager_title_absences',
    ];

    /** @var array<int, string> Lidarr artist id to the artist's folder */
    private const array ARTISTS = [1 => self::MUSIC . '/Alpha', 2 => self::MUSIC . '/Beta'];

    /** @var array<int, array{artist: int, album: int, folder: string}> media title id to its album in Lidarr */
    private const array ALBUMS = [
        1 => ['artist' => 1, 'album' => 100, 'folder' => self::MUSIC . '/Alpha/First Album (2026)'],
        2 => ['artist' => 2, 'album' => 200, 'folder' => self::MUSIC . '/Beta/Second Album (2026)'],
    ];

    private SpyLogger $spy;

    /** @var list<string> The library folders Lidarr covers */
    private array $libraries = [self::MUSIC];

    /** @var list<array<string, mixed>> The history records Lidarr answers */
    private array $history = [];

    /** @var list<int> The artists a person deleted in Lidarr, with their albums. */
    private array $deletedArtists = [];

    /** @var array<int, int> The ID Lidarr gives an artist a person added again, by its first one. */
    private array $addedAgainAs = [];

    private bool $artistListFails = false;

    private bool $albumLookupFails = false;

    /** The request from which Lidarr answers nothing but 503, counted from 1, or 0 for never. */
    private int $unansweredFrom = 0;

    /** The request at which the pass is stopped, as a killed worker is, counted from 1, or 0 for never. */
    private int $stoppedAt = 0;

    /** Adds the Lidarr connection and the two album titles, each with one track file. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->execute('INSERT INTO connections (id, config_key, name, type) VALUES (1, \'lidarr\', \'Music\', \'lidarr\')');
        foreach (self::ALBUMS as $titleId => $album) {
            $this->seedTrackedFile($titleId, self::trackPath($titleId), basename($album['folder']), 'album');
        }
    }

    /** Two new albums the history places are walked under their artists alone, without the artist list. */
    public function testAlbumsTheHistoryPlacesAreWalkedWithoutTheArtistList(): void
    {
        $this->imported(1, 1);
        $this->imported(2, 2);

        $stats = $this->service()->syncChangedTitles('lidarr', $this->folders());

        self::assertSame(2, $stats->getUpdated() + $stats->getUnchanged());
        self::assertSame(0, $stats->getFailed());
        self::assertSame(0, $this->artistListDownloads());
        self::assertSame(2, $this->db->querySingle('SELECT count(*) FROM mediamanager_titles'));
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM mediamanager_title_absences'));
        self::assertContains(
            'Found 2 album titles of Music under 2 artists, 2 by the artist named in its history, so the artist list was not downloaded.',
            $this->spy->messagesAt(LogLevel::Verbose),
        );
    }

    /** An album the history does not name goes to the full walk, which downloads the artist list once. */
    public function testAnAlbumTheHistoryDoesNotNameKeepsTheFullWalk(): void
    {
        $this->imported(1, 1);

        $stats = $this->service()->syncChangedTitles('lidarr', $this->folders());

        self::assertSame(2, $stats->getUpdated() + $stats->getUnchanged());
        self::assertSame(1, $this->artistListDownloads());
        self::assertSame(2, $this->db->querySingle('SELECT count(*) FROM mediamanager_titles'));
        self::assertSame(1, $this->trackFileReads(1), 'The full walk does not read again the artist the history walked.');
    }

    /**
     * A scan over selected paths downloads no artist list, so the album the history does not name
     * is left for the next scan of its library, and nothing records that Lidarr does not hold it.
     */
    public function testAScanOverSelectedPathsLeavesAnAlbumTheHistoryDoesNotNameOwed(): void
    {
        $this->imported(1, 1);

        $fence = ScanFence::selected([self::MUSIC]);
        $stats = $this->service()->syncChangedTitlesForScan('lidarr', $fence->select($this->folders()));

        self::assertSame(1, $stats->getUpdated() + $stats->getUnchanged());
        self::assertSame(0, $this->artistListDownloads());
        self::assertSame(1, $this->db->querySingle('SELECT count(*) FROM mediamanager_titles'));
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM mediamanager_title_absences'));
        self::assertContains(
            'Left 1 album for the next scan of their library, because a scan over selected paths downloads no artist list.',
            $this->spy->messagesAt(LogLevel::Verbose),
        );
    }

    /**
     * A history that names the wrong artist for an album, as a misfiled import does, leaves the
     * album unwritten by that artist's walk and records nothing about it, so the full walk
     * finds it under its own artist.
     */
    public function testAnAlbumTheNamedArtistsWalkMissesKeepsTheFullWalk(): void
    {
        $this->imported(1, 2);

        $stats = $this->service()->syncChangedTitles('lidarr', [self::ALBUMS[1]['folder']]);

        self::assertSame(1, $stats->getUpdated() + $stats->getUnchanged());
        self::assertSame(1, $this->artistListDownloads());
        self::assertSame('1', $this->db->querySingle('SELECT artist_remote_id FROM mediamanager_titles WHERE media_title_id = 1'));
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM mediamanager_title_absences'));
    }

    /**
     * A library folder of ten albums of which Lidarr has none gets the warning a folder of movies
     * gets, where Lidarr has the albums of another folder, and the same pass that Lidarr stops
     * answering says nothing.
     */
    public function testALibraryFolderWithoutAnAlbumInLidarrWarns(): void
    {
        $this->libraries = [self::MUSIC, '/lib/Rips'];
        $folders = $this->folders();
        for ($id = 11; $id <= 20; $id++) {
            $folders[] = $folder = '/lib/Rips/Artist ' . $id . '/Album ' . $id;
            $this->seedTrackedFile($id, $folder . '/01.flac', 'Album ' . $id, 'album');
        }

        $service = $this->service(owedReads: true);
        // The folders each artist's files were read in, by which Lidarr's answer about an album without one is whole.
        $this->execute('CREATE TABLE runtime.mediamanager_artist_folders (connection_id INTEGER NOT NULL, folder_path TEXT NOT NULL, remote_artist_id INTEGER NOT NULL, checked_at TEXT NOT NULL, PRIMARY KEY (connection_id, folder_path, remote_artist_id)) WITHOUT ROWID');
        $stats = $service->syncChangedTitles('lidarr', $folders);

        self::assertSame([2, ['Music' => ['/lib/Rips' => 10]]], [$stats->getUpdated(), $stats->unlisted()->foldersWithoutAny()]);
        $about = fn(): array => array_values(array_filter($this->spy->messagesAt(LogLevel::Warning), static fn(string $line): bool => str_contains($line, 'matched none of')));
        self::assertCount(1, $about());
        self::assertStringStartsWith('Music matched none of the 10 titles in /lib/Rips. It answered every request', $about()[0]);

        $requests = count($this->requests);
        $this->forgetWrittenRows();
        $this->requests = [];
        $this->unansweredFrom = $requests;
        $cut = $this->service(owedReads: true)->syncChangedTitles('lidarr', $folders);
        self::assertFalse($cut->unlisted()->hintsAtAPathMapping());
        self::assertSame([], $about());
    }

    /** An album whose folder the history names under two artists goes to the full walk. */
    public function testAnAlbumUnderTwoArtistsInTheHistoryKeepsTheFullWalk(): void
    {
        $this->imported(1, 1);
        $this->imported(1, 2);

        $this->service()->syncChangedTitles('lidarr', [self::ALBUMS[1]['folder']]);

        self::assertSame(1, $this->artistListDownloads());
        self::assertSame(1, $this->db->querySingle('SELECT count(*) FROM mediamanager_titles'));
    }

    /** An album found in the history is written with the same rows the full walk gives it. */
    public function testAnAlbumFoundInTheHistoryGetsTheRowsTheFullWalkGivesIt(): void
    {
        $this->imported(1, 1);
        $this->imported(2, 2);

        $this->service()->syncChangedTitles('lidarr', $this->folders());
        self::assertSame(0, $this->artistListDownloads());
        $throughHistory = $this->writtenRows();

        $this->forgetWrittenRows();
        $this->history = [];
        $this->requests = [];
        $this->service()->syncChangedTitles('lidarr', $this->folders());
        self::assertSame(1, $this->artistListDownloads());

        self::assertCount(2, $throughHistory['mediamanager_titles']);
        self::assertNotSame([], $throughHistory['mediamanager_files']);
        self::assertSame($this->writtenRows(), $throughHistory);
    }

    /** A history that cannot be read leaves every album to the full walk. */
    public function testAFailedHistoryReadKeepsTheFullWalk(): void
    {
        $this->history = [['unreadable' => true]];

        $stats = $this->service(historyFails: true)->syncChangedTitles('lidarr', $this->folders());

        self::assertSame(2, $stats->getUpdated() + $stats->getUnchanged());
        self::assertSame(1, $this->artistListDownloads());
    }

    /** A whole-library pass that prefers the catalog walks every artist from the list and reads no history. */
    public function testAWholeLibraryPassReadsNoHistory(): void
    {
        $this->imported(1, 1);

        $this->service()->syncForce(preferBulkPathLookup: true);

        self::assertSame(1, $this->artistListDownloads());
        self::assertSame([], array_values(array_filter($this->requests, static fn(string $url): bool => str_contains($url, '/history'))));
    }

    /**
     * An owed read of albums whose Lidarr row an earlier read stored with their artist walks each
     * album under that artist, read by its id, and downloads neither the artist list nor the
     * history, which is the read a large library's job 15 spent 28 seconds of its 48 on.
     */
    public function testAnOwedReadOfAlbumsWithAStoredArtistSkipsTheArtistListAndTheHistory(): void
    {
        $this->stored(1, 1);
        $this->stored(2, 2);
        $service = $this->service(owedReads: true);
        $this->oweReads($this->folders());

        $stats = $service->syncOwedTitles('lidarr', ScanFence::everyLibrary());

        self::assertSame(2, $stats->getUpdated() + $stats->getUnchanged());
        self::assertSame(0, $stats->getFailed());
        self::assertSame(0, $this->artistListDownloads());
        self::assertSame(0, $this->historyReads());
        self::assertSame(['http://lidarr.fixture/api/v1/artist/1', 'http://lidarr.fixture/api/v1/artist/2'], $this->artistReads());
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM mediamanager_title_absences'));
        self::assertSame('', $this->owedReadRows(), 'The read answered for both albums, so neither is owed again.');
        self::assertContains(
            'Found 2 album titles of Music under 2 artists, 2 by the artist an earlier read stored for the album, so the artist list was not downloaded.',
            $this->spy->messagesAt(LogLevel::Verbose),
        );
    }

    /**
     * An album walked under its stored artist gets the same rows, compared row by row over every
     * table the pass writes, as the same album found through the artist list, from the same rows
     * an earlier read left but for the artist id.
     */
    public function testAnAlbumFoundByItsStoredArtistGetsTheRowsTheFullWalkGivesIt(): void
    {
        $this->stored(1, 1);
        $this->stored(2, 2);
        $this->service()->syncChangedTitles('lidarr', $this->folders());
        self::assertSame(0, $this->artistListDownloads());
        $throughStoredArtist = $this->writtenRows();

        $this->forgetWrittenRows();
        $this->stored(1, null);
        $this->stored(2, null);
        $this->requests = [];
        $this->service()->syncChangedTitles('lidarr', $this->folders());
        self::assertSame(1, $this->artistListDownloads());

        self::assertCount(2, $throughStoredArtist['mediamanager_titles']);
        self::assertNotSame([], $throughStoredArtist['mediamanager_files']);
        self::assertSame($this->writtenRows(), $throughStoredArtist);
    }

    /**
     * An album whose stored artist Lidarr no longer holds goes to the full walk, which finds it
     * under the artist that holds it now and records no absence.
     */
    public function testAnAlbumWhoseStoredArtistLidarrNoLongerHoldsKeepsTheFullWalk(): void
    {
        $this->stored(1, 9);

        $stats = $this->service()->syncChangedTitles('lidarr', [self::ALBUMS[1]['folder']]);

        self::assertSame(1, $stats->getUpdated() + $stats->getUnchanged());
        self::assertSame(0, $stats->getFailed());
        self::assertSame(1, $this->artistListDownloads());
        self::assertSame('1', $this->db->querySingle('SELECT artist_remote_id FROM mediamanager_titles WHERE media_title_id = 1'));
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM mediamanager_title_absences'));
    }

    /**
     * An album whose stored artist Lidarr holds with its track files at another folder, as after
     * Lidarr moved the album to another artist, is not written by that artist's walk, so the full
     * walk finds it under its artist now.
     */
    public function testAnAlbumWhoseStoredArtistHoldsItsFilesAtAnotherFolderKeepsTheFullWalk(): void
    {
        $this->stored(1, 2);

        $stats = $this->service()->syncChangedTitles('lidarr', [self::ALBUMS[1]['folder']]);

        self::assertSame(1, $stats->getUpdated() + $stats->getUnchanged());
        self::assertSame(1, $this->artistListDownloads());
        self::assertSame('1', $this->db->querySingle('SELECT artist_remote_id FROM mediamanager_titles WHERE media_title_id = 1'));
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM mediamanager_title_absences'));
        self::assertContains(
            'The 1 artist known for 1 album title of Music did not hold it, so the artist list is downloaded for it.',
            $this->spy->messagesAt(LogLevel::Verbose),
        );
    }

    /** An artist id another Lidarr connection stored names an artist on that server, so it is not used. */
    public function testAnArtistIdAnotherConnectionStoredIsNotUsed(): void
    {
        $this->execute('INSERT INTO connections (id, config_key, name, type) VALUES (0, \'lidarr-old\', \'Old Music\', \'lidarr\')');
        $this->stored(1, 1, connectionId: 0);

        $this->service()->syncChangedTitles('lidarr', [self::ALBUMS[1]['folder']]);

        self::assertSame([], $this->artistReads());
        self::assertSame(1, $this->artistListDownloads());
    }

    /**
     * An album with a stored artist and a new album the history places are walked together, the
     * history is read once for the album without a stored artist, and no artist list is downloaded.
     */
    public function testAStoredArtistAndTheHistoryShareOneWalk(): void
    {
        $this->stored(1, 1);
        $this->imported(2, 2);

        $stats = $this->service()->syncChangedTitles('lidarr', $this->folders());

        self::assertSame(2, $stats->getUpdated() + $stats->getUnchanged());
        self::assertSame(0, $this->artistListDownloads());
        self::assertSame(1, $this->historyReads());
        self::assertContains(
            'Found 2 album titles of Music under 2 artists, 1 by the artist an earlier read stored for the album and 1 by the artist named in its history, so the artist list was not downloaded.',
            $this->spy->messagesAt(LogLevel::Verbose),
        );
    }

    /**
     * A pass that Lidarr stops answering in the middle, and a pass that is stopped in the middle
     * as a killed worker is, each leave a state from which the next scan's owed read writes the
     * rows a pass nobody disturbed writes. The fault is placed at every request of the pass in
     * turn, for an album with a stored artist beside a new album the history places, and no
     * disturbed pass records that Lidarr does not hold an album.
     */
    public function testAPassDisturbedAtAnyRequestIsCompletedByTheNextOwedRead(): void
    {
        $this->imported(2, 2);
        $start = function (): void {
            $this->forgetWrittenRows();
            $this->stored(1, 1);
            $this->db->exec("DELETE FROM scan_owed_work_items WHERE reason = 'media-manager-read'");
            $this->oweReads($this->folders());
            $this->requests = [];
            $this->unansweredFrom = 0;
            $this->stoppedAt = 0;
        };
        $service = $this->service(owedReads: true);
        $start();
        $service->syncOwedTitles('lidarr', ScanFence::everyLibrary());
        $undisturbed = $this->writtenRows();
        $requests = count($this->requests);
        self::assertCount(2, $undisturbed['mediamanager_titles']);
        self::assertGreaterThan(6, $requests);
        self::assertSame('', $this->owedReadRows());

        $stopped = 0;
        foreach (['unansweredFrom', 'stoppedAt'] as $fault) {
            for ($request = 1; $request <= $requests; $request++) {
                $start();
                $this->{$fault} = $request;
                try {
                    $this->service(owedReads: true)->syncOwedTitles('lidarr', ScanFence::everyLibrary());
                    // @phpstan-ignore catch.swallowedException (the throw stands in for a process that ends at this request)
                } catch (\RuntimeException) {
                    $stopped++;
                }
                $where = sprintf('with %s at request %d of %d, %s', $fault, $request, $requests, $this->requests[$request - 1] ?? '');
                self::assertSame([], $this->writtenRows()['mediamanager_title_absences'], 'A disturbed pass recorded an album as not in Lidarr, ' . $where);

                $this->unansweredFrom = 0;
                $this->stoppedAt = 0;
                $this->service(owedReads: true)->syncOwedTitles('lidarr', ScanFence::everyLibrary());

                self::assertSame($undisturbed, $this->writtenRows(), 'The next owed read did not complete the pass, ' . $where);
                self::assertSame('', $this->owedReadRows(), 'A read stayed owed after the next owed read, ' . $where);
            }
        }
        self::assertSame($requests, $stopped, 'Every request of the pass was the place of one stop.');
    }

    /**
     * An artist a person deleted in Lidarr keeps its album for one full sync and loses it in the
     * second, with what the album was held with kept for Add Titles Back, while the other artist's
     * album stays and the identity of both does.
     */
    public function testTheAlbumOfADeletedArtistIsLetGoByTheSecondFullSync(): void
    {
        $service = $this->fullySynced();
        $this->deletedArtists = [1];

        $first = $service->syncForce(preferBulkPathLookup: true);
        self::assertSame([1, 2], $this->heldTitles(), 'One answer lets nothing go.');
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM mediamanager_title_absences'), 'An album that is still held is no answered no match.');
        self::assertNotContains(1, $first->getSyncedTitleIds());

        $second = $service->syncForce(preferBulkPathLookup: true);
        self::assertSame([2], $this->heldTitles());
        self::assertSame('1|artist-1|album-1', $this->db->querySingle('SELECT media_title_id || \'|\' || musicbrainz_artist_id || \'|\' || musicbrainz_release_group_id FROM mediamanager_released_titles'));
        self::assertSame('1', $this->db->querySingle('SELECT group_concat(media_title_id) FROM mediamanager_title_absences'));
        self::assertSame([], $second->getUnplacedTitleIds());
        self::assertSame(2, $this->db->querySingle('SELECT count(*) FROM media_titles'));

        $service->syncForce(preferBulkPathLookup: true);
        self::assertSame([2], $this->heldTitles());
        self::assertSame(0, $this->marks());
    }

    /**
     * Each full sync after the artist was deleted counts its album as one Lidarr does not have, the
     * one that keeps it too, so the closing line of the run says so, and none of them fails.
     */
    public function testEveryFullSyncCountsTheAlbumOfADeletedArtistAsNotInLidarr(): void
    {
        $service = $this->fullySynced();
        $this->deletedArtists = [1];

        foreach (['first', 'second', 'third'] as $sync) {
            $stats = $service->syncForce(preferBulkPathLookup: true);
            self::assertSame(1, $stats->unlisted()->total(), "The $sync sync counts the album as one Lidarr does not have.");
            $folders = [];
            foreach (array_keys($stats->unlisted()->toCounts()) as $name) {
                if (str_starts_with($name, 'notListed:')) {
                    $folders[] = Cast::toString(Json::decodeArrayOrEmpty(substr($name, strlen('notListed:')))[1] ?? '');
                }
            }
            self::assertSame([self::MUSIC], $folders, "The $sync sync counts it in its library folder.");
            self::assertSame(0, $stats->getFailed(), "The $sync sync fails no title.");
            self::assertSame([], $stats->getUnplacedTitleIds(), "The $sync sync leaves the album to no later scan.");
        }
    }

    /**
     * A full sync that holds the album back, as wave 1 of a parallel Scan & Update holds back an
     * album with new files to read, keeps the mark an earlier full sync gave it. Wave 2 reads only
     * the albums held back, and with the full wave 1 before it that is the album's second full
     * sync, so the album goes in the same Scan & Update as the artist's other albums.
     */
    public function testAnAlbumWaveOneHeldBackIsLetGoByWaveTwo(): void
    {
        $service = $this->fullySynced();
        $this->deletedArtists = [1];
        $service->syncForce(preferBulkPathLookup: true);
        self::assertSame(1, $this->marks());

        $waveOne = $service->syncForce(preferBulkPathLookup: true, skipTitleIds: [1]);
        self::assertSame(1, $this->marks(), 'Wave 1 did not read the album, so its mark stays.');
        self::assertSame([1], $waveOne->fullSyncs(), 'Wave 1 compared every other album the connection holds.');

        $this->waveTwo($service, [1], $waveOne->fullSyncs());
        self::assertSame([2], $this->heldTitles(), 'Wave 2 read the album, so it is the second full sync.');
        self::assertSame(0, $this->marks());
    }

    /** An album the first of the two Scan & Updates held back has its count from that run's wave 2, so the second run lets it go. */
    public function testAnAlbumHeldBackByTheFirstRunIsMarkedByItsWaveTwo(): void
    {
        $service = $this->fullySynced();
        $this->deletedArtists = [1];

        $waveOne = $service->syncForce(preferBulkPathLookup: true, skipTitleIds: [1]);
        self::assertSame(0, $this->marks());
        $this->waveTwo($service, [1], $waveOne->fullSyncs());
        self::assertSame([1, 2], $this->heldTitles(), 'One run alone takes nothing away.');
        self::assertSame(1, $this->marks());

        $service->syncForce(preferBulkPathLookup: true);
        self::assertSame([2], $this->heldTitles());
    }

    /** An album both waves of one run read, as one whose files changed during the scan, is counted once. */
    public function testAnAlbumBothWavesReadIsCountedOnce(): void
    {
        $service = $this->fullySynced();
        $this->deletedArtists = [1];

        $waveOne = $service->syncForce(preferBulkPathLookup: true, skipTitleIds: [2]);
        self::assertSame(1, $this->marks(), 'Wave 1 read the album and marked it.');
        $this->waveTwo($service, [2], $waveOne->fullSyncs(), [1, 2]);

        self::assertSame([1, 2], $this->heldTitles());
        self::assertSame(1, $this->marks(), 'Its mark stays for the next run.');
    }

    /** Wave 2 takes nothing away after a wave 1 that was not full, and neither does one Lidarr did not answer. */
    public function testWaveTwoCountsForNothingWithoutAFullWaveOneOrAnAnswer(): void
    {
        $service = $this->fullySynced();
        $this->deletedArtists = [1];
        $service->syncForce(preferBulkPathLookup: true);

        $partial = $service->syncForceForDirectories('lidarr', [self::ALBUMS[2]['folder']], preferBulkPathLookup: true);
        self::assertSame([], $partial->fullSyncs(), 'A sync of some albums is not full.');
        $this->waveTwo($service, [1], $partial->fullSyncs());
        self::assertSame([1, 2], $this->heldTitles());
        self::assertSame(1, $this->marks());

        $this->artistListFails = true;
        self::assertSame([], $service->syncForce(preferBulkPathLookup: true, skipTitleIds: [1])->fullSyncs(), 'A sync with a failed request is not full.');
        $this->waveTwo($service, [1], [1]);
        self::assertSame([1, 2], $this->heldTitles(), 'Lidarr did not answer wave 2.');
        self::assertSame(1, $this->marks());
    }

    /**
     * Wave 2 of a parallel Scan & Update: a force sync of the albums at `$readTitleIds`, which are
     * the held-back ones unless more are given, after a wave 1 that was full for `$fullSyncs`.
     *
     * @param list<int> $heldBack
     * @param list<int> $fullSyncs
     * @param list<int>|null $readTitleIds
     */
    private function waveTwo(ServarrSyncService $service, array $heldBack, array $fullSyncs, ?array $readTitleIds = null): void
    {
        $folders = array_map(static fn(int $titleId): string => self::ALBUMS[$titleId]['folder'], $readTitleIds ?? $heldBack);
        $service->syncForceForDirectories('lidarr', $folders, preferBulkPathLookup: true, heldBack: new HeldBackAlbums($heldBack, $fullSyncs));
    }

    /** It is the same when every sync goes by the folders of the libraries, as Get Latest from Media Managers does over all of them. */
    public function testASyncOfEveryLibraryFolderCountsAsAFullOne(): void
    {
        $service = $this->fullySynced();
        $this->deletedArtists = [1];

        $service->syncForceForDirectories('lidarr', [self::MUSIC]);
        self::assertSame([1, 2], $this->heldTitles());
        $service->syncForceForDirectories('lidarr', [self::MUSIC]);
        self::assertSame([2], $this->heldTitles());
    }

    /** An artist that comes back starts the count again, also when Lidarr gives it another ID. */
    public function testAnArtistThatComesBackStartsTheCountAgain(): void
    {
        $service = $this->fullySynced();
        $this->deletedArtists = [1];
        $service->syncForce(preferBulkPathLookup: true);

        $this->deletedArtists = [];
        $this->addedAgainAs = [1 => 71];
        $service->syncForce(preferBulkPathLookup: true);
        self::assertSame('71', $this->db->querySingle('SELECT artist_remote_id FROM mediamanager_titles WHERE media_title_id = 1'));

        $this->deletedArtists = [1];
        $service->syncForce(preferBulkPathLookup: true);
        self::assertSame([1, 2], $this->heldTitles(), 'The sync before found the artist, so this is the first of two.');
        $service->syncForce(preferBulkPathLookup: true);
        self::assertSame([2], $this->heldTitles());
    }

    /** A sync of only some albums that finds the artist again starts the count again too. */
    public function testAPartialSyncThatFindsTheAlbumStartsTheCountAgain(): void
    {
        $service = $this->fullySynced();
        $this->deletedArtists = [1];
        $service->syncForce(preferBulkPathLookup: true);
        self::assertSame(1, $this->marks());

        $this->deletedArtists = [];
        $service->syncChangedTitles('lidarr', [self::ALBUMS[1]['folder']]);
        $this->deletedArtists = [1];
        $service->syncForce(preferBulkPathLookup: true);
        self::assertSame([1, 2], $this->heldTitles());
    }

    /** An answer that failed, at whichever request, and a sync of only some albums count for nothing: they let nothing go and take no count away. */
    public function testAFailedAnswerAndASyncOfSomeAlbumsCountForNothing(): void
    {
        $service = $this->fullySynced();
        $this->deletedArtists = [1];

        $this->artistListFails = true;
        $service->syncForce(preferBulkPathLookup: true);
        $service->syncForce(preferBulkPathLookup: true);
        $this->artistListFails = false;
        $this->albumLookupFails = true;
        $service->syncForce(preferBulkPathLookup: true);
        $service->syncForce(preferBulkPathLookup: true);
        $this->albumLookupFails = false;
        $service->syncForceForDirectories('lidarr', [self::ALBUMS[1]['folder']]);
        $service->syncForceForDirectories('lidarr', [self::ALBUMS[1]['folder']]);
        $service->syncChangedTitles('lidarr', [self::ALBUMS[1]['folder']]);
        self::assertSame([1, 2], $this->heldTitles());
        self::assertSame(0, $this->marks(), 'None of them is the first of two.');

        $service->syncForce(preferBulkPathLookup: true);
        $this->albumLookupFails = true;
        $service->syncForce(preferBulkPathLookup: true);
        $this->albumLookupFails = false;
        $service->syncForceForDirectories('lidarr', [self::ALBUMS[1]['folder']]);
        self::assertSame([1, 2], $this->heldTitles());
        self::assertSame(1, $this->marks(), 'The first of two still counts.');

        $service->syncForce(preferBulkPathLookup: true);
        self::assertSame([2], $this->heldTitles());
    }

    /** A Lidarr whose list is empty lets no album go, however many syncs run, because a wrong path mapping or a new database answers that way too. */
    public function testAnEmptyArtistListLetsNothingGo(): void
    {
        $service = $this->fullySynced();
        $this->deletedArtists = [1, 2];

        for ($sync = 0; $sync < 3; $sync++) {
            $service->syncForce(preferBulkPathLookup: true);
        }
        self::assertSame([1, 2], $this->heldTitles());
        self::assertSame(0, $this->marks());
        self::assertStringContainsString('Tabularr kept all of them as managed by Music', implode("\n", $this->spy->messagesAt(LogLevel::Warning)));

        $this->deletedArtists = [1];
        $service->syncForce(preferBulkPathLookup: true);
        self::assertSame([1, 2], $this->heldTitles(), 'The empty lists were not the first of two.');
    }

    /** An album a scan just found and Lidarr does not know yet has no row to let go and no count. */
    public function testANewAlbumLidarrDoesNotKnowIsNotCounted(): void
    {
        $service = $this->fullySynced();
        $this->seedTrackedFile(3, self::MUSIC . '/Gamma/Third Album (2026)/01.flac', 'Third Album', 'album');

        $service->syncForce(preferBulkPathLookup: true);
        $service->syncForce(preferBulkPathLookup: true);

        self::assertSame(0, $this->marks());
        self::assertSame([1, 2], $this->heldTitles());
    }

    /** The sync with the marks of its count in place, after one full sync that found both albums. */
    private function fullySynced(): ServarrSyncService
    {
        $service = $this->service(owedReads: true);
        $this->db->exec('CREATE TABLE IF NOT EXISTS runtime.mediamanager_artist_folders (connection_id INTEGER NOT NULL, folder_path TEXT NOT NULL, remote_artist_id INTEGER NOT NULL, checked_at TEXT NOT NULL, PRIMARY KEY (connection_id, folder_path, remote_artist_id)) WITHOUT ROWID');
        $service->syncForce(preferBulkPathLookup: true);
        self::assertSame([1, 2], $this->heldTitles());

        return $service;
    }

    /** @return list<int> */
    private function heldTitles(): array
    {
        return array_values(array_map(intval(...), array_filter(explode(',', Cast::toString($this->db->querySingle('SELECT group_concat(media_title_id) FROM (SELECT media_title_id FROM mediamanager_titles ORDER BY 1)'))))));
    }

    private function marks(): int
    {
        return Cast::toInt($this->db->querySingle('SELECT count(*) FROM runtime.mediamanager_artist_folders WHERE remote_artist_id < 0'));
    }

    /** @return list<int> The artists Lidarr holds now, by the ID it gave each at first. */
    private function listedArtists(): array
    {
        return array_values(array_diff(array_keys(self::ARTISTS), $this->deletedArtists));
    }

    /** The first ID of the artist Lidarr holds under this ID now, or 0 when it holds none. */
    private function artistUnder(int $id): int
    {
        foreach ($this->listedArtists() as $artistId) {
            if (($this->addedAgainAs[$artistId] ?? $artistId) === $id) {
                return $artistId;
            }
        }

        return 0;
    }

    /** @return array<array-key, mixed> The artist as Lidarr holds it now. */
    private function artistNow(int $artistId): array
    {
        return ['id' => $this->addedAgainAs[$artistId] ?? $artistId] + self::artist($artistId);
    }

    /**
     * Writes the Lidarr row an earlier read leaves for the album title, with this artist id, as a
     * row whose read is complete. A null artist id leaves the row as a read that stored none.
     */
    private function stored(int $titleId, ?int $artistId, int $connectionId = 1): void
    {
        $this->execute('DELETE FROM mediamanager_titles WHERE media_title_id = :title', [':title' => $titleId]);
        $this->execute(
            'INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, artist_remote_id, remote_updated_at, created_at, updated_at)
             VALUES (:title, :connection, \'lidarr\', :album, ' . ($artistId === null ? 'NULL' : ':artist') . ', \'2000-01-01 00:00:00\', \'2000-01-01 00:00:00\', \'2000-01-01 00:00:00\')',
            [':title' => $titleId, ':connection' => $connectionId, ':album' => (string) self::ALBUMS[$titleId]['album']]
                + ($artistId === null ? [] : [':artist' => (string) $artistId]),
        );
    }

    /** Records Lidarr's import of the album title's track file under this artist, an hour ago. */
    private function imported(int $titleId, int $artistId): void
    {
        $this->history[] = [
            'id' => count($this->history) + 1,
            'artistId' => $artistId,
            'albumId' => self::ALBUMS[$titleId]['album'],
            'trackId' => 1,
            'eventType' => 'trackFileImported',
            'date' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600),
            'sourceTitle' => 'Release',
            'data' => ['importedPath' => self::trackPath($titleId), 'droppedPath' => '/downloads/01.flac'],
        ];
    }

    private static function trackPath(int $titleId): string
    {
        return self::ALBUMS[$titleId]['folder'] . '/01 - Opening.flac';
    }

    /** @return list<string> */
    private function folders(): array
    {
        return array_values(array_map(static fn(array $album): string => $album['folder'], self::ALBUMS));
    }

    private function artistListDownloads(): int
    {
        return count(array_keys($this->requests, self::ARTIST_LIST_URL, true));
    }

    private function historyReads(): int
    {
        return count(array_filter($this->requests, static fn(string $url): bool => str_contains($url, '/history')));
    }

    /**
     * The page of the history a paged read asks for, newest first, as the manager answers it.
     *
     * @param list<array<string, mixed>> $records the history, oldest first
     */
    private static function historyPage(string $url, array $records): string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $page = max(1, Cast::toInt($query['page'] ?? 1));
        $size = max(1, Cast::toInt($query['pageSize'] ?? 10));

        return json_encode([
            'page' => $page,
            'pageSize' => $size,
            'sortKey' => 'date',
            'sortDirection' => 'descending',
            'totalRecords' => count($records),
            'records' => array_slice(array_reverse($records), ($page - 1) * $size, $size),
        ], JSON_THROW_ON_ERROR);
    }

    /** @return list<string> Every read of one artist by its id, in the order sent. */
    private function artistReads(): array
    {
        return array_values(array_filter($this->requests, static fn(string $url): bool => preg_match('#/api/v1/artist/\d+$#', $url) === 1));
    }

    private function trackFileReads(int $artistId): int
    {
        return count(array_keys($this->requests, 'http://lidarr.fixture/api/v1/trackfile?artistId=' . $artistId, true));
    }

    /**
     * Every row the pass wrote to the media manager tables, without the moments it wrote them.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function writtenRows(): array
    {
        $rows = [];
        foreach (self::WRITTEN_TABLES as $table) {
            $rows[$table] = [];
            $result = $this->db->query('SELECT * FROM ' . $table . ' ORDER BY 2, 3');
            self::assertNotFalse($result);
            while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
                $rows[$table][] = array_filter(
                    $row,
                    static fn(string $column): bool => $column !== 'id' && !str_ends_with($column, '_at'),
                    ARRAY_FILTER_USE_KEY,
                );
            }
        }

        return $rows;
    }

    private function forgetWrittenRows(): void
    {
        foreach (array_reverse(self::WRITTEN_TABLES) as $table) {
            $this->execute('DELETE FROM ' . $table);
        }
    }

    /** @return array<array-key, mixed> The recorded artist, as Lidarr holds the one with this id. */
    private static function artist(int $artistId): array
    {
        $artist = self::fixture('lidarr', 'item-detail')->bodyArray();
        $artist['id'] = $artistId;
        $artist['path'] = self::ARTISTS[$artistId];
        $artist['artistName'] = basename(self::ARTISTS[$artistId]);
        $artist['foreignArtistId'] = 'artist-' . $artistId;
        $artist['tags'] = [];

        return $artist;
    }

    /** @return list<array<array-key, mixed>> The recorded track file of each album of this artist. */
    private static function trackFiles(int $artistId): array
    {
        $files = [];
        $recorded = self::recordedRows('lidarr', 'files')[0];
        foreach (self::ALBUMS as $titleId => $album) {
            if ($album['artist'] !== $artistId) {
                continue;
            }
            $files[] = ['id' => 10 * $titleId, 'artistId' => $artistId, 'albumId' => $album['album'], 'path' => self::trackPath($titleId)] + $recorded;
        }

        return $files;
    }

    /** @return array<array-key, mixed>|null The recorded album, as Lidarr holds the one with this id. */
    private static function album(int $albumId): ?array
    {
        foreach (self::ALBUMS as $titleId => $album) {
            if ($album['album'] === $albumId) {
                $record = self::recordedRows('lidarr', 'albums-by-ids')[0];
                $record['id'] = $albumId;
                $record['artistId'] = $album['artist'];
                $record['title'] = basename($album['folder']);
                $record['foreignAlbumId'] = 'album-' . $titleId;
                unset($record['artist']);

                return $record;
            }
        }

        return null;
    }

    /** Builds real clients, the real resolver, and repositories around the fake Lidarr. */
    private function service(bool $historyFails = false, bool $owedReads = false): ServarrSyncService
    {
        $this->spy = new SpyLogger();
        $this->logger = $this->spy;
        $factory = new SqliteRunnerFactory();
        $owed = $owedReads ? $this->owedReads($factory) : self::createStub(MediaManagerOwedReads::class);
        $http = $this->http(function (string $url) use ($historyFails): array {
            $api = 'http://lidarr.fixture/api/v1';
            if ($this->stoppedAt > 0 && count($this->requests) === $this->stoppedAt) {
                // @phpstan-ignore throw.outsideBootstrap (the throw stands in for a process that ends at this request)
                throw new \RuntimeException('The pass was stopped at request ' . $this->stoppedAt . '.');
            }
            if ($this->unansweredFrom > 0 && count($this->requests) >= $this->unansweredFrom) {
                return [503, ''];
            }
            if ($url === self::ARTIST_LIST_URL) {
                return $this->artistListFails ? [503, ''] : [200, json_encode(array_map($this->artistNow(...), $this->listedArtists()), JSON_THROW_ON_ERROR)];
            }
            if (preg_match('#^' . preg_quote($api, '#') . '/artist/(\d+)$#', $url, $match) === 1) {
                $id = $this->artistUnder((int) $match[1]);
                return $id > 0 ? [200, json_encode($this->artistNow($id), JSON_THROW_ON_ERROR)] : [404, ''];
            }
            if (preg_match('#/trackfile\?artistId=(\d+)$#', $url, $match) === 1) {
                return [200, json_encode(self::trackFiles($this->artistUnder((int) $match[1])), JSON_THROW_ON_ERROR)];
            }
            if (preg_match('#/album\?foreignAlbumId=album-(\d+)$#', $url, $match) === 1) {
                $listed = in_array(self::ALBUMS[(int) $match[1]]['artist'], $this->listedArtists(), true);
                return $this->albumLookupFails ? [503, ''] : [200, $listed ? json_encode([self::album(self::ALBUMS[(int) $match[1]]['album'])], JSON_THROW_ON_ERROR) : '[]'];
            }
            if (str_contains($url, '/album?albumIds=')) {
                preg_match_all('#albumIds=(\d+)#', $url, $matches);
                $albums = array_values(array_filter(array_map(static fn(string $id): ?array => self::album((int) $id), $matches[1])));
                return [200, json_encode($albums, JSON_THROW_ON_ERROR)];
            }
            if (preg_match('#/track\?albumId=(\d+)$#', $url, $match) === 1) {
                $tracks = self::recordedRows('lidarr', 'tracks-by-album');
                $track = ['id' => (int) $match[1] + 1, 'albumId' => (int) $match[1], 'trackFileId' => (int) $match[1] / 10] + $tracks[0];
                return [200, json_encode([$track], JSON_THROW_ON_ERROR)];
            }
            if (str_contains($url, '/history?')) {
                return $historyFails ? [503, ''] : [200, self::historyPage($url, $this->history)];
            }
            if (str_ends_with($url, '/system/status')) {
                return [200, '{"appName":"Lidarr"}'];
            }
            return [200, '[]'];
        });

        $repository = new MediaManagerSatelliteRepository($this->main, $this->logger, $factory, self::createStub(VersionedCache::class), new MediaIdentityRepository($this->main, $this->logger, $factory), resultHandler: new ResultHandler($this->logger));
        $meta = ServarrTypeMeta::forType('lidarr');
        if ($meta === null) {
            self::fail('Lidarr has no Servarr type.');
        }
        $contexts = self::createStub(ServarrContextProcessor::class);
        $contexts->method('create')->willReturnCallback(static fn(string $path): ServarrContext => new ServarrContext($meta, $path, 'http://lidarr.fixture', 'fixture-token', 1, 'Music'));
        $contexts->method('extractExternalId')->willReturn(null);
        $contexts->method('coveredLibraryPaths')->willReturnCallback(fn(): array => $this->libraries);
        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('mergeTitles')->willReturn(Result::successWithInt(0));
        $failures = new ServarrFetchFailureTracker();
        $policy = self::createStub(ScanExclusionPolicyFactory::class);
        $policy->method('current')->willReturn(ScanExclusionPolicy::fromLists([], [], [], []));
        $itemClient = new ServarrItemClient($this->logger, $http, $failures);
        $trackFiles = new LidarrTrackFileClient($this->logger, $http, $failures);
        $albums = new LidarrAlbumClient($this->logger, $http, $failures);
        $transaction = new MediaWriteTransaction($this->main, $this->logger, $factory);
        $resolver = new LidarrArtistResolver(
            new MediaManagerArtistFolderRepository($this->main, $this->logger, $factory),
            $repository,
            $trackFiles,
            $transaction,
            new ResultHandler($this->logger),
            $this->logger,
            $albums,
        );

        return ServarrSyncGraph::service(
            $this->logger,
            $contexts,
            new ServarrBulkClient($this->logger, $http, $failures),
            $itemClient,
            new ServarrLookupClient($this->logger, $http, $failures, $itemClient),
            new ServarrTagClient($this->logger, $http, $failures),
            new SonarrEpisodeClient($this->logger, $http, $failures),
            $albums,
            new LidarrTrackClient($this->logger, $http, $failures),
            $trackFiles,
            new ServarrFilesClient($this->logger, $http, $failures),
            $repository,
            new MediaManagerTitleRepository($this->main, $this->logger, $factory, new TitleNameRepository($this->main, $this->logger, $factory)),
            new MediaManagerTitleAbsenceRepository($this->main, $this->logger, $factory),
            new ServarrQualityProfileClient($this->logger, $http, $failures),
            $merge,
            $transaction,
            new ResultHandler($this->logger),
            $failures,
            $resolver,
            $policy,
            new ServarrCustomFormatClient($http, $this->logger),
            self::createStub(ServarrRootFolderRecorder::class),
            self::createStub(ServarrOwedPathSender::class),
            $owed,
            self::createConfiguredStub(AbsoluteEpisodeLinks::class, ['linkTitle' => Result::successWithArray([])]),
            self::createConfiguredStub(\App\MediaManager\SonarrFilePlacer::class, ['place' => \App\Core\Models\Result::successWithArray(['files' => [], 'entries' => []]), 'withAnotherFilesRecord' => \App\Core\Models\Result::successWithArray([])]),
            new ServarrHistoryLookup(new ServarrHistoryClient($this->logger, $http, $failures), $this->logger),
            self::createStub(\App\Connections\Servarr\Resolution\ServarrTitlesElsewhere::class),
        );
    }
}
