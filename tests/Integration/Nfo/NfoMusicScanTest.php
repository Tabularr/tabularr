<?php

declare(strict_types=1);

namespace Tests\Integration\Nfo;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Model\MountMap;
use App\Config\Registry\LibraryRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Progress\NullWorkProgress;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Access\LinkedFileRule;
use App\Library\Exclusions\ScanExclusionPolicy;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Libraries\LibraryRepository;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Owed\OwedWorkLedger;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\FileSearch;
use App\Library\Scanner\ScanTitlePathCache;
use App\MetadataProvider\MetadataProviderIdChanges;
use App\Nfo\Reading\NfoFileReader;
use App\Nfo\Scan\NfoReadPass;
use App\Nfo\Scan\NfoStorage;
use App\Nfo\Scan\NfoWalkFactory;
use App\Nfo\Storage\NfoArtistJoin;
use App\Nfo\Storage\NfoFileRepository;
use App\Nfo\Storage\NfoIdChanges;
use App\Nfo\Storage\NfoJoin;
use App\Nfo\Storage\NfoTitleIdRepository;
use App\Nfo\Storage\NfoValueWriter;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\FixedInstallationId;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * What scans read of `album.nfo` and `artist.nfo`, and whom an artist's file joins. The walk, the
 * reader, the repositories, and the schema are real, and the media rows are the ones a scan leaves.
 */
final class NfoMusicScanTest extends LibraryMutationDatabaseTest
{
    use CreatesTemporaryDirectories;

    private const string LANTERNFISH = '11111111-1111-4111-8111-111111111111';

    private const string OTHER = '22222222-2222-4222-8222-222222222222';

    private string $music;
    private int $depth = 2;
    private bool $reads = true;

    /** @var list<string> the files opened */
    private array $opened = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->music = PathNormalizer::normalize($this->createTemporaryDirectory('nfo-music')) . '/Music';
        mkdir($this->music);
    }

    public function testAnAlbumsAndAnArtistsFileAreReadByTheScanThatFindsThem(): void
    {
        $title = $this->album('Lanternfish/First Light (2001)');
        $this->write('Lanternfish/First Light (2001)/album.nfo', '<album><title>First Light</title><review>At night.</review><style>Drone</style><label>Northlight</label><type>EP</type>'
            . '<releasedate>2001-02-03</releasedate><artist>Lanternfish</artist><musicbrainzreleasegroupid>' . self::OTHER . '</musicbrainzreleasegroupid></album>');
        $this->write('Lanternfish/artist.nfo', '<artist><name>Lanternfish</name><biography>A trio.</biography><genre>Ambient</genre><style>Drone</style><formed>1998</formed></artist>');
        // Neither lies in its place, and a track's own file is no role.
        mkdir($this->music . '/Lanternfish/First Light (2001)/CD1');
        $this->write('Lanternfish/First Light (2001)/CD1/album.nfo', '<album><title>Wrong</title></album>');
        $this->write('Lanternfish/First Light (2001)/CD1/artist.nfo', '<artist><name>Wrong</name></artist>');
        $this->write('Lanternfish/First Light (2001)/01.nfo', '<musicvideo><title>Wrong</title></musicvideo>');
        $this->write('Lanternfish/First Light (2001)/movie.nfo', '<movie><title>Wrong</title></movie>');
        touch($this->music . '/Lanternfish/First Light (2001)/01.mkv');

        self::assertSame(2, $this->scan());

        self::assertSame(
            [['media_title_id' => $title, 'is_winner' => 1, 'title' => 'First Light', 'artist' => 'Lanternfish', 'album_type' => 'EP', 'record_label' => 'Northlight', 'styles_json' => '["Drone"]', 'release_date' => '2001-02-03', 'year' => 2001, 'musicbrainz_release_group_id' => self::OTHER, 'imdb_id' => null]],
            $this->rows('SELECT media_title_id, is_winner, title, artist, album_type, record_label, styles_json, release_date, year, musicbrainz_release_group_id, imdb_id FROM nfo_titles'),
        );
        self::assertSame(
            [['name' => 'Lanternfish', 'genres_json' => '["Ambient"]', 'styles_json' => '["Drone"]', 'formed_on' => '1998', 'biography' => 'A trio.']],
            $this->rows('SELECT name, genres_json, styles_json, formed_on, (SELECT value FROM shared_strings WHERE id = summary_id) AS biography FROM nfo_people'),
        );
        self::assertSame([['role_kind' => 'artist', 'media_title_id' => null], ['role_kind' => 'album', 'media_title_id' => $title]], $this->rows('SELECT role_kind, media_title_id FROM nfo_files ORDER BY role_kind DESC'));
        self::assertSame([['media_title_id' => $title, 'data_went' => 0]], $this->rows('SELECT media_title_id, data_went FROM owed_title_merges'));

        $this->opened = [];
        self::assertSame(0, $this->scan());
        self::assertSame([], $this->opened, 'A file that stayed the same is not opened.');
    }

    public function testALibraryThatReadsNoneIsNotAsked(): void
    {
        $this->reads = false;
        $this->album('Lanternfish/First Light (2001)');
        $this->write('Lanternfish/First Light (2001)/album.nfo', '<album><title>A</title></album>');

        self::assertNull($this->walks()->create());
        self::assertSame(0, $this->scan());
        self::assertSame([[], []], [$this->opened, $this->rows('SELECT id FROM nfo_files')]);
    }

    public function testAChangedFileIsReadAgainAndAGoneOneLeaves(): void
    {
        $title = $this->album('Lanternfish/First Light (2001)');
        $album = $this->write('Lanternfish/First Light (2001)/album.nfo', '<album><title>A</title><musicbrainzreleasegroupid>' . self::OTHER . '</musicbrainzreleasegroupid></album>');
        $artist = $this->write('Lanternfish/artist.nfo', '<artist><name>A</name></artist>');
        $this->scan();
        $this->exec('DELETE FROM owed_title_merges');

        $this->write('Lanternfish/First Light (2001)/album.nfo', '<album><title>Longer</title></album>');
        $this->write('Lanternfish/artist.nfo', '<artist><name>Longer</name></artist>');
        self::assertSame(2, $this->scan());
        self::assertSame([['title' => 'Longer']], $this->rows('SELECT title FROM nfo_titles'));
        self::assertSame([['name' => 'Longer']], $this->rows('SELECT name FROM nfo_people'));
        self::assertSame([['media_title_id' => $title, 'data_went' => 1]], $this->rows('SELECT media_title_id, data_went FROM owed_title_merges'), 'An id that went leaves the album with the merge.');

        unlink($album);
        unlink($artist);
        self::assertSame(0, $this->scan());
        self::assertSame([[], []], [$this->rows('SELECT id FROM nfo_titles'), $this->rows('SELECT id FROM nfo_people')]);
        self::assertSame([['gone' => 2]], $this->rows('SELECT COUNT(*) AS gone FROM nfo_files WHERE deleted_at IS NOT NULL'));
    }

    /** A file that says the same again, as Get Latest reads each, owes nothing. */
    public function testAFileReadAgainThatSaysTheSameOwesNoMerge(): void
    {
        $this->album('Lanternfish/First Light (2001)');
        $this->write('Lanternfish/First Light (2001)/album.nfo', '<album><title>A</title><style>B</style></album>');
        $this->scan();
        $this->exec('DELETE FROM owed_title_merges');
        $this->exec('UPDATE nfo_files SET read_owed = 1, content_hash = NULL');

        self::assertSame(1, $this->scan(changed: []));
        self::assertSame([], $this->rows('SELECT media_title_id FROM owed_title_merges'));
    }

    /** A scan of an album folder alone, as a watcher's is, lists no folder above it. */
    public function testAScanOfAnAlbumFolderReadsItsArtistsFile(): void
    {
        $this->album('Lanternfish/First Light (2001)');
        $artist = $this->write('Lanternfish/artist.nfo', '<artist><name>A</name></artist>');
        $this->write('Other/artist.nfo', '<artist><name>B</name></artist>');

        self::assertSame(1, $this->scan(directories: [$this->music . '/Lanternfish/First Light (2001)']));
        self::assertSame([$artist], $this->opened);
        self::assertSame(0, $this->scan(directories: [$this->music . '/Lanternfish/First Light (2001)']));
    }

    /** The folder above is listed by no slice of an artist who fills several, nor by a scan of one album. */
    public function testAnArtistsFileAboveTheScannedFolderIsToldGone(): void
    {
        $this->album('Lanternfish/First Light (2001)');
        $folder = $this->music . '/Lanternfish/First Light (2001)';
        $artist = $this->write('Lanternfish/artist.nfo', '<artist><name>A</name></artist>');
        $this->scan();
        $this->scan(directories: [$folder]);
        self::assertCount(1, $this->rows('SELECT id FROM nfo_people'));

        unlink($artist);
        $this->scan(files: [$folder . '/01.flac']);
        self::assertCount(1, $this->rows('SELECT id FROM nfo_people'), 'A scan of one file says nothing of what is gone.');
        $this->scan(directories: [$folder]);
        self::assertSame([], $this->rows('SELECT id FROM nfo_people'));
    }

    /** A folder of a share that does not answer tells nothing. */
    public function testAnArtistsFileWhoseFolderDoesNotAnswerStays(): void
    {
        $this->album('Lanternfish/First Light (2001)');
        $artist = $this->write('Lanternfish/artist.nfo', '<artist><name>A</name></artist>');
        $this->scan();
        unlink($artist);
        $this->scan(directories: [$this->music . '/Lanternfish/First Light (2001)'], storage: new class extends NfoStorage {
            #[\Override]
            public function failed(string $path): bool
            {
                return true;
            }
        });

        self::assertCount(1, $this->rows('SELECT id FROM nfo_people'));
    }

    public function testAScanOfOneTrackReadsItsAlbumsAndItsArtistsFile(): void
    {
        $this->album('Lanternfish/First Light (2001)');
        $this->write('Lanternfish/First Light (2001)/album.nfo', '<album><title>A</title></album>');
        $this->write('Lanternfish/artist.nfo', '<artist><name>A</name></artist>');

        self::assertSame(2, $this->scan(files: [$this->music . '/Lanternfish/First Light (2001)/01.flac']));
    }

    /** An event of an artist's file names the file, which is gone here, and lies above every album. */
    public function testAScanOfAnArtistsFileAloneReadsItAndTellsThatItIsGone(): void
    {
        $artist = $this->write('Lanternfish/artist.nfo', '<artist><name>A</name></artist>');
        self::assertSame(1, $this->scan(files: [$artist]));
        unlink($artist);
        self::assertSame(0, $this->scan(files: [$artist]));
        self::assertSame([], $this->rows('SELECT id FROM nfo_people'));
    }

    public function testALibraryOfAlbumFoldersReadsTheArtistsFileInOne(): void
    {
        $this->depth = 1;
        $this->album('Lanternfish - First Light');
        $this->write('Lanternfish - First Light/artist.nfo', '<artist><name>A</name></artist>');

        self::assertSame(1, $this->scan());
        self::assertSame([['name' => 'A']], $this->rows('SELECT name FROM nfo_people'));
    }

    public function testAnotherRootAndAnAddressSayNothing(): void
    {
        $this->album('A/B');
        $this->album('A/C');
        $this->write('A/B/album.nfo', '<artist><name>Wrong</name></artist>');
        $this->write('A/C/album.nfo', 'https://www.imdb.com/title/tt0078748/');
        $this->write('A/artist.nfo', '<album><title>Wrong</title></album>');

        self::assertSame(3, $this->scan());
        self::assertSame([[], []], [$this->rows('SELECT id FROM nfo_titles'), $this->rows('SELECT id FROM nfo_people')]);
        self::assertSame(['wrong_root', 'not_nfo', 'wrong_root'], array_column($this->rows('SELECT state_kind FROM nfo_files ORDER BY file_path'), 'state_kind'));
    }

    public function testAReleaseTwoAlbumsFilesNameOwesTheOtherAMerge(): void
    {
        $one = $this->album('A/One');
        $two = $this->album('A/Two');
        $release = static fn(string $id): string => '<album><title>A</title><musicbrainzreleasegroupid>' . self::OTHER . '</musicbrainzreleasegroupid><musicbrainzalbumid>' . $id . '</musicbrainzalbumid></album>';
        $this->write('A/One/album.nfo', $release(self::LANTERNFISH));
        $this->scan();
        $this->exec('DELETE FROM owed_title_merges');

        $file = $this->write('A/Two/album.nfo', $release(self::LANTERNFISH));
        $this->scan();
        self::assertSame([['media_title_id' => $one, 'data_went' => 0], ['media_title_id' => $two, 'data_went' => 0]], $this->owed());

        $this->write('A/Two/album.nfo', $release(self::OTHER) . ' ');
        $this->scan();
        self::assertSame([['media_title_id' => $one, 'data_went' => 0], ['media_title_id' => $two, 'data_went' => 1]], $this->owed(), 'The other counts its own again.');

        $this->write('A/Two/album.nfo', $release(self::LANTERNFISH));
        $this->scan();
        $this->owed();
        unlink($file);
        $this->scan();
        self::assertSame([['media_title_id' => $one, 'data_went' => 0], ['media_title_id' => $two, 'data_went' => 1]], $this->owed());
    }

    public function testAnArtistsFileJoinsByItsIdThenByTheOnePerformerOfItsName(): void
    {
        $title = $this->album('Z/B');
        $this->person(1, 'Lanternfish', self::LANTERNFISH);
        $this->person(2, 'KELP');
        $this->person(3, 'Genesis');
        $this->person(4, 'genesis', self::LANTERNFISH . 'x');
        $this->person(5, 'Solo', self::OTHER);
        // An actor of the name is no performer, and a conductor is none either.
        $this->person(6, 'Kelp');
        $this->person(7, 'Baton');
        foreach ([2, 3, 4, 5] as $person) {
            $this->performs($title, $person);
        }
        $this->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, created_at, updated_at) VALUES ({$title}, 6, 'actor', 'n', 'n')");
        $this->artist('a', 'Another Name', self::LANTERNFISH);
        $this->artist('b', 'Kelp');
        $this->artist('c', 'Genesis');
        $this->artist('d', 'Solo', '33333333-3333-4333-8333-333333333333');
        $this->artist('e', 'Baton');
        $this->artist('f', 'Kelp', '44444444-4444-4444-8444-444444444444');
        $this->scan();

        self::assertSame(6, $this->joined());

        self::assertSame(
            [['a', 1, 'musicbrainz', 1], ['b', 2, 'name', 1], ['c', null, 'several', 0], ['d', null, 'other_id', 0], ['e', null, 'unknown', 0], ['f', 2, 'name', 0]],
            $this->joins(),
            'Of two files of one person the first by path speaks.',
        );
        self::assertSame(0, $this->joined(), 'A second join writes nothing.');
        self::assertSame(7, RowCast::int($this->rows('SELECT COUNT(*) AS n FROM people')[0]['n'] ?? null), 'A file makes no person.');
    }

    public function testAnArtistsFileIsAskedAgainAsThePeopleChange(): void
    {
        $title = $this->album('Z/B');
        $this->artist('a', 'Kelp');
        $this->artist('b', 'Kelp', self::OTHER);
        $this->scan();
        $this->joined();
        self::assertSame([['a', null, 'unknown', 0], ['b', null, 'unknown', 0]], $this->joins());

        $this->person(1, 'Kelp');
        $this->performs($title, 1);
        $this->joined();
        self::assertSame([['a', 1, 'name', 1], ['b', 1, 'name', 0]], $this->joins());

        $this->exec("UPDATE people SET musicbrainz_artist_id = '" . self::OTHER . "' WHERE id = 1");
        $this->joined();
        self::assertSame([['a', 1, 'name', 0], ['b', 1, 'musicbrainz', 1]], $this->joins(), 'One joined by its ID speaks first.');

        $this->person(2, 'KELP');
        $this->performs($title, 2);
        $this->joined();
        self::assertSame([['a', null, 'several', 0], ['b', 1, 'musicbrainz', 1]], $this->joins());

        $this->exec('DELETE FROM media_title_people');
        $this->exec('DELETE FROM people');
        $this->joined();
        self::assertSame([['a', null, 'unknown', 0], ['b', null, 'unknown', 0]], $this->joins());
    }

    /** A credit of more artists than one value holds leaves the artist to the next source. */
    public function testMoreArtistsAndLabelsThanOneValueHoldsAreNotKept(): void
    {
        $this->album('A/B');
        $credits = implode('', array_map(static fn(int $n): string => '<artist>' . str_repeat('x', 100) . $n . '</artist><label>' . str_repeat('y', 100) . $n . '</label>', range(1, 6)));
        $this->write('A/B/album.nfo', '<album><title>First</title>' . $credits . '</album>');
        $this->scan();

        self::assertSame([['title' => 'First', 'artist' => null, 'record_label' => null]], $this->rows('SELECT title, artist, record_label FROM nfo_titles'));
    }

    /** A tag writes an ID in capitals, and it is the same ID. */
    public function testAnIdIsTheSameInAnyCase(): void
    {
        $title = $this->album('Z/B');
        $upper = 'ABCDEF11-1111-4111-8111-111111111111';
        $this->person(1, 'Kelp', $upper);
        $this->performs($title, 1);
        $this->artist('a', 'Another Name', strtolower($upper));
        $this->scan();
        $this->joined();

        self::assertSame([['a', 1, 'musicbrainz', 1]], $this->joins());

        $this->person(2, 'Kelp Twice', strtolower($upper));
        $this->joined();
        self::assertSame([['a', 2, 'musicbrainz', 1]], $this->joins(), 'Of two spellings of one ID the one written alike is meant.');
        $this->exec('DELETE FROM people WHERE id = 2');

        // Mixed, which no index finds, the ID of the one performer of the name is still the file's.
        $this->exec("UPDATE people SET musicbrainz_artist_id = 'ABcdef11-1111-4111-8111-111111111111'");
        $this->write('a/artist.nfo', '<artist><name>Kelp</name><musicbrainzartistid>' . $upper . '</musicbrainzartistid></artist>');
        $this->scan();
        $this->joined();
        self::assertSame([['a', 1, 'musicbrainz', 1]], $this->joins());
    }

    /** The artist's own file speaks before one in an album's folder, whatever the album is called. */
    public function testOfTwoFilesOfOnePersonTheOneHigherUpSpeaks(): void
    {
        $title = $this->album('Kelp/AAA');
        $this->person(1, 'Kelp');
        $this->performs($title, 1);
        $this->write('Kelp/AAA/artist.nfo', '<artist><name>Kelp</name></artist>');
        $this->write('Kelp/artist.nfo', '<artist><name>Kelp</name></artist>');
        $this->scan();
        $this->joined();

        self::assertSame([['AAA', 1, 'name', 0], ['Kelp', 1, 'name', 1]], $this->joins());
    }

    /** Two artists of one name are one person while no tag holds their IDs, so neither file speaks of it. */
    public function testFilesOfOneNameWhoseIdsDifferJoinNobodyByIt(): void
    {
        $title = $this->album('Z/B');
        $this->person(1, 'Genesis');
        $this->performs($title, 1);
        $this->artist('a', 'Genesis', self::LANTERNFISH);
        $this->artist('b', 'GENESIS', self::OTHER);
        $this->artist('c', 'Genesis');
        $this->scan();
        $this->joined();
        self::assertSame([['a', null, 'several', 0], ['b', null, 'several', 0], ['c', null, 'several', 0]], $this->joins());

        $this->exec("UPDATE people SET musicbrainz_artist_id = '" . self::LANTERNFISH . "'");
        $this->joined();
        self::assertSame([['a', 1, 'musicbrainz', 1], ['b', null, 'other_id', 0], ['c', 1, 'name', 0]], $this->joins(), 'One ID says which of them it is.');

        $this->exec('UPDATE people SET musicbrainz_artist_id = NULL');
        unlink($this->music . '/b/artist.nfo');
        $this->scan();
        $this->joined();
        self::assertSame([['a', 1, 'name', 1], ['c', 1, 'name', 0]], $this->joins());
    }

    /** Another process joins the files, or removes the person, between the question and the answer. */
    public function testAJoinHoldsAgainstWhatAnotherProcessWroteMeanwhile(): void
    {
        $title = $this->album('Z/B');
        $this->person(1, 'Kelp');
        $this->performs($title, 1);
        $this->artist('a', 'Kelp');
        $this->artist('b', 'Kelp');
        $this->scan();
        $this->exec('PRAGMA foreign_keys = ON');

        foreach ([
            "UPDATE nfo_people SET person_id = 1, join_kind = 'name', is_winner = 1 WHERE name = 'Kelp' AND nfo_file_id = (SELECT MAX(id) FROM nfo_files WHERE file_path LIKE '%/b/artist.nfo')" => [['a', 1, 'name', 1], ['b', 1, 'name', 0]],
            'DELETE FROM media_title_people; DELETE FROM people' => [['a', null, 'unknown', 0], ['b', null, 'unknown', 0]],
        ] as $meanwhile => $joins) {
            $this->exec('UPDATE nfo_people SET person_id = NULL, join_kind = NULL, is_winner = 0');
            $transaction = new class ($this->db, $meanwhile, $this->main, $this->logger, $this->factory) extends MediaWriteTransaction {
                public function __construct(private readonly SqliteConnection $meanwhileDb, private readonly string $meanwhile, MainDatabase $main, LoggerInterface $logger, SqliteRunnerFactory $factory)
                {
                    parent::__construct($main, $logger, $factory);
                }

                #[\Override]
                public function run(callable $operation): mixed
                {
                    $this->meanwhileDb->exec($this->meanwhile);

                    return parent::run($operation);
                }
            };

            self::assertSucceeded(new NfoArtistJoin($this->main, $this->logger, $this->factory, $transaction)->refresh());
            self::assertSame($joins, $this->joins());
        }
    }

    /** A track's performer is one too, and a file Tabularr wrote says nothing of anybody. */
    public function testATracksPerformerCountsAndAWrittenFileDoesNot(): void
    {
        $title = $this->album('Z/B');
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (1, {$title}, 1, 'n', 'n')");
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (1, 1, {$title}, 1, 'n', 'n')");
        $this->person(1, 'Kelp');
        $this->exec("INSERT INTO media_entry_people (media_entry_id, person_id, role_kind, created_at, updated_at) VALUES (1, 1, 'performer', 'n', 'n')");
        $this->artist('a', 'Kelp');
        $this->scan();
        $this->joined();
        self::assertSame([['a', 1, 'name', 1]], $this->joins());

        $this->exec('UPDATE nfo_files SET written_hash = content_hash');
        $this->joined();
        self::assertSame([['a', null, 'written', 0]], $this->joins());
    }

    /** @return list<array<string, mixed>> the merges owed, which are settled */
    private function owed(): array
    {
        $owed = $this->rows('SELECT media_title_id, data_went FROM owed_title_merges ORDER BY media_title_id');
        $this->exec('DELETE FROM owed_title_merges');

        return $owed;
    }

    /** @return list<array{string, int|null, string|null, int}> the folder of each artist's file and what it joined */
    private function joins(): array
    {
        return array_map(static fn(array $row): array => [
            basename(dirname(RowCast::string($row['file_path'] ?? null))),
            RowCast::nullableInt($row['person_id'] ?? null),
            RowCast::nullableString($row['join_kind'] ?? null),
            RowCast::int($row['is_winner'] ?? null),
        ], $this->rows('SELECT f.file_path, n.person_id, n.join_kind, n.is_winner FROM nfo_people n JOIN nfo_files f ON f.id = n.nfo_file_id ORDER BY f.file_path'));
    }

    private function joined(): int
    {
        return RowCast::int(self::assertSucceeded(new NfoArtistJoin($this->main, $this->logger, $this->factory, $this->transaction)->refresh()));
    }

    private function artist(string $folder, string $name, string $id = ''): void
    {
        $this->write($folder . '/artist.nfo', '<artist><name>' . $name . '</name><musicbrainzartistid>' . $id . '</musicbrainzartistid></artist>');
    }

    private function person(int $id, string $name, ?string $musicBrainzId = null): void
    {
        $this->exec("INSERT INTO people (id, name, musicbrainz_artist_id, created_at, updated_at) VALUES ({$id}, '{$name}', " . ($musicBrainzId === null ? 'NULL' : "'{$musicBrainzId}'") . ", 'n', 'n')");
    }

    private function performs(int $title, int $person): void
    {
        $this->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, created_at, updated_at) VALUES ({$title}, {$person}, 'performer', 'n', 'n')");
    }

    private function album(string $folder): int
    {
        $path = $this->music . '/' . $folder;
        mkdir($path, recursive: true);
        touch($path . '/01.flac');
        $this->exec("INSERT INTO media_titles (title_path, kind, created_at, updated_at) VALUES ('{$path}', 'album', 'n', 'n')");
        $title = $this->db->lastInsertRowID();
        $this->exec("INSERT INTO media_items (media_title_id, kind, created_at, updated_at) VALUES ({$title}, 'media', 'n', 'n')");
        $this->exec('INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES (' . $this->db->lastInsertRowID() . ", '{$path}/01.flac', '01.flac', 'flac', 0, 1, 'n')");

        return $title;
    }

    private function write(string $path, string $bytes): string
    {
        $path = $this->music . '/' . $path;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), recursive: true);
        }
        $mtime = is_file($path) ? (int) filemtime($path) + 10 : 1_700_000_000;
        file_put_contents($path, $bytes);
        touch($path, $mtime);
        clearstatcache();

        return $path;
    }

    /**
     * @param list<string> $directories
     * @param list<string> $files
     * @param list<string>|null $changed the changed-title ledger, or every title
     */
    private function scan(array $directories = [], array $files = [], ?array $changed = null, ?NfoStorage $storage = null): int
    {
        $directories = $directories === [] && $files === [] ? [$this->music] : $directories;
        $walk = $this->walks($storage)->create();
        if ($walk !== null) {
            $search = $this->search();
            $search->noteNfoFiles($walk->paths());
            $search->searchScope($directories, $files);
            $walk->noteSlice($directories, $files, $search->getNfoFiles(), $search->getFiles(), $files);
            $walk->finish([], refused: false);
        }
        $changed ??= array_map(RowCast::string(...), array_column($this->rows('SELECT title_path FROM media_titles'), 'title_path'));

        return self::assertSucceeded($this->pass()->run($directories, $files, $changed, [], new NullWorkProgress()));
    }

    private function walks(?NfoStorage $storage = null): NfoWalkFactory
    {
        return new NfoWalkFactory(
            $this->registry(),
            $this->files(),
            $this->join(),
            $this->idChanges(),
            $this->transaction,
            $this->titlePaths(),
            $this->logger,
            new ResultHandler($this->logger),
            $storage ?? new NfoStorage(),
            $this->linkedFileRule(),
        );
    }

    private function pass(): NfoReadPass
    {
        $reader = new class (function (string $path): void {
            $this->opened[] = $path;
        }) extends NfoFileReader {
            /** @param \Closure(string): void $opened */
            public function __construct(private readonly \Closure $opened) {}

            #[\Override]
            protected function open(string $path)
            {
                ($this->opened)($path);

                return parent::open($path);
            }
        };

        return new NfoReadPass(
            $this->walks(),
            $reader,
            $this->files(),
            new NfoValueWriter($this->main, $this->logger, $this->factory),
            $this->join(),
            $this->idChanges(),
            $this->transaction,
            $this->titlePaths(),
            new SystemMonotonicClock(),
            $this->logger,
            new ResultHandler($this->logger),
            new NfoStorage(),
            new FixedInstallationId(),
        );
    }

    private function files(): NfoFileRepository
    {
        return new NfoFileRepository($this->main, $this->logger, $this->factory);
    }

    private function join(): NfoJoin
    {
        return new NfoJoin($this->main, $this->logger, $this->factory, new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory)));
    }

    private function idChanges(): NfoIdChanges
    {
        $providers = self::createStub(MetadataProviderIdChanges::class);
        $providers->method('nfoIdsChanged')->willReturn(Result::success());
        $providers->method('nfoOrdersChanged')->willReturn(Result::success());

        return new NfoIdChanges(
            new NfoTitleIdRepository($this->main, $this->registry(), $this->logger, $this->factory),
            $providers,
            new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory)),
        );
    }

    private function linkedFileRule(): LinkedFileRule
    {
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listPathStrings')->willReturn(Result::successWithArray([$this->music]));

        return new LinkedFileRule($libraries, new ResultHandler($this->logger));
    }

    private function search(): FileSearch
    {
        $policy = self::createStub(ScanExclusionPolicyFactory::class);
        $policy->method('current')->willReturn(ScanExclusionPolicy::none());

        return new FileSearch($this->logger, self::createStub(RunOptions::class), $this->registry(), $policy);
    }

    private function titlePaths(): ScanTitlePathCache
    {
        $config = self::createStub(Config::class);
        $config->method('getMountMap')->willReturn(new MountMap([]));

        return new ScanTitlePathCache(new TitlePathResolver($this->registry(), new MountMapResolver($config, $this->logger)), $this->logger);
    }

    private function registry(): LibraryRegistry
    {
        return FixedLibraryRegistry::of([new Library('lib', 'Lib', '', [new LibraryPath($this->music, 'music', $this->depth, null, false, readNfo: $this->reads)])]);
    }
}
