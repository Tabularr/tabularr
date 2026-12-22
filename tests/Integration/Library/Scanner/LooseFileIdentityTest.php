<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Scanner;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationLock;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Kernel\Definitions;
use App\Library\Identity\LooseSideFileTitles;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\TitleKindFill;
use App\Library\Merge\MetadataMergeService;
use App\Library\Models\ScanStats;
use App\Library\Scanner\LibraryScanner;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanStart;
use App\Library\Watch\WatchEventMapper;
use DI\Container;
use DI\ContainerBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Which title a file kept loose in a path joins, which kind a title takes after its path's type
 * changes, which item a file replaced under its own name keeps, and which episodes a file of
 * several episodes takes. See docs/MEDIA_IDENTITY.md "A side file of a film kept loose", "A
 * title's kind after its path's type changes", "A file replaced under its own name keeps its
 * item", and "A file of several episodes".
 *
 * The scans are the real {@see LibraryScanner} over the application's container and a migrated
 * database, with the reconcile gate alone, so nothing asks a connection or a provider. A path's
 * type is changed by building the container again over the same database with the new type, as a
 * saved Libraries page gives the next scan.
 */
final class LooseFileIdentityTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root = '';
    private string $movies = '';
    private string $other = '';
    private string $shows = '';
    private string $work = '';
    private ?Container $container = null;
    private ?SqliteConnection $db = null;
    private string|false $previousDataDir = false;
    private int $contentSerial = 0;

    /** @var array<string, mixed> Definitions that replace the container's own, for a test that makes a read fail. */
    private array $overrides = [];

    /** @var array<string, string> The type of each path, keyed by its folder name. */
    private array $types = ['Movies' => 'movie', 'Other' => MediaKind::UNKNOWN_PATH_TYPE, 'Shows' => 'series'];

    protected function setUp(): void
    {
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
    }

    protected function tearDown(): void
    {
        $this->closeLibrary();
        putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
        AppDataRoot::resetForTests();
        parent::tearDown();
    }

    /**
     * On a Movie path a subtitle, an NFO file, and a poster beside a film kept loose join the film's
     * title, a film whose name another film's name starts with keeps its own side files, and a side
     * file that pairs with no film makes no title.
     */
    public function testSideFilesOfALooseFilmJoinItsTitle(): void
    {
        $this->openLibrary();
        $this->writeAt($this->movies . '/Alien (1979).mkv');
        $this->writeAt($this->movies . '/Alien (1979).en.srt');
        $this->writeAt($this->movies . '/Alien (1979).en.forced.srt');
        $this->writeAt($this->movies . '/Alien (1979).nfo');
        $this->writeAt($this->movies . '/Alien (1979)-poster.jpg');
        $this->writeAt($this->movies . '/Aliens (1986).mkv');
        $this->writeAt($this->movies . '/Aliens (1986).en.srt');
        $this->writeAt($this->movies . '/Heat.1995.1080p.BluRay.x264-GROUP.mkv');
        $this->writeAt($this->movies . '/Heat.1995.1080p.BluRay.x264-GROUP.en.srt');
        $this->writeAt($this->movies . '/Arrival (2016)/Arrival (2016).mkv');
        $this->writeAt($this->movies . '/Arrival (2016)/poster.jpg');
        $this->writeAt($this->movies . '/notes.txt');
        $this->writeAt($this->movies . '/Gone (2001).en.srt');

        $this->scan();

        self::assertSame([
            'Movies/Alien (1979).mkv',
            'Movies/Aliens (1986).mkv',
            'Movies/Arrival (2016)',
            'Movies/Heat.1995.1080p.BluRay.x264-GROUP.mkv',
        ], $this->titlePaths());
        self::assertSame([
            'Movies/Alien (1979)-poster.jpg'                  => 'Movies/Alien (1979).mkv',
            'Movies/Alien (1979).en.forced.srt'               => 'Movies/Alien (1979).mkv',
            'Movies/Alien (1979).en.srt'                      => 'Movies/Alien (1979).mkv',
            'Movies/Alien (1979).mkv'                         => 'Movies/Alien (1979).mkv',
            'Movies/Alien (1979).nfo'                         => 'Movies/Alien (1979).mkv',
            'Movies/Aliens (1986).en.srt'                     => 'Movies/Aliens (1986).mkv',
            'Movies/Aliens (1986).mkv'                        => 'Movies/Aliens (1986).mkv',
            'Movies/Arrival (2016)/Arrival (2016).mkv'        => 'Movies/Arrival (2016)',
            'Movies/Arrival (2016)/poster.jpg'                => 'Movies/Arrival (2016)',
            'Movies/Gone (2001).en.srt'                       => null,
            'Movies/Heat.1995.1080p.BluRay.x264-GROUP.en.srt' => 'Movies/Heat.1995.1080p.BluRay.x264-GROUP.mkv',
            'Movies/Heat.1995.1080p.BluRay.x264-GROUP.mkv'    => 'Movies/Heat.1995.1080p.BluRay.x264-GROUP.mkv',
            'Movies/notes.txt'                                => null,
        ], $this->fileTitles());
        self::assertSame(5, RowCast::int($this->value("SELECT COUNT(DISTINCT f.media_item_id) FROM media_files f WHERE f.file_path LIKE '%/Alien (1979)%'")), 'Each file has a line of its own.');
        self::assertSame(1, RowCast::int($this->value("SELECT COUNT(DISTINCT COALESCE(i.video_item_id, i.id)) FROM media_files f JOIN media_items i ON i.id = f.media_item_id WHERE f.file_path LIKE '%/Alien (1979)%'")), 'The line of each side file names the film\'s line.');
    }

    /**
     * In a work folder a subtitle beside its video goes on the video's line by its name, as in a
     * library, whether the two are in a folder of their own or kept loose, where the subtitle joins
     * the video's title as a side file of a film kept loose does. A subtitle that pairs with no
     * video keeps a title of its own, as every file a work folder keeps loose does.
     */
    public function testASubtitleInAWorkFolderGoesOnItsVideosLine(): void
    {
        $this->openLibrary();
        $this->writeAt($this->work . '/Clip One.mkv');
        $this->writeAt($this->work . '/Clip One.en.srt');
        $this->writeAt($this->work . '/Lone.en.srt');
        $this->writeAt($this->work . '/Show/Show - S01E01.mkv');
        $this->writeAt($this->work . '/Show/Show - S01E01.en.srt');

        $this->scan([$this->work]);

        self::assertSame(['Work/Clip One.mkv', 'Work/Lone.en.srt', 'Work/Show'], $this->titlePaths());
        self::assertSame($this->itemOf('Work/Clip One.mkv'), $this->videoLineNamedBy('Work/Clip One.en.srt'), 'The loose subtitle is on the line of its video.');
        self::assertSame($this->itemOf('Work/Show/Show - S01E01.mkv'), $this->videoLineNamedBy('Work/Show/Show - S01E01.en.srt'), 'The subtitle in a folder is on the line of its video.');
        self::assertNull($this->videoLineNamedBy('Work/Lone.en.srt'), 'A subtitle with no video names no video.');
    }

    /**
     * A side file kept loose in a work folder goes on the line of the video whose whole name it starts with,
     * the longest such name, and never on a video whose name only begins the same, so of `Clip.mkv` and
     * `Clip Extended.mkv` each subtitle finds its own, and `Clip Ext.en.srt` finds none.
     */
    public function testASideFileInAWorkFolderGoesOnTheLineOfTheVideoWhoseWholeNameItStartsWith(): void
    {
        $this->openLibrary();
        foreach (['Clip.mkv', 'Clip Extended.mkv', 'Clip.en.srt', 'Clip Extended.en.srt', 'Clip Ext.en.srt'] as $name) {
            $this->writeAt($this->work . '/' . $name);
        }

        $this->scan([$this->work]);

        self::assertSame($this->itemOf('Work/Clip.mkv'), $this->videoLineNamedBy('Work/Clip.en.srt'));
        self::assertSame($this->itemOf('Work/Clip Extended.mkv'), $this->videoLineNamedBy('Work/Clip Extended.en.srt'));
        self::assertNull($this->videoLineNamedBy('Work/Clip Ext.en.srt'), 'A subtitle whose name only begins as a video\'s does names no video.');
        self::assertSame(['Work/Clip Ext.en.srt', 'Work/Clip Extended.mkv', 'Work/Clip.mkv'], $this->titlePaths());
    }

    /**
     * On an Other path a side file kept loose joins the title of the video kept loose whose name it
     * starts with, as on a Movie path and in a work folder, so it is on its video's line, while each
     * video keeps a title of its own and a side file that pairs with no video keeps its own title.
     */
    public function testAnOtherPathsLooseSideFileJoinsItsVideo(): void
    {
        $this->openLibrary();
        $this->writeAt($this->other . '/birthday.mp4');
        $this->writeAt($this->other . '/birthday.en.srt');
        $this->writeAt($this->other . '/party.mkv');
        $this->writeAt($this->other . '/party.en.srt');
        $this->writeAt($this->other . '/notes.en.srt');

        $this->scan();

        self::assertSame(['Other/birthday.mp4', 'Other/notes.en.srt', 'Other/party.mkv'], $this->titlePaths());
        self::assertSame($this->itemOf('Other/birthday.mp4'), $this->videoLineNamedBy('Other/birthday.en.srt'), 'The loose subtitle is on the line of its video.');
        self::assertSame($this->itemOf('Other/party.mkv'), $this->videoLineNamedBy('Other/party.en.srt'), 'The loose subtitle is on the line of its video.');
        self::assertNull($this->videoLineNamedBy('Other/notes.en.srt'), 'A subtitle with no video names no video.');
    }

    /**
     * A side file that an earlier scan made a title of its own on an Other path, as every scan did
     * before such a side file joined its video, moves to its video's title at the next scan, and the
     * title it leaves stays, with no file in it, because a scan never deletes a title.
     */
    public function testAnOtherPathsSideFileWithATitleOfItsOwnMovesToItsVideoAtTheNextScan(): void
    {
        $this->openLibrary();
        $this->writeAt($this->other . '/birthday.en.srt');
        $this->scan();
        self::assertSame(['Other/birthday.en.srt'], $this->titlePaths());
        $left = $this->titleIdAt('Other/birthday.en.srt');

        $this->writeAt($this->other . '/birthday.mp4');
        $this->scan();

        self::assertSame([
            'Other/birthday.en.srt' => 'Other/birthday.mp4',
            'Other/birthday.mp4'    => 'Other/birthday.mp4',
        ], $this->fileTitles());
        self::assertSame($this->itemOf('Other/birthday.mp4'), $this->videoLineNamedBy('Other/birthday.en.srt'));
        self::assertSame($left, $this->titleIdAt('Other/birthday.en.srt'), 'The title the subtitle left is kept.');
    }

    /**
     * A side file seen before its film, by its own watcher scan or a plain scan, joins the film's
     * title once the film is there, whichever scan finds the film.
     */
    #[DataProvider('laterScans')]
    public function testASideFileSeenBeforeItsFilmJoinsTheFilmOnceItIsThere(string $laterScan): void
    {
        $this->openLibrary();
        $subtitle = $this->writeAt($this->movies . '/Alien (1979).en.srt');
        $this->watcherEvent($subtitle);
        self::assertSame([], $this->titlePaths());

        $film = $this->writeAt($this->movies . '/Alien (1979).mkv');
        $laterScan === 'watcher' ? $this->watcherEvent($film) : $this->scan();

        self::assertSame(['Movies/Alien (1979).mkv'], $this->titlePaths());
        self::assertSame([
            'Movies/Alien (1979).en.srt' => 'Movies/Alien (1979).mkv',
            'Movies/Alien (1979).mkv'    => 'Movies/Alien (1979).mkv',
        ], $this->fileTitles());
    }

    /** @return iterable<string, array{string}> */
    public static function laterScans(): iterable
    {
        yield 'the film\'s own watcher scan' => ['watcher'];
        yield 'the next plain scan' => ['plain'];
    }

    /**
     * A library whose earlier scans made a title of a side file, as "Alien en" beside "Alien", sees
     * the side file join its film's title at the next scan, which moves the file row and writes no
     * new one. The title the file left stays, with no file, as every title whose files left does.
     */
    public function testATitleAnEarlierScanMadeOfASideFileLeavesItsFileToTheFilm(): void
    {
        $this->openLibrary();
        $this->writeAt($this->movies . '/Alien (1979).mkv');
        $subtitle = $this->writeAt($this->movies . '/Alien (1979).en.srt');
        $this->scan();
        self::assertNotNull($this->db);
        $subtitleRow = RowCast::int($this->value("SELECT id FROM media_files WHERE filename = 'Alien (1979).en.srt'"));
        $now = '2026-12-01 00:00:00';
        $this->db->exec("INSERT INTO media_titles (title, title_normalized, title_path, kind, created_at, updated_at) VALUES ('Alien en', 'alien en', '" . $subtitle . "', 'movie', '{$now}', '{$now}')");
        $oldTitle = RowCast::int($this->db->lastInsertRowID());
        $this->db->exec("INSERT INTO media_items (media_title_id, part_number, kind, created_at, updated_at) VALUES ({$oldTitle}, 1, 'media', '{$now}', '{$now}')");
        $this->db->exec('UPDATE media_files SET media_item_id = ' . RowCast::int($this->db->lastInsertRowID()) . " WHERE id = {$subtitleRow}");

        $stats = $this->scan();

        self::assertSame(1, $stats->getRelinked());
        self::assertSame(1, $stats->getTitlesLeftWithoutFiles(), 'The closing sentence counts the title the file left.');
        self::assertSame('Movies/Alien (1979).mkv', $this->fileTitles()['Movies/Alien (1979).en.srt']);
        self::assertSame($subtitleRow, RowCast::int($this->value("SELECT id FROM media_files WHERE filename = 'Alien (1979).en.srt' AND deleted_at IS NULL")), 'The file keeps its row.');
        self::assertSame(['Movies/Alien (1979).en.srt', 'Movies/Alien (1979).mkv'], $this->titlePaths(), 'The title the file left stays.');
        self::assertSame(0, RowCast::int($this->value("SELECT COUNT(*) FROM media_files f JOIN media_items i ON i.id = f.media_item_id WHERE i.media_title_id = {$oldTitle}")));
    }

    /**
     * A path scanned as Other and then set to Movie or Series gives each of its titles that has no
     * kind the path's kind at the next scan, which enters them in the changed-title ledger, so the
     * matching reads them. A title that has a kind keeps it.
     */
    public function testATitleWithNoKindTakesItsPathsNewType(): void
    {
        $this->openLibrary();
        $this->writeAt($this->other . '/birthday.mp4');
        $this->writeAt($this->other . '/Summer 2019/beach.mp4');
        $this->scan();
        self::assertSame([null, null], $this->kinds());
        self::assertNotNull($this->db);
        $this->db->exec("UPDATE media_titles SET kind = 'series' WHERE title_path LIKE '%/Summer 2019'");

        $this->types['Other'] = 'movie';
        $this->reopenLibrary();
        $this->scan();

        self::assertSame(['series', 'movie'], $this->kinds(), 'Summer 2019 sorts before birthday.mp4.');
        self::assertContains($this->other . '/birthday.mp4', $this->changedTitlePaths());

        $this->scan();
        self::assertNotContains($this->other . '/birthday.mp4', $this->changedTitlePaths(), 'A filled kind is filled once.');
    }

    /**
     * When a path set from Other to Movie gives a title its kind, the film and its earlier version
     * keep the line of versions they had, because a film's line links no episode, as a line under
     * Other links none, and the subtitle written after it takes a line of its own that names the
     * film's line.
     */
    public function testAFilmMadeUnderOtherKeepsItsLineWhenThePathBecomesMovie(): void
    {
        $this->openLibrary();
        $film = $this->writeAt($this->other . '/The Quiet Harbor (2020)/The Quiet Harbor (2020).mkv');
        $this->scan();
        $this->rewrite($film);
        $this->scan();
        $line = $this->itemsByPath()['Other/The Quiet Harbor (2020)/The Quiet Harbor (2020).mkv'];
        self::assertSame('media', $this->value('SELECT kind FROM media_items WHERE id = ' . $line));
        $itemsBefore = RowCast::int($this->value('SELECT COUNT(*) FROM media_items'));

        $this->types['Other'] = 'movie';
        $this->reopenLibrary();
        $this->writeAt($this->other . '/The Quiet Harbor (2020)/The Quiet Harbor (2020).en.srt');
        $this->scan();

        $items = $this->itemsByPath();
        self::assertSame($line, $items['Other/The Quiet Harbor (2020)/The Quiet Harbor (2020).mkv'], 'The film keeps its line.');
        self::assertSame($line, $this->videoLineOf($items['Other/The Quiet Harbor (2020)/The Quiet Harbor (2020).en.srt']), 'The subtitle goes with the film.');
        self::assertSame('companion', $this->value('SELECT kind FROM media_items WHERE id = ' . $items['Other/The Quiet Harbor (2020)/The Quiet Harbor (2020).en.srt']));
        self::assertSame($itemsBefore + 1, RowCast::int($this->value('SELECT COUNT(*) FROM media_items')), 'Only the subtitle\'s line is new.');
        self::assertSame(2, RowCast::int($this->value('SELECT COUNT(*) FROM media_files WHERE media_item_id = ' . $line . " AND file_path LIKE '%.mkv'")), 'Both versions of the film are on one line.');

        $after = $this->itemsByPath();
        $this->scan();
        self::assertSame($after, $this->itemsByPath(), 'The next scan places nothing again.');
    }

    /**
     * When a path set from Other to Series gives a title its kind, each episode file takes its line,
     * with its versions, to its episode, and its subtitle goes with it.
     */
    public function testEpisodesMadeUnderOtherTakeTheirEpisodesWhenThePathBecomesSeries(): void
    {
        $this->openLibrary();
        $this->writeAt($this->other . '/Tide Watch (2021)/Season 01/Tide Watch (2021) - S01E01.mkv');
        $this->writeAt($this->other . '/Tide Watch (2021)/Season 01/Tide Watch (2021) - S01E01.en.srt');
        $this->writeAt($this->other . '/Tide Watch (2021)/Season 01/Tide Watch (2021) - S01E02.mkv');
        $this->scan();
        $before = $this->itemsByPath();
        self::assertSame(0, RowCast::int($this->value('SELECT COUNT(*) FROM media_entries')));

        $this->types['Other'] = 'series';
        $this->reopenLibrary();
        $this->scan();

        self::assertSame(['series'], $this->kinds(), 'A title whose files lie in season folders takes its kind.');
        $items = $this->itemsByPath();
        $one = $items['Other/Tide Watch (2021)/Season 01/Tide Watch (2021) - S01E01.mkv'];
        $two = $items['Other/Tide Watch (2021)/Season 01/Tide Watch (2021) - S01E02.mkv'];
        self::assertSame(['1x1'], $this->episodesOf($one));
        self::assertSame(['1x2'], $this->episodesOf($two));
        self::assertSame($one, $this->videoLineOf($items['Other/Tide Watch (2021)/Season 01/Tide Watch (2021) - S01E01.en.srt']), 'The subtitle goes with its episode\'s video.');
        self::assertSame(['1x1'], $this->episodesOf($items['Other/Tide Watch (2021)/Season 01/Tide Watch (2021) - S01E01.en.srt']));
        foreach ([$before['Other/Tide Watch (2021)/Season 01/Tide Watch (2021) - S01E01.mkv'], $before['Other/Tide Watch (2021)/Season 01/Tide Watch (2021) - S01E02.mkv']] as $old) {
            self::assertSame(1, RowCast::int($this->value('SELECT COUNT(*) FROM media_files WHERE media_item_id = ' . $old)), 'The file keeps the line it was on.');
        }
        self::assertSame(3, RowCast::int($this->value('SELECT COUNT(*) FROM media_files')), 'No file row was written.');
    }

    /**
     * When placing a title's files again fails after the first file has moved, the kind written in
     * the same transaction is undone with the move, so the title is left as it was and the next scan
     * fills the kind and places every file.
     *
     * A trigger refuses to put the second file on its episode, which the relink reaches after it has put
     * the first one on its own.
     */
    public function testARelinkThatFailsHalfwayUndoesTheKindAndTheMoves(): void
    {
        $this->openLibrary();
        $this->writeAt($this->other . '/Tide Watch (2021)/Season 01/Tide Watch (2021) - S01E01.mkv');
        $this->writeAt($this->other . '/Tide Watch (2021)/Season 01/Tide Watch (2021) - S01E02.mkv');
        $this->scan();
        $before = $this->itemsByPath();
        $itemsBefore = $this->rows('SELECT id, kind FROM media_items ORDER BY id');

        $this->types['Other'] = 'series';
        $this->reopenLibrary();
        self::assertNotNull($this->db);
        $this->db->exec(
            "CREATE TRIGGER refuse_second_episode BEFORE INSERT ON media_entry_items
             WHEN EXISTS (SELECT 1 FROM media_entry_items) BEGIN SELECT RAISE(ABORT, 'The move is refused for this test.'); END",
        );
        $fill = $this->container()->get(TitleKindFill::class);
        self::assertInstanceOf(TitleKindFill::class, $fill);
        $filled = $fill->fill([$this->other], '2026-12-02 10:00:00');

        self::assertTrue($filled->isFailure(), 'The refused move fails the fill.');
        self::assertSame([null], $this->kinds(), 'The kind is undone with the moves.');
        self::assertSame($before, $this->itemsByPath(), 'Each file is on the line it was on.');
        self::assertSame($itemsBefore, $this->rows('SELECT id, kind FROM media_items ORDER BY id'), 'The items the relink made are undone.');
        self::assertSame(0, RowCast::int($this->value('SELECT COUNT(*) FROM media_entries')), 'The episodes the relink made are undone.');

        $this->db->exec('DROP TRIGGER refuse_second_episode');
        $this->scan();

        self::assertSame(['series'], $this->kinds(), 'The next scan fills the kind.');
        $items = $this->itemsByPath();
        self::assertSame(['1x1'], $this->episodesOf($items['Other/Tide Watch (2021)/Season 01/Tide Watch (2021) - S01E01.mkv']));
        self::assertSame(['1x2'], $this->episodesOf($items['Other/Tide Watch (2021)/Season 01/Tide Watch (2021) - S01E02.mkv']));
    }

    /** A title on an Other path keeps no kind, and a scan of a path whose type changed to Music fills none. */
    public function testATitleOnAnOtherPathKeepsNoKind(): void
    {
        $this->openLibrary();
        $this->writeAt($this->other . '/birthday.mp4');
        $this->scan();
        $this->scan();

        self::assertSame([null], $this->kinds());
    }

    /**
     * A file on an Other path, and one on a Series path that reads as no episode, replaced under the
     * same name keeps the item of the row it replaces, so its history stays one timeline.
     */
    public function testAFileReplacedUnderItsOwnNameKeepsItsItem(): void
    {
        $this->openLibrary();
        $home = $this->writeAt($this->other . '/Summer 2019/beach.mp4');
        $loose = $this->writeAt($this->other . '/birthday.mp4');
        $extra = $this->writeAt($this->shows . '/Show (2020)/Behind the Scenes.mkv');
        $episode = $this->writeAt($this->shows . '/Show (2020)/Season 01/Show (2020) - S01E01.mkv');
        $this->scan();
        $before = $this->itemsByPath();

        foreach ([$home, $loose, $extra, $episode] as $path) {
            $this->rewrite($path);
        }
        $stats = $this->scan();

        self::assertSame(4, $stats->getChanged());
        self::assertSame($before, $this->itemsByPath());
        self::assertSame(4, RowCast::int($this->value("SELECT COUNT(*) FROM media_files WHERE deleted_reason = 'changed'")));
        self::assertSame(4, RowCast::int($this->value('SELECT COUNT(*) FROM media_items')), 'No item was made.');
    }

    /**
     * A scan whose read of the films beside a side file fails leaves the side file on its film,
     * because a read the database did not answer says nothing about which title the file belongs
     * to. The subtitle and the NFO file keep their rows and their film's item, and the scan after
     * the database answers again changes nothing.
     */
    public function testASideFileWhoseFilmCouldNotBeReadStaysOnItsFilm(): void
    {
        $this->openLibrary();
        $this->writeAt($this->movies . '/Alien (1979).mkv');
        $this->writeAt($this->movies . '/Alien (1979).en.srt');
        $this->writeAt($this->movies . '/Alien (1979).nfo');
        $this->scan();
        $before = $this->rows('SELECT id, file_path, media_item_id FROM media_files WHERE deleted_at IS NULL ORDER BY id');
        self::assertSame(1, RowCast::int($this->value('SELECT COUNT(DISTINCT COALESCE(i.video_item_id, i.id)) FROM media_files f JOIN media_items i ON i.id = f.media_item_id')), 'The side files went with the film.');

        $failing = self::createStub(MediaIdentityRepository::class);
        $failing->method('findTitlePathsNamed')->willReturn(Result::databaseFailure('The database is locked.'));
        $this->overrides = [LooseSideFileTitles::class => \DI\autowire()->constructorParameter('repository', $failing)];
        $this->buildContainer();
        $this->scan();

        self::assertSame($before, $this->rows('SELECT id, file_path, media_item_id FROM media_files WHERE deleted_at IS NULL ORDER BY id'), 'No side file left its film or took a new row.');
        self::assertSame(0, RowCast::int($this->value('SELECT COUNT(*) FROM media_files WHERE deleted_at IS NOT NULL')), 'No row was closed.');

        $this->overrides = [];
        $this->buildContainer();
        $this->scan();

        self::assertSame($before, $this->rows('SELECT id, file_path, media_item_id FROM media_files WHERE deleted_at IS NULL ORDER BY id'));
    }

    /**
     * A film kept loose in parts, `Dune (1984) - cd1.mkv` and `Dune (1984) - cd2.mkv`, is one title
     * whose parts are parts 1 and 2 of it, as a media server stacks it, and its subtitle named
     * without the part joins it, as does the subtitle of the second part. A second scan changes
     * nothing, and a part whose name stacks with no sibling stays a film of its own.
     */
    public function testALooseFilmInPartsIsOneTitleWithItsSubtitles(): void
    {
        $this->openLibrary();
        $this->writeAt($this->movies . '/Dune (1984) - cd1.mkv');
        $this->writeAt($this->movies . '/Dune (1984) - cd2.mkv');
        $this->writeAt($this->movies . '/Dune (1984).en.srt');
        $this->writeAt($this->movies . '/Dune (1984) - cd2.en.srt');
        $this->writeAt($this->movies . '/Harry Potter Part 2 (2011).mkv');

        $this->scan();

        self::assertSame(['Movies/Dune (1984) - cd1.mkv', 'Movies/Harry Potter Part 2 (2011).mkv'], $this->titlePaths());
        self::assertSame([
            'Movies/Dune (1984) - cd1.mkv'          => 'Movies/Dune (1984) - cd1.mkv',
            'Movies/Dune (1984) - cd2.en.srt'       => 'Movies/Dune (1984) - cd1.mkv',
            'Movies/Dune (1984) - cd2.mkv'          => 'Movies/Dune (1984) - cd1.mkv',
            'Movies/Dune (1984).en.srt'             => 'Movies/Dune (1984) - cd1.mkv',
            'Movies/Harry Potter Part 2 (2011).mkv' => 'Movies/Harry Potter Part 2 (2011).mkv',
        ], $this->fileTitles());
        $items = $this->itemsByPath();
        self::assertSame(
            [1, 2, 2],
            [
                $this->partOf($items['Movies/Dune (1984) - cd1.mkv']),
                $this->partOf($items['Movies/Dune (1984) - cd2.mkv']),
                $this->partOf($items['Movies/Dune (1984) - cd2.en.srt']),
            ],
        );

        $before = $this->rows('SELECT id, file_path, media_item_id FROM media_files ORDER BY id');
        $this->scan();
        self::assertSame($before, $this->rows('SELECT id, file_path, media_item_id FROM media_files ORDER BY id'), 'The second scan changes nothing.');
    }

    /**
     * A film kept loose in parts whose first part is not there, `Echo (2005) - cd2.mkv` and `cd3.mkv`,
     * is one title, as a media server stacks it, with its subtitle. When `cd1` arrives later it joins
     * that title, so the film keeps its identity, and no title is left without a file.
     */
    public function testAFilmInPartsWithoutItsFirstPartIsOneTitleAndKeepsItWhenTheFirstPartArrives(): void
    {
        $this->openLibrary();
        $this->writeAt($this->movies . '/Echo (2005) - cd2.mkv');
        $this->writeAt($this->movies . '/Echo (2005) - cd3.mkv');
        $this->writeAt($this->movies . '/Echo (2005) - cd3.en.srt');
        $this->scan();

        self::assertSame(['Movies/Echo (2005) - cd2.mkv'], $this->titlePaths());
        $title = RowCast::int($this->value('SELECT id FROM media_titles'));
        $items = $this->itemsByPath();
        self::assertSame([2, 3, 3], [
            $this->partOf($items['Movies/Echo (2005) - cd2.mkv']),
            $this->partOf($items['Movies/Echo (2005) - cd3.mkv']),
            $this->partOf($items['Movies/Echo (2005) - cd3.en.srt']),
        ]);

        $this->writeAt($this->movies . '/Echo (2005) - cd1.mkv');
        $this->scan();

        self::assertSame(['Movies/Echo (2005) - cd2.mkv'], $this->titlePaths(), 'The first part joins the title the film has.');
        self::assertSame($title, RowCast::int($this->value('SELECT id FROM media_titles')));
        self::assertSame(['Movies/Echo (2005) - cd2.mkv'], array_values(array_unique($this->fileTitles())), 'Every part and the subtitle stay on the one title.');
        self::assertSame(1, $this->partOf($this->itemsByPath()['Movies/Echo (2005) - cd1.mkv']));
    }

    /**
     * A library whose earlier scans made a title of each part of a film missing its first part, as
     * "Echo - cd2" and "Echo - cd3", sees the later part and its subtitle join the lowest part's
     * title at the next scan, and the scan after it changes nothing.
     */
    public function testPartsThatEarlierScansMadeTitlesOfJoinTheLowestPartsTitle(): void
    {
        $this->openLibrary();
        $this->writeAt($this->movies . '/Echo (2005) - cd2.mkv');
        $this->writeAt($this->movies . '/Echo (2005) - cd3.mkv');
        $this->writeAt($this->movies . '/Echo (2005) - cd3.en.srt');
        $this->scan();
        self::assertNotNull($this->db);
        $now = '2026-12-01 00:00:00';
        $this->db->exec("INSERT INTO media_titles (title, title_normalized, title_path, kind, created_at, updated_at) VALUES ('Echo - cd3', 'echo cd3', '" . $this->movies . "/Echo (2005) - cd3.mkv', 'movie', '{$now}', '{$now}')");
        $split = RowCast::int($this->db->lastInsertRowID());
        $this->db->exec("INSERT INTO media_items (media_title_id, part_number, kind, created_at, updated_at) VALUES ({$split}, 1, 'media', '{$now}', '{$now}')");
        $this->db->exec('UPDATE media_files SET media_item_id = ' . RowCast::int($this->db->lastInsertRowID()) . " WHERE filename IN ('Echo (2005) - cd3.mkv', 'Echo (2005) - cd3.en.srt')");

        self::assertSame(2, $this->scan()->getRelinked());

        self::assertSame([
            'Movies/Echo (2005) - cd2.mkv'    => 'Movies/Echo (2005) - cd2.mkv',
            'Movies/Echo (2005) - cd3.en.srt' => 'Movies/Echo (2005) - cd2.mkv',
            'Movies/Echo (2005) - cd3.mkv'    => 'Movies/Echo (2005) - cd2.mkv',
        ], $this->fileTitles());
        self::assertSame(0, $this->scan()->getRelinked(), 'The next scan moves nothing back.');
    }

    /**
     * A loose film's title takes the name its parts share once a second part stacks onto it, so
     * `Dune (1984) - cd1.mkv` and `cd2.mkv` are "Dune", and keeps it when a merge falls back to the
     * name its path gives. A name a source gave the title stays.
     */
    public function testALooseFilmInPartsIsNamedAfterTheNameItsPartsShare(): void
    {
        $this->openLibrary();
        $this->writeAt($this->movies . '/Dune (1984) - cd1.mkv');
        $this->writeAt($this->movies . '/Heat (1995) - pt1.mkv');
        $this->scan();
        self::assertSame(['Dune - cd1', 'Heat - pt1'], $this->titleNames(), 'A lone part keeps the name its file gives.');
        self::assertNotNull($this->db);
        $this->db->exec("UPDATE media_titles SET title = 'Heat Directors Cut' WHERE title = 'Heat - pt1'");
        $dune = RowCast::int($this->value("SELECT id FROM media_titles WHERE title = 'Dune - cd1'"));

        $this->writeAt($this->movies . '/Dune (1984) - cd2.mkv');
        $this->writeAt($this->movies . '/Heat (1995) - pt2.mkv');
        $this->scan();

        self::assertSame(['Dune', 'Heat Directors Cut'], $this->titleNames());
        self::assertSame($dune, RowCast::int($this->value("SELECT id FROM media_titles WHERE title = 'Dune'")), 'The title keeps its identity.');
        self::assertSame('dune', $this->value("SELECT title_normalized FROM media_titles WHERE id = {$dune}"));

        $merge = $this->container()->get(MetadataMergeService::class);
        self::assertInstanceOf(MetadataMergeService::class, $merge);
        self::assertTrue($merge->mergeTitlesAfterSourceRemoval([$dune])->isSuccess());
        self::assertSame('Dune', $this->value("SELECT title FROM media_titles WHERE id = {$dune}"), 'The merge falls back to the name the parts share.');
    }

    /** A subtitle named after the whole film, seen before the parts, joins their title once they are there. */
    public function testASubtitleSeenBeforeTheFilmsPartsJoinsThemOnceTheyAreThere(): void
    {
        $this->openLibrary();
        $this->watcherEvent($this->writeAt($this->movies . '/Dune (1984).en.srt'));
        self::assertSame([], $this->titlePaths());

        $this->writeAt($this->movies . '/Dune (1984) - cd1.mkv');
        $this->writeAt($this->movies . '/Dune (1984) - cd2.mkv');
        $this->watcherEvent($this->movies . '/Dune (1984) - cd1.mkv');

        self::assertSame('Movies/Dune (1984) - cd1.mkv', $this->fileTitles()['Movies/Dune (1984).en.srt']);
    }

    /**
     * A library whose earlier scans made a second title of a loose film's second part, as "Dune -
     * cd2" beside "Dune", sees the part and its subtitle join the film's title at the next scan, with
     * their rows kept, and the title the part left stays with no file.
     */
    public function testASecondPartThatAnEarlierScanMadeATitleOfJoinsItsFilm(): void
    {
        $this->openLibrary();
        $this->writeAt($this->movies . '/Dune (1984) - cd1.mkv');
        $this->writeAt($this->movies . '/Dune (1984) - cd2.mkv');
        $this->scan();
        self::assertNotNull($this->db);
        $partRow = RowCast::int($this->value("SELECT id FROM media_files WHERE filename = 'Dune (1984) - cd2.mkv'"));
        $now = '2026-12-01 00:00:00';
        $this->db->exec("INSERT INTO media_titles (title, title_normalized, title_path, kind, created_at, updated_at) VALUES ('Dune - cd2', 'dune cd2', '" . $this->movies . "/Dune (1984) - cd2.mkv', 'movie', '{$now}', '{$now}')");
        $oldTitle = RowCast::int($this->db->lastInsertRowID());
        $this->db->exec("INSERT INTO media_items (media_title_id, part_number, kind, created_at, updated_at) VALUES ({$oldTitle}, 1, 'media', '{$now}', '{$now}')");
        $this->db->exec('UPDATE media_files SET media_item_id = ' . RowCast::int($this->db->lastInsertRowID()) . " WHERE id = {$partRow}");

        $stats = $this->scan();

        self::assertSame(1, $stats->getRelinked());
        self::assertSame('Movies/Dune (1984) - cd1.mkv', $this->fileTitles()['Movies/Dune (1984) - cd2.mkv']);
        self::assertSame(2, $this->partOf($this->itemsByPath()['Movies/Dune (1984) - cd2.mkv']));
        self::assertSame(['Movies/Dune (1984) - cd1.mkv', 'Movies/Dune (1984) - cd2.mkv'], $this->titlePaths(), 'The title the part left stays.');
    }

    /** Two files of one folder on an Other path, each with its own item, never trade items when both change. */
    public function testTwoReplacedFilesKeepTheirOwnItems(): void
    {
        $this->openLibrary();
        $one = $this->writeAt($this->other . '/Summer 2019/beach.mp4');
        $two = $this->writeAt($this->other . '/Summer 2019/pier.mp4');
        $this->scan();
        $before = $this->itemsByPath();
        self::assertCount(2, array_unique($before));

        $this->rewrite($two);
        $this->rewrite($one);
        $this->scan();

        self::assertSame($before, $this->itemsByPath());
    }

    private function openLibrary(): void
    {
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('loose-file-identity'));
        $this->movies = $this->root . '/Movies';
        $this->other = $this->root . '/Other';
        $this->shows = $this->root . '/Shows';
        mkdir($this->movies);
        mkdir($this->other);
        mkdir($this->shows);
        $this->work = $this->root . '/Work';
        mkdir($this->work);
        mkdir($this->root . '/trash');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
        file_put_contents($this->root . '/config.json', json_encode([
            'schema_version' => 4,
            'global_config'  => ['db_dir' => $this->root, 'trash_dir' => $this->root . '/trash', 'library_cache_size_mb' => 0],
            'libraries'      => [],
            'connections'    => [],
        ], JSON_THROW_ON_ERROR) . "\n");
        $this->db = new SqliteConnection($this->root . '/tabularr.db');
        (new SqliteConnectionFactory())->configure($this->db, self::createStub(LoggerInterface::class));
        $logger = new SpyLogger();
        $main = $this->mainDatabase();
        $runtime = new RuntimeDatabase($logger, $this->root);
        (new SchemaMigrator(
            new SystemMonotonicClock(),
            $main,
            $logger,
            $runtime,
            new CacheSchema($logger),
            new MigrationState($this->root . '/migration.json'),
            new MigrationLock($this->root . '/migration.lock'),
        ))->migrate();
        $this->db->exec("INSERT INTO libraries (id, config_key, name) VALUES (1, 'library', 'Library')");
        foreach ($this->types as $folder => $type) {
            $this->db->exec("INSERT INTO library_paths (library_id, path, media_type, title_depth) VALUES (1, '" . $this->root . '/' . $folder . "', '" . $type . "', 1)");
        }
        $this->db->exec("INSERT INTO libraries (id, config_key, name, kind) VALUES (2, 'work', 'Work', '" . LibraryKind::WorkFolder->value . "')");
        $this->db->exec("INSERT INTO library_paths (library_id, path, media_type, title_depth) VALUES (2, '" . $this->work . "', '" . MediaKind::UNKNOWN_PATH_TYPE . "', 1)");
        $this->buildContainer();
    }

    /** Builds the container again over the same database with the paths' types now, as a saved Libraries page does. */
    private function reopenLibrary(): void
    {
        self::assertNotNull($this->db);
        foreach ($this->types as $folder => $type) {
            $this->db->exec("UPDATE library_paths SET media_type = '" . $type . "' WHERE path = '" . $this->root . '/' . $folder . "'");
        }
        $this->buildContainer();
    }

    private function buildContainer(): void
    {
        $logger = new SpyLogger();
        $paths = [];
        foreach ($this->types as $folder => $type) {
            $paths[] = new LibraryPath($this->root . '/' . $folder, $type, 1, null, false);
        }
        $builder = new ContainerBuilder();
        $builder->addDefinitions(array_merge(
            Definitions\BackupDefinitions::definitions(),
            Definitions\ConnectionsDefinitions::definitions(),
            Definitions\CoreDefinitions::definitions(),
            Definitions\MediaInfoDefinitions::definitions(),
            Definitions\LibraryDefinitions::definitions(),
            Definitions\MediaServerDefinitions::definitions(),
            Definitions\MetadataProviderDefinitions::definitions(),
            Definitions\MediaProcessingDefinitions::definitions(),
            Definitions\RealtimeDefinitions::definitions(),
            Definitions\TasksDefinitions::definitions(),
            Definitions\UpdatesDefinitions::definitions(),
            Definitions\WebDefinitions::definitions(),
            Definitions\MediaManagerDefinitions::definitions(),
        ));
        $builder->addDefinitions([
            MainDatabase::class        => $this->mainDatabase(),
            Config::class              => new Config([], $this->root . '/config.json'),
            LoggerInterface::class     => $logger,
            RuntimeDatabase::class     => new RuntimeDatabase($logger, $this->root),
            CacheSchema::class         => new CacheSchema($logger),
            LibraryRegistry::class     => FixedLibraryRegistry::of([
                new Library('library', 'Library', '', $paths),
                new Library('work', 'Work', '', [new LibraryPath($this->work, MediaKind::UNKNOWN_PATH_TYPE, 1, null, false)], LibraryKind::WorkFolder),
            ]),
            ConnectionRegistry::class  => StubConnectionRegistry::empty(),
        ]);
        $builder->addDefinitions($this->overrides);
        $this->container = $builder->build();
    }

    private function mainDatabase(): MainDatabase
    {
        self::assertNotNull($this->db);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn($this->root . '/tabularr.db');

        return $main;
    }

    private function closeLibrary(): void
    {
        $this->container = null;
        if ($this->db !== null) {
            $this->db->close();
            $this->db = null;
        }
        gc_collect_cycles();
    }

    private function container(): Container
    {
        self::assertNotNull($this->container);

        return $this->container;
    }

    /**
     * A plain scan of every library, or of the given folders and files.
     *
     * @param list<string> $directories
     * @param list<string> $files
     */
    private function scan(array $directories = [], array $files = []): ScanStats
    {
        $config = $this->container()->get(Config::class);
        self::assertInstanceOf(Config::class, $config);
        $config->runOptions()->beginRun([
            'directories' => $directories,
            'files'       => $files,
            'run_all'     => $directories === [] && $files === [],
        ]);
        $scanner = $this->container()->get(LibraryScanner::class);
        self::assertInstanceOf(LibraryScanner::class, $scanner);
        $result = $scanner->scan(new ScanGates(reconcileFiles: true), ScanStart::Person);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $stats = $result->getValue();
        self::assertInstanceOf(ScanStats::class, $stats);

        return $stats;
    }

    /** @return list<string> The title paths the last scan entered in its changed-title ledger. */
    private function changedTitlePaths(): array
    {
        $scanner = $this->container()->get(LibraryScanner::class);
        self::assertInstanceOf(LibraryScanner::class, $scanner);

        return $scanner->changedTitlePaths();
    }

    /** The scan the watcher queues for a changed path: its title folder, or the file at title depth. */
    private function watcherEvent(string $path): void
    {
        $roots = [];
        foreach (array_keys($this->types) as $folder) {
            $roots[] = ['path' => $this->root . '/' . $folder, 'title_depth' => 1];
        }
        $target = WatchEventMapper::mapToScanFolder($path, $roots);
        self::assertNotNull($target);
        is_dir($target) ? $this->scan([$target]) : $this->scan([], [$target]);
    }

    private function writeAt(string $path): string
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $path . '#' . (++$this->contentSerial) . str_repeat('.', 64));

        return $path;
    }

    private function rewrite(string $path): void
    {
        file_put_contents($path, $path . '#' . (++$this->contentSerial) . str_repeat('!', 96));
        // Another time in the past, longer ago than the file-use check's hot window, so the scan reads
        // the file as changed and finished. A time ahead of the clock would count as a copy arriving.
        touch($path, time() - 3600 + $this->contentSerial);
        clearstatcache(true, $path);
    }

    /** @return list<string> Every title path, below the data root. */
    private function titlePaths(): array
    {
        $paths = [];
        foreach ($this->rows('SELECT title_path FROM media_titles ORDER BY title_path') as $row) {
            $paths[] = $this->relative(RowCast::string($row['title_path']));
        }

        return $paths;
    }

    /** The ID of the title at the path `$relative` names, or null where none is. */
    private function titleIdAt(string $relative): ?int
    {
        foreach ($this->rows('SELECT id, title_path FROM media_titles') as $row) {
            if ($this->relative(RowCast::string($row['title_path'])) === $relative) {
                return RowCast::int($row['id']);
            }
        }

        return null;
    }

    /** @return list<string|null> The kind of each title, in the order of its path. */
    private function kinds(): array
    {
        return array_map(static fn(array $row): ?string => RowCast::nullableString($row['kind']), $this->rows('SELECT kind FROM media_titles ORDER BY title_path'));
    }

    /** @return array<string, int> Each live file's item, keyed by its path below the data root. */
    private function itemsByPath(): array
    {
        $items = [];
        foreach ($this->rows('SELECT file_path, media_item_id FROM media_files WHERE deleted_at IS NULL ORDER BY file_path') as $row) {
            $items[$this->relative(RowCast::string($row['file_path']))] = RowCast::int($row['media_item_id']);
        }

        return $items;
    }

    /** @return list<string> The episodes item `$itemId` holds, as season x episode. */
    private function episodesOf(int $itemId): array
    {
        return array_map(
            static fn(array $row): string => RowCast::int($row['season']) . 'x' . RowCast::int($row['episode']),
            $this->rows('SELECT v.number AS season, e.number AS episode FROM media_entry_items ei
                         JOIN media_entries e ON e.id = ei.media_entry_id JOIN media_volumes v ON v.id = e.media_volume_id
                         WHERE ei.media_item_id = ' . $itemId . ' ORDER BY v.number, e.number'),
        );
    }

    /** @return list<string> Every title's name, in the order of its path. */
    private function titleNames(): array
    {
        return array_map(static fn(array $row): string => RowCast::string($row['title']), $this->rows('SELECT title FROM media_titles ORDER BY title_path'));
    }

    /** The line of the video that line `$lineId` goes with, which is the line itself for a video. */
    private function videoLineOf(int $lineId): int
    {
        return RowCast::int($this->value('SELECT COALESCE(video_item_id, id) FROM media_items WHERE id = ' . $lineId));
    }

    /** The part number of item `$itemId`. */
    private function partOf(int $itemId): int
    {
        return RowCast::int($this->value('SELECT part_number FROM media_items WHERE id = ' . $itemId));
    }

    /** @return array<string, string|null> Each live file's title path, below the data root. */
    private function fileTitles(): array
    {
        $titles = [];
        foreach ($this->rows(
            'SELECT f.file_path, t.title_path FROM media_files f
             LEFT JOIN media_items i ON i.id = f.media_item_id
             LEFT JOIN media_titles t ON t.id = i.media_title_id
             WHERE f.deleted_at IS NULL ORDER BY f.file_path',
        ) as $row) {
            $title = RowCast::nullableString($row['title_path']);
            $titles[$this->relative(RowCast::string($row['file_path']))] = $title === null ? null : $this->relative($title);
        }

        return $titles;
    }

    private function itemOf(string $relative): int
    {
        return $this->itemsByPath()[$relative] ?? 0;
    }

    /** The video line that the line of the file at `$relative` names, or null where it names none. */
    private function videoLineNamedBy(string $relative): ?int
    {
        self::assertNotNull($this->db);
        $statement = $this->db->prepare('SELECT i.video_item_id FROM media_files f JOIN media_items i ON i.id = f.media_item_id WHERE f.deleted_at IS NULL AND f.file_path = :path');
        self::assertNotFalse($statement);
        $statement->bindValue(':path', $this->root . '/' . $relative, SQLITE3_TEXT);
        $rows = $statement->execute();
        self::assertNotFalse($rows);
        $row = $rows->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row, 'The file ' . $relative . ' is listed.');

        return RowCast::nullableInt($row['video_item_id']);
    }

    private function relative(string $path): string
    {
        return substr($path, strlen($this->root) + 1);
    }

    private function value(string $sql): mixed
    {
        self::assertNotNull($this->db);

        return $this->db->querySingle($sql);
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        self::assertNotNull($this->db);
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }
        $result->finalize();

        return $rows;
    }
}
