<?php

declare(strict_types=1);

namespace Tests\Integration\Nfo;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Model\MountMap;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Core\Files\FileTypeService;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Progress\NullWorkProgress;
use App\Core\Utils\DbClock;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Access\LinkedFileRule;
use App\Library\Exclusions\ScanExclusionPolicy;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\LiveFileSnapshotRepository;
use App\Library\Libraries\LibraryRepository;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\FileSearch;
use App\Library\Scanner\ScanSlicePlanner;
use App\Library\Scanner\ScanTitlePathCache;
use App\Library\ValueObjects\ScanScope;
use App\MetadataProvider\MetadataProviderIdChanges;
use App\Nfo\Reading\NfoFileReader;
use App\Nfo\Scan\NfoForcedRead;
use App\Nfo\Scan\NfoReadPass;
use App\Nfo\Scan\NfoStorage;
use App\Nfo\Scan\NfoWalk;
use App\Nfo\Scan\NfoWalkFactory;
use App\Nfo\Storage\NfoFileRepository;
use App\Nfo\Storage\NfoIdChanges;
use App\Nfo\Storage\NfoJoin;
use App\Nfo\Storage\NfoTitleIdRepository;
use App\Nfo\Storage\NfoValueWriter;
use App\Nfo\Writing\NfoMark;
use App\Nfo\Writing\NfoXml;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\FixedInstallationId;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MainDatabaseWrites;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * What scans read of NFO files: a new one at once, a changed one again, and one that stayed the
 * same never. The walk, the reader, the repositories, and the schema are real, and the media rows
 * are the ones a scan's reconcile leaves.
 */
final class NfoScanTest extends LibraryMutationDatabaseTest
{
    use CreatesTemporaryDirectories;

    private string $movies;
    private string $series;
    private bool $readsMovies = true;
    private bool $readsSeries = true;
    private ScanExclusionPolicy $exclusions;
    private MonotonicClock $clock;
    private NfoStorage $storage;
    private int $rootReads = 0;
    private bool $rootsFail = false;

    /** @var list<list<int>> the series owed a fetch because their file names another order */
    private array $ordersOwed = [];

    /** Whether owing the fetches of changed ids fails, as it does for a process that ends before it. */
    private bool $owesFail = false;

    /** @var list<string> the files opened since a test last emptied this list */
    private array $opened = [];

    /** @var list<list<int>> the titles owed a provider fetch, one list per write */
    private array $owed = [];

    /** @var array<int, array<string, list<string>>> the ids the last write told the providers of, by title */
    private array $named = [];

    /** @var (\Closure(): void)|null runs before a file is opened */
    private ?\Closure $onOpen = null;

    protected function setUp(): void
    {
        parent::setUp();
        $root = PathNormalizer::normalize($this->createTemporaryDirectory('nfo-scan'));
        $this->movies = $root . '/Movies';
        $this->series = $root . '/Series';
        mkdir($this->movies);
        mkdir($this->series);
        $this->exclusions = ScanExclusionPolicy::none();
        $this->clock = new SystemMonotonicClock();
        $this->storage = new NfoStorage();
    }

    public function testAFirstScanReadsWhatItFindsAndJoinsIt(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $this->write($this->movies . '/Alien (1979)/movie.nfo', '<movie><title>Wrong</title></movie>');
        $this->write($this->movies . '/Alien (1979)/Alien (1979).nfo', '<movie><title>Alien</title><plot>In space.</plot><tmdbid>348</tmdbid>'
            . '<genre>Horror</genre><studio>Fox</studio><runtime>117</runtime><director>Ridley Scott</director><mood>dark</mood></movie>');
        $this->episode('Firefly', 'Season 01', 'Firefly S01E05E06.mkv', 1, [5, 6]);
        $this->write($this->series . '/Firefly/tvshow.nfo', '<tvshow><title>Firefly</title><namedseason number="1">The First</namedseason></tvshow>');
        $this->write($this->series . '/Firefly/Season 01/season.nfo', '<season><seasonnumber>1</seasonnumber><plot>All of it.</plot></season>');
        $this->write($this->series . '/Firefly/Season 01/Firefly S01E05E06.nfo', '<episodedetails><title>Six</title><season>1</season><episode>6</episode></episodedetails>'
            . '<episodedetails><title>Five</title><season>1</season><episode>5</episode><plot>In space.</plot></episodedetails>');

        self::assertSame(5, $this->scan());

        self::assertSame(
            [
                ['title' => 'Alien', 'is_winner' => 1, 'title_path' => 'Movies/Alien (1979)'],
                ['title' => 'Wrong', 'is_winner' => 0, 'title_path' => 'Movies/Alien (1979)'],
                ['title' => 'Firefly', 'is_winner' => 1, 'title_path' => 'Series/Firefly'],
            ],
            $this->titles(),
        );
        self::assertSame(
            [['duration' => 7020.0, 'studio' => 'Fox', 'genres_json' => '["Horror"]', 'tmdb_id' => 348, 'people_json' => '{"director":[{"name":"Ridley Scott"}]}']],
            $this->rows("SELECT duration, studio, genres_json, tmdb_id, people_json FROM nfo_titles WHERE title = 'Alien'"),
        );
        self::assertSame(
            [
                ['title' => 'Five', 'position' => 2, 'number' => 5, 'numbers_fit' => 1],
                ['title' => 'Six', 'position' => 1, 'number' => 6, 'numbers_fit' => 1],
            ],
            $this->rows('SELECT n.title, n.position, e.number, n.numbers_fit FROM nfo_entries n JOIN media_entries e ON e.id = n.media_entry_id ORDER BY e.number'),
        );
        self::assertSame(
            [['volume_number' => 1, 'title' => null, 'plot' => 'All of it.'], ['volume_number' => 1, 'title' => 'The First', 'plot' => null]],
            $this->rows('SELECT v.volume_number, v.title, (SELECT value FROM shared_strings WHERE id = v.summary_id) AS plot FROM nfo_volumes v ORDER BY v.title IS NOT NULL'),
        );
        self::assertSame(
            [['plots' => 1]],
            $this->rows("SELECT COUNT(DISTINCT summary_id) AS plots FROM (SELECT summary_id FROM nfo_titles UNION ALL SELECT summary_id FROM nfo_entries) WHERE summary_id IN (SELECT id FROM shared_strings WHERE value = 'In space.')"),
            'A plot two files share is stored once.',
        );
        self::assertSame([['skipped_tags_json' => '{"mood":1}']], $this->rows("SELECT skipped_tags_json FROM nfo_files WHERE skipped_tags_json IS NOT NULL"));
    }

    /** The file says itself that Tabularr wrote it, so a database that lost its record finds it again. */
    public function testAFileWithTabularrsMarkSpeaksForNothingWhateverIsRecorded(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $bytes = NfoMark::marked(NfoXml::DECLARATION, "<movie>\n  <title>Alien</title>\n</movie>\n", FixedInstallationId::ID);
        $path = $this->write($this->movies . '/Alien (1979)/Alien (1979).nfo', $bytes);
        self::assertSame(1, $this->scan());

        self::assertSame([['status_json' => '["written"]', 'mine' => 1]], $this->rows('SELECT status_json, written_hash = content_hash AS mine FROM nfo_files'));
        self::assertSame([0], array_column($this->rows('SELECT is_winner FROM nfo_titles'), 'is_winner'));

        $this->write($path, str_replace('Alien', 'Aliens', $bytes));
        $this->scan(changed: []);
        self::assertSame([['status_json' => '["read"]']], $this->rows('SELECT status_json FROM nfo_files'));
        self::assertSame([1], array_column($this->rows('SELECT is_winner FROM nfo_titles'), 'is_winner'), 'It is somebody else\'s now.');

        $title = $this->rows('SELECT media_title_id FROM nfo_files')[0]['media_title_id'];
        $this->write($path, $bytes);
        $this->scan(changed: []);
        unlink($path);
        $this->scan(changed: []);
        self::assertSame([['media_title_id' => $title, 'gone' => 1]], $this->rows('SELECT media_title_id, deleted_at IS NOT NULL AS gone FROM nfo_files'), 'A media server keeps what it read of a file that is gone.');
    }

    /** A reinstall on the same server has a new name, and the files the earlier installation of its home wrote are its own. */
    public function testAFileAnEarlierInstallationOfThisHomeWroteSpeaksForNothing(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $this->movie('Brazil (1985)', 'Brazil (1985).mkv');
        $this->write($this->movies . '/Alien (1979)/Alien (1979).nfo', NfoMark::marked(NfoXml::DECLARATION, "<movie>\n  <title>Alien</title>\n</movie>\n", FixedInstallationId::OTHER, FixedInstallationId::PLACE));
        $this->write($this->movies . '/Brazil (1985)/Brazil (1985).nfo', NfoMark::marked(NfoXml::DECLARATION, "<movie>\n  <title>Brazil</title>\n</movie>\n", FixedInstallationId::ID, FixedInstallationId::OTHER_PLACE));
        self::assertSame(2, $this->scan());

        self::assertSame(
            [['status_json' => '["written"]', 'is_winner' => 0], ['status_json' => '["read"]', 'is_winner' => 1]],
            $this->rows('SELECT f.status_json, t.is_winner FROM nfo_files f JOIN nfo_titles t ON t.nfo_file_id = f.id ORDER BY f.file_path'),
            'Brazil\'s file has this name from another home, as a copied database writes it.',
        );
    }

    /** A server and a desktop on one share each read the other's files as any other app's. */
    public function testAFileAnotherInstallationWroteSpeaksLikeAnyOther(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $this->movie('Brazil (1985)', 'Brazil (1985).mkv');
        $this->write($this->movies . '/Alien (1979)/Alien (1979).nfo', NfoMark::marked(NfoXml::DECLARATION, "<movie>\n  <title>Alien</title>\n</movie>\n", FixedInstallationId::OTHER));
        $this->write($this->movies . '/Brazil (1985)/Brazil (1985).nfo', NfoMark::marked(NfoXml::DECLARATION, "<movie>\n  <title>Brazil</title>\n</movie>\n", FixedInstallationId::OTHER));
        self::assertSame(2, $this->scan());

        self::assertSame([['status_json' => '["read"]', 'is_winner' => 1], ['status_json' => '["read"]', 'is_winner' => 1]], $this->rows('SELECT f.status_json, t.is_winner FROM nfo_files f JOIN nfo_titles t ON t.nfo_file_id = f.id ORDER BY f.id'));

        $this->readsMovies = $this->readsSeries = false;
        $this->opened = [];
        $this->movie('Clue (1985)', 'Clue (1985).mkv');
        $clue = $this->write($this->movies . '/Clue (1985)/Clue (1985).nfo', NfoMark::marked(NfoXml::DECLARATION, "<movie>\n  <title>Clue</title>\n</movie>\n", FixedInstallationId::OTHER));
        self::assertSame(0, $this->scan(changed: []), 'Where no NFO file is read, theirs is not either.');
        self::assertNotContains($clue, $this->opened);
    }

    /**
     * The tags Fill Missing Tags added follow the file's bytes to the name a rename gives it, and a tag
     * somebody edits is theirs from the scan that reads it.
     */
    public function testFilledTagsFollowTheFileAndAnEditedOneIsTheirs(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $bytes = "<movie>\n  <title>Alien</title>\n  <studio>Fox</studio>\n  <tagline>In space.</tagline>\n</movie>\n";
        $old = $this->write($this->movies . '/Alien (1979)/Alien (1979).nfo', $bytes);
        $this->scan();
        $filled = '{"":{"studio":{"source":"radarr","text":"  <studio>Fox</studio>\n"},"tagline":{"source":"themoviedb","text":"  <tagline>In space.</tagline>\n"},"year":{"source":"radarr","text":""}}}';
        $this->exec("UPDATE nfo_files SET filled_json = '" . $filled . "'");

        $new = $this->movies . '/Alien (1979)/movie.nfo';
        rename($old, $new);
        $this->scan(changed: []);
        self::assertSame(
            [['file_path' => $new, 'gone' => 0, 'filled_json' => $filled], ['file_path' => $old, 'gone' => 1, 'filled_json' => $filled]],
            $this->rows('SELECT file_path, deleted_at IS NOT NULL AS gone, filled_json FROM nfo_files ORDER BY deleted_at IS NOT NULL'),
            'A rename of the file keeps what was filled into it.',
        );

        $this->write($new, str_replace('Fox', 'My Own Studio', $bytes));
        $this->scan(changed: []);
        self::assertSame(
            '{"":{"tagline":{"source":"themoviedb","text":"  <tagline>In space.</tagline>\n"},"year":{"source":"radarr","text":""}}}',
            $this->rows("SELECT filled_json FROM nfo_files WHERE deleted_at IS NULL")[0]['filled_json'],
            'The edited studio is theirs, the other tag and the one taken out stay.',
        );

        $this->write($new, "<movie>\n  <title>Alien</title>\n  <year>1979</year>\n</movie>\n");
        $this->scan(changed: []);
        self::assertNull($this->rows("SELECT filled_json FROM nfo_files WHERE deleted_at IS NULL")[0]['filled_json'], 'Nothing filled is left.');
    }

    /** A filled file that is gone keeps the hash of its bytes, and is read whole again once it is back. */
    public function testAFilledFileThatComesBackIsReadAgain(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $bytes = "<movie>\n  <title>Alien</title>\n  <studio>Fox</studio>\n</movie>\n";
        $path = $this->write($this->movies . '/Alien (1979)/Alien (1979).nfo', $bytes);
        $this->scan();
        $this->exec('UPDATE nfo_files SET filled_json = \'{"":{"studio":{"source":"radarr","text":"  <studio>Fox</studio>\n"}}}\'');

        unlink($path);
        $this->scan(changed: []);
        self::assertSame([['gone' => 1, 'kept' => 1, 'titled' => 1]], $this->rows('SELECT deleted_at IS NOT NULL AS gone, content_hash IS NOT NULL AS kept, media_title_id IS NOT NULL AS titled FROM nfo_files'));
        self::assertSame([], $this->rows('SELECT title FROM nfo_titles'));

        $this->write($path, $bytes);
        $this->scan(changed: []);
        self::assertSame([['title' => 'Alien']], $this->rows('SELECT title FROM nfo_titles'), 'What it says is read again.');
    }

    /** What a file Tabularr wrote gives goes with it, so a scan notes it where no NFO file is read, and opens no other there. */
    public function testAFolderThatReadsNoneStillNotesTheFilesTabularrWrote(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $this->file($this->movies . '/Alien (1979)/Alien (1979) - 4K.mkv', $this->titleId('Alien (1979)'));
        file_put_contents($this->movies . '/Alien (1979)/Alien (1979) - 4K.mkv', 'video');
        $this->movie('Brazil (1985)', 'Brazil (1985).mkv');
        $bytes = NfoMark::marked(NfoXml::DECLARATION, "<movie>\n  <title>Alien</title>\n  <tagline>In space.</tagline>\n</movie>\n", FixedInstallationId::ID);
        $path = $this->write($this->movies . '/Alien (1979)/Alien (1979).nfo', $bytes);
        $theirs = $this->write($this->movies . '/Brazil (1985)/Brazil (1985).nfo', '<movie><title>Brazil</title></movie>');
        self::assertSame(2, $this->scan());
        $this->exec("UPDATE nfo_files SET written_sources_json = '{\"\":{\"tagline\":\"plex\"}}', pinned_id = 'tmdb:348' WHERE written_hash IS NOT NULL");
        $this->exec('DELETE FROM owed_title_merges');
        $this->readsMovies = $this->readsSeries = false;
        $this->opened = [];
        $held = fn(): array => $this->rows('SELECT t.tagline FROM nfo_titles t JOIN nfo_files f ON f.id = t.nfo_file_id WHERE f.written_hash = f.content_hash');

        self::assertSame(0, $this->scan(changed: []));
        self::assertSame([['tagline' => 'In space.']], $held());

        $this->write($path, str_replace('space', 'spaces', $bytes));
        self::assertSame(1, $this->scan(changed: []));
        self::assertSame([], $held());
        self::assertSame([], $this->rows('SELECT 1 FROM nfo_titles WHERE media_title_id = ' . $this->titleId('Alien (1979)')), 'What somebody made of it is not read.');
        self::assertSame(['Alien (1979)' => 1], $this->mergesOwed());
        self::assertSame(0, $this->scan(changed: []));
        $this->readsMovies = true;
        self::assertSame(1, $this->scan(changed: []), 'It is once files are.');
        self::assertSame([['tagline' => 'In spaces.']], $this->rows('SELECT tagline FROM nfo_titles WHERE is_winner = 1 AND media_title_id = ' . $this->titleId('Alien (1979)')));
        $this->readsMovies = false;

        $this->exec('DELETE FROM owed_title_merges');
        $this->write($path, $bytes);
        self::assertSame(1, $this->scan(changed: []));
        self::assertSame([['tagline' => 'In space.']], $held());

        // It came along with its video, under another name.
        $moved = substr($path, 0, -4) . ' - 4K.nfo';
        rename($path, $moved);
        self::assertSame(1, $this->scan(changed: []));
        self::assertSame([['file_path' => $moved, 'pinned_id' => 'tmdb:348', 'source' => 'plex']], $this->rows("SELECT file_path, pinned_id, written_sources_json ->> '$.\"\".tagline' AS source FROM nfo_files WHERE deleted_at IS NULL AND written_hash IS NOT NULL"));
        self::assertSame([['tagline' => 'In space.']], $held());

        unlink($moved);
        $this->exec('DELETE FROM owed_title_merges');
        self::assertSame(0, $this->scan(changed: []));
        self::assertSame([], $held());
        self::assertSame(['Alien (1979)' => 1], $this->mergesOwed());
        self::assertNotContains($theirs, $this->opened);
    }

    /** An edited episode file is still the file of its episode, so what a media server reads of it counts. */
    public function testAnEditedEpisodeFileIsOfItsEpisodeWhereNoneAreRead(): void
    {
        $this->episode('Firefly (2002)', 'Season 01', 'Firefly S01E01.mkv', 1, [1]);
        $bytes = NfoMark::marked(NfoXml::DECLARATION, "<episodedetails>\n  <title>Serenity</title>\n  <season>1</season>\n  <episode>1</episode>\n</episodedetails>\n", FixedInstallationId::ID);
        $path = $this->write($this->series . '/Firefly (2002)/Season 01/Firefly S01E01.nfo', $bytes);
        $this->scan();
        $this->readsMovies = $this->readsSeries = false;

        $this->write($path, str_replace('Serenity', 'Mine', $bytes));
        self::assertSame(1, $this->scan(changed: []));
        self::assertSame([['title' => null, 'joined' => 1]], $this->rows('SELECT title, media_entry_id IS NOT NULL AS joined FROM nfo_entries'));
    }

    public function testAScanThatFindsNothingNewOpensNoFileAndWritesNothing(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $this->write($this->movies . '/Alien (1979)/Alien (1979).nfo', '<movie><title>Alien</title></movie>');
        $this->scan();
        $before = $this->rows('SELECT * FROM nfo_files');
        $this->opened = [];
        $changes = $this->db->querySingle('SELECT total_changes()');

        self::assertSame(0, $this->scan(changed: []));

        self::assertSame([], $this->opened);
        self::assertSame($before, $this->rows('SELECT * FROM nfo_files'));
        self::assertSame($changes, $this->db->querySingle('SELECT total_changes()'));
    }

    public function testOnlyTheChangedFileIsReadAgain(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $this->movie('Brazil (1985)', 'Brazil (1985).mkv');
        $alien = $this->write($this->movies . '/Alien (1979)/Alien (1979).nfo', '<movie><title>Alien</title></movie>');
        $this->write($this->movies . '/Brazil (1985)/Brazil (1985).nfo', '<movie><title>Brazil</title></movie>');
        $this->scan();
        $this->opened = [];

        $this->write($alien, '<movie><title>Aliens</title></movie>');
        self::assertSame(1, $this->scan(changed: []));

        self::assertSame([$alien], $this->opened);
        self::assertSame(['Aliens', 'Brazil'], array_column($this->titles(), 'title'));
    }

    /** A merge is owed where a file was read, where its join changed, and where it went, and nowhere else. */
    public function testAMergeIsOwedForEachTitleWhoseValuesChanged(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $this->movie('Brazil (1985)', 'Brazil (1985).mkv');
        $alien = $this->write($this->movies . '/Alien (1979)/Alien (1979).nfo', '<movie><title>Alien</title></movie>');
        $this->episode('Firefly', '', 'Firefly S01E05.mkv', 1, [5]);
        $episode = $this->write($this->series . '/Firefly/Firefly S01E05.nfo', '<episodedetails><title>Five</title><season>1</season><episode>6</episode></episodedetails>');
        $this->scan();
        self::assertSame(['Alien (1979)', 'Firefly'], $this->owedTitles());
        self::assertSame([0, 0], $this->dataWent(), 'A first read takes no value away.');
        self::assertSame([['numbers_differ' => 0], ['numbers_differ' => 1]], $this->rows('SELECT numbers_differ FROM nfo_files ORDER BY file_path'));

        // A scan whose titles changed and whose NFO files did not owes nothing more.
        $this->exec('DELETE FROM owed_title_merges');
        $this->scan();
        self::assertSame([], $this->owedTitles());

        $this->write($episode, '<episodedetails><title>Five</title><season>1</season><episode>5</episode></episodedetails> ');
        $this->scan(changed: []);
        self::assertSame(['Firefly'], $this->owedTitles());
        self::assertSame([1], $this->dataWent(), 'A changed file may name less than it did.');
        self::assertSame([['numbers_differ' => 0], ['numbers_differ' => 0]], $this->rows('SELECT numbers_differ FROM nfo_files ORDER BY file_path'));

        $this->exec('DELETE FROM owed_title_merges');
        unlink($alien);
        $this->scan(changed: []);
        self::assertSame(['Alien (1979)'], $this->owedTitles());
        self::assertSame([1], $this->dataWent());

        // A file that takes over from another takes what that one said.
        $this->write($this->movies . '/Alien (1979)/movie.nfo', '<movie><title>Alien</title></movie>');
        $this->scan(changed: []);
        $this->exec('DELETE FROM owed_title_merges');
        $this->write($alien, '<movie><title>Alien</title></movie>');
        $this->scan(changed: []);
        self::assertSame(['Alien (1979)'], $this->owedTitles());
        self::assertSame([1], $this->dataWent());
    }

    /** A file read again that says what it said owes nothing, and one that says more takes no value away. */
    public function testAReadThatTakesNoValueAwayIsNoLoss(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $alien = $this->write($this->movies . '/Alien (1979)/Alien (1979).nfo', '<movie><title>Alien</title><tmdbid>348</tmdbid></movie>');
        $this->episode('Firefly', '', 'Firefly S01E05.mkv', 1, [5]);
        $episode = $this->write($this->series . '/Firefly/Firefly S01E05.nfo', '<episodedetails><title>Five</title><season>1</season><episode>5</episode></episodedetails>');
        $show = $this->write($this->series . '/Firefly/tvshow.nfo', '<tvshow><title>Firefly</title><namedseason number="1">One</namedseason></tvshow>');
        $this->scan();
        $this->exec('DELETE FROM owed_title_merges');

        self::assertSame(3, $this->forced([]));
        self::assertSame([], $this->owedTitles(), 'Get Latest read the same of every file.');
        $this->write($alien, ' <movie><title>Alien</title><tmdbid>348</tmdbid></movie>');
        self::assertSame(1, $this->scan(changed: []));
        self::assertSame([], $this->owedTitles(), 'Other bytes say the same.');

        $this->write($alien, '<movie><title>Alien</title><tmdbid>348</tmdbid><plot>In space.</plot><tvmazeid>9</tvmazeid></movie>');
        $this->write($episode, '<episodedetails><title>Five</title><season>1</season><episode>5</episode><aired>2002-01-01</aired></episodedetails>');
        $this->write($show, '<tvshow><title>Firefly</title><namedseason number="1">One</namedseason><namedseason number="2">Two</namedseason></tvshow>');
        $this->scan(changed: []);
        self::assertSame([0, 0], $this->dataWent());

        foreach ([
            [$alien, '<movie><title>Alien</title><plot>In space.</plot><tvmazeid>9</tvmazeid></movie>'],
            [$alien, '<movie><plot>In space.</plot><tvmazeid>9</tvmazeid></movie>'],
            [$alien, '<movie><plot>In space.</plot></movie>' . "\nhttps://www.themoviedb.org/movie/348"],
            [$episode, '<episodedetails><title>Six</title><season>1</season><episode>5</episode></episodedetails>'],
            [$episode, 'nothing of XML'],
            [$show, '<tvshow><title>Firefly</title><namedseason number="1">One</namedseason></tvshow>'],
        ] as [$path, $bytes]) {
            $this->exec('DELETE FROM owed_title_merges');
            $this->write($path, $bytes);
            $this->scan(changed: []);
            self::assertSame([1], $this->dataWent(), $bytes);
        }
    }

    /** @return list<mixed> */
    private function dataWent(): array
    {
        return array_column($this->rows('SELECT data_went FROM owed_title_merges o JOIN media_titles t ON t.id = o.media_title_id ORDER BY t.title_path'), 'data_went');
    }

    /** @return list<string> */
    private function owedTitles(): array
    {
        return array_map(
            static fn(array $row): string => basename(RowCast::string($row['title_path'])),
            $this->rows('SELECT t.title_path FROM owed_title_merges o JOIN media_titles t ON t.id = o.media_title_id ORDER BY t.title_path'),
        );
    }

    public function testAFileOfTheSameBytesIsRecordedAndItsValuesStay(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $path = $this->write($this->movies . '/Alien (1979)/Alien (1979).nfo', '<movie><title>Alien</title></movie>');
        $this->scan();
        $id = $this->db->querySingle('SELECT id FROM nfo_titles');
        touch($path, time() + 100);

        self::assertSame(1, $this->scan(changed: []));

        self::assertSame($id, $this->db->querySingle('SELECT id FROM nfo_titles'));
        self::assertSame(0, $this->scan(changed: []));
    }

    public function testNothingIsWalkedOrReadWhileEveryPathIsOff(): void
    {
        $this->readsMovies = false;
        $this->readsSeries = false;
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $this->write($this->movies . '/Alien (1979)/Alien (1979).nfo', '<movie><title>Alien</title></movie>');

        self::assertNull($this->walks()->create());
        self::assertSame(0, $this->scan());
        self::assertSame([], $this->opened);
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM nfo_files'));
    }

    public function testOnlyThePathThatIsOnIsRead(): void
    {
        $this->readsSeries = false;
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $this->write($this->movies . '/Alien (1979)/Alien (1979).nfo', '<movie><title>Alien</title></movie>');
        $this->episode('Firefly', 'Season 01', 'Firefly S01E05.mkv', 1, [5]);
        $this->write($this->series . '/Firefly/tvshow.nfo', '<tvshow><title>Firefly</title></tvshow>');

        $this->scan();

        self::assertSame(['Alien'], array_column($this->titles(), 'title'));
    }

    public function testAFileWhoseExtensionIsSkippedIsRead(): void
    {
        $this->exclusions = ScanExclusionPolicy::fromLists(['nfo'], [], [], []);
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $this->write($this->movies . '/Alien (1979)/Alien (1979).nfo', '<movie><title>Alien</title></movie>');

        self::assertSame(1, $this->scan());
    }

    public function testAnotherFilesNfoIsNeverOpened(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $this->write($this->movies . '/Alien (1979)/release-group.nfo', 'text art');
        mkdir($this->movies . '/Alien (1979)/Extras');
        touch($this->movies . '/Alien (1979)/Extras/Making Of.mkv');
        $this->write($this->movies . '/Alien (1979)/Extras/Making Of.nfo', '<movie><title>Making Of</title></movie>');
        $this->write($this->movies . '/Alien (1979)/Extras/movie.nfo', '<movie><title>Extras</title></movie>');
        $this->write($this->movies . '/Alien (1979)/tvshow.nfo', '<tvshow/>');

        self::assertSame(0, $this->scan());
        self::assertSame([], $this->opened);
    }

    public function testABlockWhoseNumbersDifferFromItsVideoJoinsNone(): void
    {
        $this->episode('Firefly', 'Season 01', 'Firefly S01E05.mkv', 1, [5]);
        $this->write($this->series . '/Firefly/Season 01/Firefly S01E05.nfo', '<episodedetails><title>A</title><season>2</season><episode>5</episode></episodedetails>'
            . '<episodedetails><title>B</title></episodedetails>');

        $this->scan();

        self::assertSame(
            [['title' => 'A', 'media_entry_id' => null, 'numbers_fit' => 0], ['title' => 'B', 'media_entry_id' => null, 'numbers_fit' => null]],
            $this->rows('SELECT title, media_entry_id, numbers_fit FROM nfo_entries ORDER BY position'),
        );
        self::assertSame(1, $this->db->querySingle("SELECT COUNT(*) FROM media_entries"), 'An NFO file adds no episode.');
    }

    public function testAVideoThatComesAfterItsFileIsJoinedWithoutAnotherRead(): void
    {
        $this->series('Firefly');
        $this->write($this->series . '/Firefly/tvshow.nfo', '<tvshow><title>Firefly</title></tvshow>');
        touch($this->series . '/Firefly/Firefly S01E05.mkv');
        $this->write($this->series . '/Firefly/Firefly S01E05.nfo', '<episodedetails><title>Five</title><season>1</season><episode>5</episode></episodedetails>');
        $this->scan();
        self::assertSame([['media_entry_id' => null]], $this->rows('SELECT media_entry_id FROM nfo_entries'));
        $this->opened = [];

        $this->episode('Firefly', '', 'Firefly S01E05.mkv', 1, [5]);
        $this->scan(changed: [$this->series . '/Firefly']);

        self::assertSame([], $this->opened);
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM nfo_entries WHERE media_entry_id IS NOT NULL AND numbers_fit = 1'));
    }

    public function testALooseMovieIsReadByItsOwnPathAndByItsFilesPath(): void
    {
        $video = $this->movies . '/Alien (1979).mkv';
        $nfo = $this->write($this->movies . '/Alien (1979).nfo', '<movie><title>Alien</title></movie>');
        $this->file($video, $this->title($video, 'movie'));

        self::assertSame(1, $this->scan(files: [$video]));
        self::assertSame('Alien', $this->titles()[0]['title']);

        $this->write($nfo, '<movie><title>Aliens</title></movie>');
        self::assertSame(1, $this->scan(files: [$nfo], changed: []));
        self::assertSame('Aliens', $this->titles()[0]['title']);
        self::assertSame(0, $this->scan(files: [$video], changed: []));
    }

    public function testAGoneFileKeepsItsRowAndLosesItsValues(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $named = $this->write($this->movies . '/Alien (1979)/Alien (1979).nfo', '<movie><title>Alien</title></movie>');
        $this->write($this->movies . '/Alien (1979)/movie.nfo', '<movie><title>Other</title></movie>');
        $this->scan();
        $this->exec("UPDATE nfo_files SET pinned_id = 'tmdb:348' WHERE file_path LIKE '%Alien (1979).nfo'");
        unlink($named);
        $this->opened = [];

        $this->scan(changed: []);

        self::assertSame([['title' => 'Other', 'is_winner' => 1, 'title_path' => 'Movies/Alien (1979)']], $this->titles());
        self::assertSame([], $this->opened, 'The other file takes over without a read.');
        self::assertSame([['pinned_id' => 'tmdb:348', 'media_title_id' => null, 'read_owed' => 0]], $this->rows('SELECT pinned_id, media_title_id, read_owed FROM nfo_files WHERE deleted_at IS NOT NULL'));

        $this->write($named, '<movie><title>Back</title></movie>');
        $this->scan(changed: []);

        self::assertSame(['Back', 'Other'], array_column($this->titles(), 'title'));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM nfo_files WHERE deleted_at IS NOT NULL'));
    }

    public function testFilesUnderWhatTheWalkCouldNotReadAreKept(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $path = $this->write($this->movies . '/Alien (1979)/Alien (1979).nfo', '<movie><title>Alien</title></movie>');
        $this->scan();
        unlink($path);

        $this->scan(changed: [], unread: [$this->movies . '/Alien (1979)']);
        self::assertSame(['Alien'], array_column($this->titles(), 'title'));
        $this->scan(changed: [], refused: true);
        self::assertSame(['Alien'], array_column($this->titles(), 'title'));

        $this->scan(changed: []);
        self::assertSame([], $this->titles());
    }

    public function testAVideoThatIsGoneLeavesItsFileSpeakingForNothing(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $this->write($this->movies . '/Alien (1979)/Alien (1979).nfo', '<movie><title>Alien</title></movie>');
        $this->scan();
        unlink($this->movies . '/Alien (1979)/Alien (1979).mkv');

        $this->scan(changed: []);
        self::assertSame(['Alien'], array_column($this->titles(), 'title'), 'A video the scan keeps keeps its file.');

        $this->exec("UPDATE media_files SET deleted_at = 'n'");
        $this->scan(changed: [], refused: true);
        $this->scan(changed: [], unread: [$this->movies]);
        self::assertSame(['Alien'], array_column($this->titles(), 'title'));

        $this->scan(changed: []);
        self::assertSame([], $this->titles());
    }

    public function testAFileThatCannotBeReadStaysOwed(): void
    {
        $path = $this->oweAlien();
        unlink($path);

        for ($scan = 0; $scan < 8; $scan++) {
            self::assertSame(0, $this->passOver([]));
        }
        $this->write($path, '<movie><title>Alien</title></movie>');

        self::assertSame(1, $this->passOver([]));
        self::assertSame(['Alien'], array_column($this->titles(), 'title'));
    }

    /**
     * The walk of the folders that changed during a scan reads what its own walk owed, and leaves
     * a file that the scan's own pass could not read and that has not changed since to the next
     * scan, because a file that cannot be read is opened once per scan. On the lab guest the walk
     * opened again each of 100 unreadable files its folders held.
     */
    public function testAPassOverWhatAWalkOwedSinceItBeganLeavesAFileThatFailedBeforeToTheNextScan(): void
    {
        $alien = $this->oweAlien();
        unlink($alien);
        self::assertSame(0, $this->passOver([]), 'the scan\'s own pass could not read the file');
        $this->exec("UPDATE nfo_files SET updated_at = '2026-11-01 00:00:00'");
        // It is back only so that a pass that opens it again reads it.
        $this->write($alien, '<movie><title>Alien</title></movie>');

        $since = DbClock::now();
        $this->movie('Blade Runner (1982)', 'Blade Runner (1982).mkv');
        $blade = $this->write($this->movies . '/Blade Runner (1982)/Blade Runner (1982).nfo', '<movie><title>Blade Runner</title></movie>');
        $walk = $this->walks()->create();
        self::assertNotNull($walk);
        $this->noteAll($walk, [$this->movies . '/Blade Runner (1982)'], []);
        $walk->finish([], refused: false);
        $this->opened = [];

        self::assertSame(1, self::assertSucceeded($this->pass()->run([$this->movies, $this->series], [], [], [], new NullWorkProgress(), $since)));
        self::assertSame([$blade], $this->opened);

        self::assertSame(1, $this->passOver([]), 'the next scan reads it');
        self::assertSame(['Alien', 'Blade Runner'], array_column($this->titles(), 'title'));
    }

    public function testAFileOnStorageThatIsAwayIsNotOpenedAndStaysOwed(): void
    {
        $this->oweAlien();

        foreach ([$this->movies, $this->movies . '/Alien (1979)', $this->movies . '/Alien (1979)/Alien (1979).nfo'] as $away) {
            self::assertSame(0, $this->passOver([], unread: [$away]));
            self::assertSame([], $this->opened);
        }

        self::assertSame(1, $this->passOver([], unread: [$this->movies . '/Alien', $this->series]));
    }

    public function testAShareThatIsSlowToFailIsGivenUp(): void
    {
        for ($movie = 0; $movie < 30; $movie++) {
            $this->movie('M' . $movie, 'M' . $movie . '.mkv');
            $this->write($this->movies . '/M' . $movie . '/movie.nfo', '<movie><title>M</title></movie>');
        }
        $this->note();
        for ($movie = 0; $movie < 30; $movie++) {
            unlink($this->movies . '/M' . $movie . '/movie.nfo');
        }
        $this->clock = new class implements MonotonicClock {
            private float $now = 0.0;

            public function now(): float
            {
                return $this->now += 10.0;
            }
        };

        self::assertSame(0, $this->passOver([]));

        self::assertGreaterThan(0, count($this->opened));
        self::assertLessThan(30, count($this->opened));
        self::assertSame(30, $this->db->querySingle('SELECT SUM(read_owed) FROM nfo_files'));
    }

    public function testAShareThatStopsAnsweringIsAskedOnceWhileItsFilesAreRead(): void
    {
        $this->oweMoviesWithoutFiles(5);
        $asked = $this->storageThatFails(static fn(string $path): bool => true);

        self::assertSame(0, $this->passOver([]));

        self::assertCount(1, $this->opened);
        self::assertCount(2, $asked(), 'The file that failed, and its share.');
        self::assertSame(5, $this->db->querySingle('SELECT SUM(read_owed) FROM nfo_files'));

        $this->storage = new NfoStorage();
        for ($movie = 0; $movie < 5; $movie++) {
            $this->write($this->movies . '/M' . $movie . '/movie.nfo', '<movie><title>M</title></movie>');
        }
        self::assertSame(5, $this->passOver([]));
    }

    public function testAFileWhoseStorageFailsAloneHoldsUpNoOther(): void
    {
        $bad = $this->movies . '/M0/movie.nfo';
        $this->oweMoviesWithoutFiles(3);
        $this->write($this->movies . '/M1/movie.nfo', '<movie><title>M1</title></movie>');
        $this->write($this->movies . '/M2/movie.nfo', '<movie><title>M2</title></movie>');
        $this->storageThatFails(static fn(string $path): bool => $path === $bad);

        self::assertSame(2, $this->passOver([]));

        self::assertSame([['file_path' => $bad]], $this->rows('SELECT file_path FROM nfo_files WHERE read_owed = 1'));
    }

    public function testFilesOfAShareThatStoppedAnsweringAreNotGone(): void
    {
        for ($movie = 0; $movie < 5; $movie++) {
            $this->movie('M' . $movie, 'M' . $movie . '.mkv');
            $this->write($this->movies . '/M' . $movie . '/movie.nfo', '<movie><title>M' . $movie . '</title></movie>');
        }
        $this->scan();
        for ($movie = 0; $movie < 5; $movie++) {
            unlink($this->movies . '/M' . $movie . '/movie.nfo');
        }
        $asked = $this->storageThatFails(static fn(string $path): bool => true);

        $this->scan(changed: []);

        self::assertCount(5, $this->titles());
        self::assertCount(2, $asked(), 'The first file, and its share.');

        // One whose storage fails alone is kept, and the others are gone.
        $this->storageThatFails(fn(string $path): bool => $path === $this->movies . '/M3/movie.nfo');
        $this->scan(changed: []);

        self::assertSame(['M3'], array_column($this->titles(), 'title'));
    }

    public function testAFileWhoseNameChangedByCaseAloneSpeaksOnce(): void
    {
        $this->movie('ALIEN (1979)', 'ALIEN.mkv');
        $this->write($this->movies . '/ALIEN (1979)/ALIEN.nfo', '<movie><title>Old</title></movie>');
        $this->scan();
        rename($this->movies . '/ALIEN (1979)/ALIEN.nfo', $this->movies . '/ALIEN (1979)/alien.nfo');
        rename($this->movies . '/ALIEN (1979)/ALIEN.mkv', $this->movies . '/ALIEN (1979)/alien.mkv');
        $this->exec("UPDATE media_files SET file_path = replace(file_path, 'ALIEN.mkv', 'alien.mkv')");
        $this->write($this->movies . '/ALIEN (1979)/alien.nfo', '<movie><title>New</title></movie>');

        $this->scan(changed: []);

        self::assertSame(['New'], array_column($this->titles(), 'title'));
        self::assertSame(1, $this->titles()[0]['is_winner']);
    }

    /** A file the disk answers for under a folder's old spelling is not there either. */
    public function testAFileWhoseFolderChangedByCaseAloneSpeaksOnce(): void
    {
        $this->movie('ALIEN (1979)', 'Alien.mkv');
        $this->write($this->movies . '/ALIEN (1979)/Alien.nfo', '<movie><title>Alien</title></movie>');
        $this->scan();
        rename($this->movies . '/ALIEN (1979)', $this->movies . '/Alien (1979)');
        $this->exec("UPDATE media_files SET file_path = replace(file_path, 'ALIEN (1979)', 'Alien (1979)')");
        $this->exec("UPDATE media_titles SET title_path = replace(title_path, 'ALIEN (1979)', 'Alien (1979)')");

        $this->scan(changed: []);

        self::assertSame([['title' => 'Alien', 'is_winner' => 1, 'title_path' => 'Movies/Alien (1979)']], $this->titles());
    }

    public function testWhatLargeFilesSayIsWrittenBeforeTheNextIsRead(): void
    {
        foreach (['A', 'B', 'C'] as $name) {
            $this->movie($name, $name . '.mkv');
            $this->write($this->movies . '/' . $name . '/movie.nfo', '<movie><title>' . $name . '</title><!--' . str_repeat('-', 700_000) . '--></movie>');
        }
        $stored = [];
        $this->onOpen = function () use (&$stored): void {
            $stored[] = $this->db->querySingle('SELECT COUNT(*) FROM nfo_titles');
        };

        self::assertSame(3, $this->scan());

        self::assertSame([0, 0, 2], $stored);
        self::assertSame(['A', 'B', 'C'], array_column($this->titles(), 'title'));
    }

    public function testFilesThatCannotBeReadAreNamedUpToALimitAndCounted(): void
    {
        $movies = SettingsRegistry::NFO_READ_FAILURES_LOGGED + 5;
        $this->oweMoviesWithoutFiles($movies);
        $logger = new SpyLogger();
        $this->logger = $logger;

        self::assertSame(0, $this->passOver([]));

        $notices = array_column(array_filter($logger->entries, static fn(array $entry): bool => $entry['level'] === LogLevel::Notice), 'message');
        self::assertCount(SettingsRegistry::NFO_READ_FAILURES_LOGGED + 1, $notices);
        self::assertSame($movies . ' NFO files could not be read. The next scan tries them again.', end($notices));
    }

    public function testAVideoIsFoundAmongManyFilesOfItsName(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $title = $this->db->querySingle('SELECT id FROM media_titles');
        self::assertIsInt($title);
        for ($track = 10; $track < 70; $track++) {
            $this->file($this->movies . '/Alien (1979)/Alien (1979).a' . $track . '.srt', $title);
        }
        $this->write($this->movies . '/Alien (1979)/Alien (1979).nfo', '<movie><title>Alien</title></movie>');

        $this->scan();

        self::assertSame([['title' => 'Alien', 'is_winner' => 1, 'title_path' => 'Movies/Alien (1979)']], $this->titles());
    }

    /** A link that leads out is not owed, not read, and counted once, however often a scan meets it. */
    public function testALinkThatLeadsOutOfTheLibrariesIsNotRead(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $this->movie('Brazil (1985)', 'Brazil (1985).mkv');
        $outside = $this->write(dirname($this->movies) . '/outside.nfo', '<movie><title>Outside</title></movie>');
        $this->link($outside, $this->movies . '/Alien (1979)/movie.nfo');
        $this->link($outside, $this->movies . '/Brazil (1985)/movie.nfo');

        for ($scan = 0; $scan < 3; $scan++) {
            $logger = new SpyLogger();
            $this->logger = $logger;
            self::assertSame(0, $this->scan());
            self::assertSame(['2 NFO files are links that lead out of the libraries and are not read.'], self::notices($logger));
        }
        self::assertSame(0, $this->scan(files: [$this->movies . '/Alien (1979)/Alien (1979).mkv']));
        self::assertSame(0, $this->forced([]));

        self::assertSame([], $this->opened);
        self::assertSame([], $this->rows('SELECT * FROM nfo_files'));
        self::assertSame([], $this->titles());
    }

    public function testALinkThatLandsInsideALibraryOrAWorkFolderIsRead(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $this->movie('Brazil (1985)', 'Brazil (1985).mkv');
        $work = dirname($this->movies) . '/Work';
        mkdir($work);
        $this->link($this->write($work . '/a.nfo', '<movie><title>A</title></movie>'), $this->movies . '/Alien (1979)/movie.nfo');
        $this->link($this->write($this->series . '/b.nfo', '<movie><title>B</title></movie>'), $this->movies . '/Brazil (1985)/movie.nfo');

        self::assertSame(2, $this->scan());
        self::assertSame(0, $this->scan(changed: []));

        self::assertSame(['A', 'B'], array_column($this->titles(), 'title'));
    }

    /** A file behind a linked folder is read, wherever the folder leads, and asks nothing of the rule. */
    public function testAFileBehindALinkedFolderIsReadAsNow(): void
    {
        $outside = dirname($this->movies) . '/Outside';
        mkdir($outside);
        $this->write($outside . '/movie.nfo', '<movie><title>Alien</title></movie>');
        touch($outside . '/Alien.mkv');
        $folder = $this->movies . '/Alien (1979)';
        $this->link($outside, $folder);
        $this->file($folder . '/Alien.mkv', $this->title($folder, 'movie'));

        self::assertSame(1, $this->scan());

        self::assertSame(['Alien'], array_column($this->titles(), 'title'));
        self::assertSame(0, $this->rootReads);
    }

    public function testAScanWithoutLinksAsksNothingOfTheRule(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $this->write($this->movies . '/Alien (1979)/movie.nfo', '<movie><title>Alien</title></movie>');

        self::assertSame(1, $this->scan());
        self::assertSame(1, $this->forced([]));

        self::assertSame(0, $this->rootReads);
    }

    /** What a link said before it led out is another file's, so it goes, and a link that comes back is read. */
    public function testALinkIsAskedAgainWhenItChanges(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $inside = $this->write($this->series . '/a.nfo', '<movie><title>Inside</title></movie>');
        $outside = $this->write(dirname($this->movies) . '/outside.nfo', '<movie><title>Outside</title></movie>');
        $link = $this->movies . '/Alien (1979)/movie.nfo';
        $this->link($inside, $link);
        self::assertSame(1, $this->scan());

        unlink($link);
        $this->link($outside, $link);
        self::assertSame(0, $this->scan(changed: []));
        self::assertSame([], $this->titles());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM nfo_files WHERE read_owed = 1'));

        unlink($link);
        $this->link($inside, $link);
        self::assertSame(1, $this->scan(changed: []));
        self::assertSame(['Inside'], array_column($this->titles(), 'title'));
    }

    /** A file that became a link after the walk is asked too, and its read is settled. */
    public function testAFileSwappedForALinkAfterTheWalkIsNotRead(): void
    {
        $path = $this->oweAlien();
        unlink($path);
        $this->link($this->write(dirname($this->movies) . '/outside.nfo', '<movie><title>Outside</title></movie>'), $path);

        self::assertSame(0, $this->passOver([]));

        self::assertSame([], $this->titles());
        self::assertSame([], $this->opened);
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM nfo_files WHERE read_owed = 1 AND deleted_at IS NULL'));
    }

    /** Where the libraries are cannot be read, so nothing is said of a link, and what it gave stays. */
    public function testALinkKeepsWhatItGaveWhileTheLibraryPathsCannotBeRead(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $link = $this->movies . '/Alien (1979)/movie.nfo';
        $this->link($this->write($this->series . '/a.nfo', '<movie><title>Inside</title></movie>'), $link);
        self::assertSame(1, $this->scan());

        $this->rootsFail = true;
        self::assertSame(0, $this->scan(changed: []));

        self::assertSame(['Inside'], array_column($this->titles(), 'title'));
    }

    public function testWhatIsNoRegularFileIsNeverOpened(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        mkdir($this->movies . '/Alien (1979)/movie.nfo');
        if (function_exists('posix_mkfifo')) {
            self::assertTrue(posix_mkfifo($this->movies . '/Alien (1979)/Alien (1979).nfo', 0o600));
        }

        self::assertSame(0, $this->scan(files: [$this->movies . '/Alien (1979)/Alien (1979).mkv']));
        self::assertSame(0, $this->scan());

        self::assertSame([], $this->opened);
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM nfo_files'));
    }

    public function testAFileAFolderTookThePlaceOfIsGone(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $path = $this->write($this->movies . '/Alien (1979)/movie.nfo', '<movie><title>Alien</title></movie>');
        $this->scan();
        unlink($path);
        mkdir($path);

        $this->scan(changed: []);

        self::assertSame([], $this->titles());
    }

    public function testAScanOfManyFilesListsTheirFolderOnce(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $files = [];
        for ($part = 0; $part < 5; $part++) {
            $files[] = $this->movies . '/Alien (1979)/Part ' . $part . '.mkv';
            touch($files[$part]);
            $this->write($this->movies . '/Alien (1979)/Part ' . $part . '.nfo', '<movie/>');
        }
        $this->storage = new class extends NfoStorage {
            /** @var list<string> */
            public array $listed = [];

            #[\Override]
            public function names(string $folder): array
            {
                $this->listed[] = $folder;

                return parent::names($folder);
            }
        };

        $this->scan(files: $files);

        self::assertSame([$this->movies . '/Alien (1979)'], $this->storage->listed);
        self::assertSame(5, $this->db->querySingle('SELECT COUNT(*) FROM nfo_files'));
    }

    public function testAFileWhoseRoleChangedIsReadWholeAgain(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $this->write($this->movies . '/Alien (1979)/movie.nfo', '<movie><title>Alien</title></movie>');
        $this->scan();
        $this->exec('DELETE FROM nfo_titles');
        $this->exec("UPDATE nfo_files SET role_kind = 'episode'");

        self::assertSame(1, $this->scan(changed: []));

        self::assertSame(['Alien'], array_column($this->titles(), 'title'));
    }

    public function testAFileTheDatabaseRefusesHoldsUpNoOther(): void
    {
        foreach (['A', 'B', 'C'] as $name) {
            $this->movie($name, $name . '.mkv');
            $this->write($this->movies . '/' . $name . '/movie.nfo', '<movie><title>' . $name . '</title></movie>');
        }
        $this->exec("CREATE TRIGGER refuse BEFORE INSERT ON nfo_titles WHEN NEW.title = 'B' BEGIN SELECT RAISE(ABORT, 'refused'); END");

        self::assertSame(2, $this->scan());

        self::assertSame(['A', 'C'], array_column($this->titles(), 'title'));
        self::assertSame([$this->movies . '/B/movie.nfo'], array_column($this->rows('SELECT file_path FROM nfo_files WHERE read_owed = 1'), 'file_path'));
        $this->exec('DROP TRIGGER refuse');
        self::assertSame(1, $this->scan(changed: []));
    }

    public function testOnlyANameInLowerCaseIsRead(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $this->write($this->movies . '/Alien (1979)/Alien (1979).NFO', '<movie><title>Alien</title></movie>');
        $this->movie('Brazil (1985)', 'Brazil (1985).mkv');
        $this->write($this->movies . '/Brazil (1985)/Movie.nfo', '<movie><title>Brazil</title></movie>');

        self::assertSame(0, $this->scan());
        self::assertSame(0, $this->scan(files: [$this->movies . '/Alien (1979)/Alien (1979).mkv', $this->movies . '/Brazil (1985)/Brazil (1985).mkv']));
        self::assertSame([], $this->opened);
    }

    public function testAScanOfOneFileReadsWhatSpeaksForItsTitleAndSeason(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $this->write($this->movies . '/Alien (1979)/movie.nfo', '<movie><title>Alien</title></movie>');
        $this->episode('Firefly', 'Season 01', 'Firefly S01E05.mkv', 1, [5]);
        $this->write($this->series . '/Firefly/tvshow.nfo', '<tvshow><title>Firefly</title></tvshow>');
        $season = $this->write($this->series . '/Firefly/Season 01/season.nfo', '<season><seasonnumber>1</seasonnumber><title>One</title></season>');
        $other = $this->write($this->series . '/Firefly/Season 01/Firefly S01E06.nfo', '<episodedetails><title>Six</title></episodedetails>');

        self::assertSame(1, $this->scan(files: [$this->movies . '/Alien (1979)/Alien (1979).mkv'], changed: []));
        self::assertSame(2, $this->scan(files: [$this->series . '/Firefly/Season 01/Firefly S01E05.mkv'], changed: []));

        self::assertSame(['Alien', 'Firefly'], array_column($this->titles(), 'title'));
        self::assertNotContains($other, $this->opened);
        unlink($season);
        $this->scan(files: [$this->series . '/Firefly/Season 01/Firefly S01E05.mkv'], changed: []);
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM nfo_volumes'), 'A scan of one file says nothing of the files of its folder that are gone.');
    }

    public function testOneFileSpeaksForASeasonAndAnEpisodeAndAnotherTakesOver(): void
    {
        $this->episode('Firefly', 'Season 01', 'Firefly S01E05 A.mkv', 1, [5]);
        touch($this->series . '/Firefly/Season 01/Firefly S01E05 B.mkv');
        $title = $this->series('Firefly');
        $item = $this->file($this->series . '/Firefly/Season 01/Firefly S01E05 B.mkv', $title);
        $this->exec('INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at)
            SELECT id, ' . $item . ', media_title_id, 1, \'n\' FROM media_entries');
        mkdir($this->series . '/Firefly/Season 1');
        $first = $this->write($this->series . '/Firefly/Season 01/season.nfo', '<season><seasonnumber>1</seasonnumber><title>First</title></season>');
        $this->write($this->series . '/Firefly/Season 1/season.nfo', '<season><seasonnumber>1</seasonnumber><title>Second</title></season>');
        $a = $this->write($this->series . '/Firefly/Season 01/Firefly S01E05 A.nfo', '<episodedetails><title>A</title><season>1</season><episode>5</episode></episodedetails>');
        $this->write($this->series . '/Firefly/Season 01/Firefly S01E05 B.nfo', '<episodedetails><title>B</title><season>1</season><episode>5</episode></episodedetails>');

        self::assertSame(4, $this->scan());
        self::assertSame(['First', 'A'], $this->winners());

        // A file that speaks of another episode now leaves this one to the other file.
        $this->write($a, '<episodedetails><title>A</title><season>1</season><episode>9</episode></episodedetails>');
        unlink($first);
        self::assertSame(1, $this->scan(changed: []));
        self::assertSame(['Second', 'B'], $this->winners());

        $this->write($a, '<episodedetails><title>A</title><season>1</season><episode>5</episode></episodedetails>');
        self::assertSame(1, $this->scan(changed: []));
        self::assertSame(['Second', 'A'], $this->winners());

        unlink($a);
        $this->scan(changed: []);
        self::assertSame(['Second', 'B'], $this->winners());
    }

    public function testGetLatestLeavesAFileThatIsGoneToAScan(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $path = $this->write($this->movies . '/Alien (1979)/movie.nfo', '<movie><title>Alien</title></movie>');
        $this->scan();
        unlink($path);

        self::assertSame(0, $this->forced([]));
        self::assertSame(['Alien'], array_column($this->titles(), 'title'));

        $this->scan(changed: []);
        self::assertSame([], $this->titles());
    }

    public function testGetLatestOpensNothingOnStorageThatIsAway(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $this->write($this->movies . '/Alien (1979)/movie.nfo', '<movie><title>Alien</title></movie>');
        $this->scan();
        $this->opened = [];

        self::assertSame(0, $this->forced([], unread: [$this->movies]));
        self::assertSame([], $this->opened);
    }

    public function testARunThatStopsLeavesTheRestOwed(): void
    {
        $this->oweAlien();
        self::assertSame([], $this->titles());

        // The next scan finds the file as it was recorded, and reads it because it is owed.
        self::assertSame(1, $this->scan(changed: []));
        self::assertSame(['Alien'], array_column($this->titles(), 'title'));
    }

    public function testEveryStateIsRecordedWithItsReason(): void
    {
        foreach ([
            'A' => ['<movie><title>A', 'unreadable', 'unfinished'],
            'B' => ['text art', 'not_nfo', null],
            'C' => ['<album/>', 'wrong_root', null],
            'D' => ['<episodedetails><title>E</title></episodedetails>', 'wrong_root', null],
            'E' => [str_repeat(' ', 1_048_577), 'too_large', null],
            'F' => ['https://www.themoviedb.org/tv/1396', 'wrong_root', null],
        ] as $name => [$bytes]) {
            $this->movie($name, $name . '.mkv');
            $this->write($this->movies . '/' . $name . '/' . $name . '.nfo', $bytes);
        }

        self::assertSame(6, $this->scan());

        self::assertSame(
            [['unreadable', 'unfinished', null], ['not_nfo', null, null], ['wrong_root', null, 'album'], ['wrong_root', null, 'episodedetails'], ['too_large', null, null], ['wrong_root', null, 'tvshow']],
            array_map(array_values(...), $this->rows('SELECT state_kind, problem_kind, root_name FROM nfo_files ORDER BY file_path')),
        );
        self::assertSame([], $this->titles());
        self::assertSame(0, $this->scan(changed: []), 'A file that says nothing is not read again either.');
    }

    public function testAnAddressFillsTheIdsOfTheFilesTitle(): void
    {
        $this->movie('A', 'A.mkv');
        $this->write($this->movies . '/A/A.nfo', '<movie><tmdbid>1</tmdbid></movie>' . "\nhttps://www.themoviedb.org/movie/2\nhttps://www.imdb.com/title/tt0078748");
        $this->movie('B', 'B.mkv');
        $this->write($this->movies . '/B/B.nfo', 'https://www.themoviedb.org/movie/348');

        $this->scan();

        self::assertSame(
            [['tmdb_id' => null, 'imdb_id' => 'tt0078748', 'address_ids_json' => '["imdb"]'], ['tmdb_id' => 348, 'imdb_id' => null, 'address_ids_json' => '["tmdb"]']],
            $this->rows('SELECT t.tmdb_id, t.imdb_id, t.address_ids_json FROM nfo_titles t JOIN nfo_files f ON f.id = t.nfo_file_id ORDER BY f.file_path'),
        );
    }

    public function testAnIdAnElementNamesIsNoAddressIdThoughAnAddressNamesItToo(): void
    {
        $this->movie('A', 'A.mkv');
        $this->write($this->movies . '/A/A.nfo', "<movie><tmdbid>348</tmdbid></movie>\nhttps://www.themoviedb.org/movie/348");

        $this->scan();

        self::assertSame([['tmdb_id' => 348, 'address_ids_json' => null]], $this->rows('SELECT tmdb_id, address_ids_json FROM nfo_titles'));
    }

    public function testATitleWhoseFileNamesAnIdForTheFirstTimeIsOwedAFetch(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $alien = $this->write($this->movies . '/Alien (1979)/Alien (1979).nfo', '<movie><title>Alien</title></movie>');
        $this->scan();
        self::assertSame([], $this->owed, 'A file that names no id owes nothing.');

        $this->write($alien, '<movie><title>Alien</title><tmdbid>348</tmdbid></movie>');
        $this->scan(changed: []);
        self::assertSame([[$this->titleId('Alien (1979)')]], $this->owed);
        self::assertSame([$this->titleId('Alien (1979)') => ['tmdb' => ['348']]], $this->named, 'The ids it names now.');

        $this->owed = [];
        $this->write($alien, '<movie><title>Alien, the film</title><tmdbid>348</tmdbid></movie>');
        $this->scan(changed: []);
        self::assertSame([], $this->owed, 'A changed file that names the same id owes nothing.');
    }

    public function testAnIdTwoFilesNameOwesBothTitlesWhenItComesAndWhenItGoes(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $this->movie('Brazil (1985)', 'Brazil (1985).mkv');
        $this->write($this->movies . '/Alien (1979)/Alien (1979).nfo', '<movie><tmdbid>348</tmdbid></movie>');
        $this->scan();
        $this->owed = [];
        $both = [$this->titleId('Alien (1979)'), $this->titleId('Brazil (1985)')];
        sort($both);

        $brazil = $this->write($this->movies . '/Brazil (1985)/Brazil (1985).nfo', '<movie><tmdbid>348</tmdbid></movie>');
        $this->scan(changed: []);
        self::assertSame([$both], $this->owed, 'Both, because the id is now neither title’s.');
        self::assertSame([$this->titleId('Brazil (1985)') => ['tmdb' => ['348']]], $this->named, 'The other title’s file was not read.');
        self::assertSame(['Alien (1979)' => 1, 'Brazil (1985)' => 0], $this->mergesOwed(), 'The stored id of the first leaves its row.');

        $this->owed = [];
        $this->exec('DELETE FROM owed_title_merges');
        $this->write($brazil, '<movie><tmdbid>68</tmdbid></movie>');
        $this->scan(changed: []);
        self::assertSame([$both], $this->owed, 'Both, because the id is one title’s again.');
        self::assertSame(['Alien (1979)' => 1, 'Brazil (1985)' => 1], $this->mergesOwed());

        $this->owed = [];
        unlink($brazil);
        $this->scan(changed: []);
        self::assertSame([[$this->titleId('Brazil (1985)')]], $this->owed, 'A title whose file is gone lost its id.');
        self::assertSame([$this->titleId('Brazil (1985)') => []], $this->named, 'A title known to name none.');
    }

    /** The titles that share an id are owed with the read or not at all, so a process that ends right after it loses nothing. */
    public function testAReadWhoseTitlesCannotBeOwedIsNoRead(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $this->movie('Brazil (1985)', 'Brazil (1985).mkv');
        $this->write($this->movies . '/Alien (1979)/Alien (1979).nfo', '<movie><tmdbid>348</tmdbid></movie>');
        $this->scan();
        $this->exec('DELETE FROM owed_title_merges');
        $this->write($this->movies . '/Brazil (1985)/Brazil (1985).nfo', '<movie><tmdbid>348</tmdbid></movie>');

        $this->owesFail = true;
        self::assertSame(0, $this->scan(changed: []));
        self::assertSame([348], array_column($this->rows('SELECT tmdb_id FROM nfo_titles WHERE tmdb_id IS NOT NULL'), 'tmdb_id'), 'The values of the read went with it.');
        self::assertSame([], $this->mergesOwed());
        self::assertCount(1, $this->rows('SELECT id FROM nfo_files WHERE read_owed = 1'));

        $this->owesFail = false;
        self::assertSame(1, $this->scan(changed: []));
        self::assertSame(['Alien (1979)' => 1, 'Brazil (1985)' => 0], $this->mergesOwed());
    }

    /** A file that is gone is told of in the transaction that takes its values. */
    public function testAFileThatIsGoneKeepsItsValuesWhileItsTitlesCannotBeOwed(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $alien = $this->write($this->movies . '/Alien (1979)/Alien (1979).nfo', '<movie><tmdbid>348</tmdbid></movie>');
        $this->scan();
        $this->exec('DELETE FROM owed_title_merges');
        unlink($alien);

        $this->owesFail = true;
        $this->scan(changed: []);
        self::assertSame([348], array_column($this->rows('SELECT tmdb_id FROM nfo_titles WHERE tmdb_id IS NOT NULL'), 'tmdb_id'));
        self::assertSame([], $this->mergesOwed());

        $this->owesFail = false;
        $this->scan(changed: []);
        self::assertSame([], $this->titles());
        self::assertSame(['Alien (1979)' => 1], $this->mergesOwed());
    }

    /** A series whose file comes to name another active group is owed a fetch, in whose order its episodes are listed. */
    public function testAnotherActiveGroupOwesTheSeriesAFetch(): void
    {
        $this->episode('Firefly', 'Season 01', 'Firefly S01E05.mkv', 1, [5]);
        $show = static fn(string $group): string => '<tvshow><title>Firefly</title><episode_groups><group id="' . $group . '" active="true" name=""/></episode_groups></tvshow>';
        $path = $this->write($this->series . '/Firefly/tvshow.nfo', $show('AIRED'));
        $this->scan();
        $id = $this->series('Firefly');
        self::assertSame([[$id]], $this->ordersOwed);

        $this->write($path, str_replace('Firefly', 'Firefly!', $show('AIRED')));
        $this->scan(changed: []);
        self::assertSame([[$id]], $this->ordersOwed, 'A changed file that names the same group owes nothing.');

        $this->write($path, str_replace('<title>', '<tvdbid>78874</tvdbid><title>', $show('AIRED')));
        $this->scan(changed: []);
        self::assertSame([[$id]], $this->ordersOwed, 'Nor does one that names another id.');
        self::assertSame([[$id]], $this->owed);

        $this->write($path, $show('DVD'));
        $this->scan(changed: []);
        self::assertSame([[$id], [$id]], $this->ordersOwed);

        unlink($path);
        $this->scan(changed: []);
        self::assertSame([[$id], [$id], [$id]], $this->ordersOwed);
    }

    /** A file that takes over leaves an id behind, which another title's file may name alone from then on. */
    public function testAFileThatTakesOverOwesTheTitlesThatSharedTheOthersIds(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $this->movie('Brazil (1985)', 'Brazil (1985).mkv');
        $this->write($this->movies . '/Alien (1979)/movie.nfo', '<movie><tmdbid>348</tmdbid></movie>');
        $this->write($this->movies . '/Brazil (1985)/movie.nfo', '<movie><tmdbid>348</tmdbid></movie>');
        $this->scan();
        $this->owed = [];
        $this->exec('DELETE FROM owed_title_merges');
        $both = [$this->titleId('Alien (1979)'), $this->titleId('Brazil (1985)')];
        sort($both);

        $this->write($this->movies . '/Brazil (1985)/Brazil (1985).nfo', '<movie><title>Brazil</title></movie>');
        $this->scan(changed: []);

        self::assertSame([$both], $this->owed);
        self::assertSame(['Alien (1979)' => 1, 'Brazil (1985)' => 1], $this->mergesOwed());
    }

    /** A link that leads out only once the pass reads it loses its ids as one the walk found does. */
    public function testALinkThatLeadsOutAfterTheWalkOwesTheTitlesThatSharedItsIds(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $this->movie('Brazil (1985)', 'Brazil (1985).mkv');
        $this->write($this->movies . '/Alien (1979)/movie.nfo', '<movie><tmdbid>348</tmdbid></movie>');
        $path = $this->write($this->movies . '/Brazil (1985)/movie.nfo', '<movie><tmdbid>348</tmdbid></movie>');
        $this->scan();
        $this->write($path, '<movie><tmdbid>348</tmdbid><title>Brazil</title></movie>');
        $this->note();
        $this->owed = [];
        $this->exec('DELETE FROM owed_title_merges');
        $both = [$this->titleId('Alien (1979)'), $this->titleId('Brazil (1985)')];
        sort($both);
        unlink($path);
        $this->link($this->write(dirname($this->movies) . '/outside.nfo', '<movie><tmdbid>348</tmdbid></movie>'), $path);

        self::assertSame(0, $this->passOver([]));

        self::assertSame([$both], $this->owed);
        self::assertSame(['Alien (1979)' => 1, 'Brazil (1985)' => 1], $this->mergesOwed());
    }

    public function testAShowOfTheSameNumberIsOwedNoMerge(): void
    {
        $this->episode('Dark', 'Season 1', 'Dark S01E01.mkv', 1, [1]);
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $this->write($this->series . '/Dark/tvshow.nfo', '<tvshow><tmdbid>348</tmdbid></tvshow>');
        $this->scan();
        $this->exec('DELETE FROM owed_title_merges');

        $this->write($this->movies . '/Alien (1979)/Alien (1979).nfo', '<movie><tmdbid>348</tmdbid></movie>');
        $this->scan(changed: []);

        self::assertSame(['Alien (1979)' => 0], $this->mergesOwed());
    }

    public function testAVideoThatComesAfterItsFileOwesItsTitle(): void
    {
        mkdir($this->series . '/Firefly');
        $this->write($this->series . '/Firefly/tvshow.nfo', '<tvshow><tvdbid>78874</tvdbid></tvshow>');
        $this->scan(changed: []);
        $this->owed = [];
        $id = $this->series('Firefly');

        $this->scan();

        self::assertSame([[$id]], $this->owed);
    }

    public function testGetLatestReadsEveryFileOfItsScopeAgainAndFindsNewOnes(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $this->movie('Brazil (1985)', 'Brazil (1985).mkv');
        $alien = $this->write($this->movies . '/Alien (1979)/Alien (1979).nfo', '<movie><title>Alien</title></movie>');
        $this->scan();
        // A file edited in place within the second, at the same size, which a scan cannot see.
        $mtime = (int) filemtime($alien);
        file_put_contents($alien, '<movie><title>Alieb</title></movie>');
        touch($alien, $mtime);
        $brazil = $this->write($this->movies . '/Brazil (1985)/Brazil (1985).nfo', '<movie><title>Brazil</title></movie>');
        self::assertSame(1, $this->scan(changed: []));
        self::assertSame(['Alien', 'Brazil'], array_column($this->titles(), 'title'));
        $this->opened = [];

        self::assertSame(1, $this->forced([$this->movies . '/Alien (1979)']));
        self::assertSame([$alien], $this->opened);
        self::assertSame(['Alieb', 'Brazil'], array_column($this->titles(), 'title'));

        $this->opened = [];
        self::assertSame(2, $this->forced([]));
        self::assertSame([$alien, $brazil], $this->opened);
    }

    /**
     * Deep Scan & Update's recheck reads every file, and writes again only one whose content changed
     * while its size and modification time stayed, which a scan cannot see, and counts it.
     */
    public function testARecheckCorrectsAFileEditedInPlaceThatAScanMissed(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $this->movie('Brazil (1985)', 'Brazil (1985).mkv');
        $alien = $this->write($this->movies . '/Alien (1979)/Alien (1979).nfo', '<movie><title>Alien</title></movie>');
        $brazil = $this->write($this->movies . '/Brazil (1985)/Brazil (1985).nfo', '<movie><title>Brazil</title></movie>');
        $this->scan();
        $mtime = (int) filemtime($alien);
        file_put_contents($alien, '<movie><title>Alieb</title></movie>');
        touch($alien, $mtime);
        self::assertSame(0, $this->scan(changed: []), 'A scan reads no file whose size and time stayed.');
        $this->opened = [];

        self::assertSame(['checked' => 2, 'corrected' => 1], $this->recheck());

        self::assertSame([$alien, $brazil], $this->opened);
        self::assertSame(['Alieb', 'Brazil'], array_column($this->titles(), 'title'));
    }

    /** A recheck of files whose content is the one read before writes no row, its read time included. */
    public function testARecheckOfUnchangedFilesWritesNothing(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $this->write($this->movies . '/Alien (1979)/Alien (1979).nfo', '<movie><title>Alien</title></movie>');
        $this->scan();
        $writes = MainDatabaseWrites::count($this->db);

        self::assertSame(['checked' => 1, 'corrected' => 0], $this->recheck());

        self::assertSame([], $writes->byTable());
    }

    /**
     * A path that reads no NFO values still notes a file Tabularr wrote that somebody changed, and
     * keeps only the episodes it is of. Deep Scan & Update reads it again each time, and leaves it
     * unwritten and uncounted while its bytes stay the ones the scan read, in two rechecks in a row.
     * An edit in place that keeps the file's size and time is still found.
     */
    public function testARecheckLeavesAnUnchangedFileWhoseValuesAreNotReadUnwritten(): void
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $bytes = NfoMark::marked(NfoXml::DECLARATION, "<movie>\n  <title>Alien</title>\n  <tagline>In space.</tagline>\n</movie>\n", FixedInstallationId::ID);
        $path = $this->write($this->movies . '/Alien (1979)/Alien (1979).nfo', $bytes);
        self::assertSame(1, $this->scan());
        $this->readsMovies = $this->readsSeries = false;
        $this->write($path, str_replace('space', 'spaces', $bytes));
        self::assertSame(1, $this->scan(changed: []));

        foreach (['first', 'second'] as $run) {
            $this->opened = [];
            $writes = MainDatabaseWrites::count($this->db);

            self::assertSame(['checked' => 1, 'corrected' => 0], $this->recheck(), 'The ' . $run . ' recheck counted an unchanged file.');

            self::assertSame([$path], $this->opened);
            self::assertSame([], $writes->byTable(), 'The ' . $run . ' recheck wrote an unchanged file.');
        }

        $mtime = (int) filemtime($path);
        file_put_contents($path, str_replace('spaces', 'spacer', (string) file_get_contents($path)));
        touch($path, $mtime);
        self::assertSame(0, $this->scan(changed: []), 'A scan reads no file whose size and time stayed.');
        self::assertSame(['checked' => 1, 'corrected' => 1], $this->recheck());
        self::assertSame(['checked' => 1, 'corrected' => 0], $this->recheck());
    }

    /**
     * A file whose bytes are the ones read before keeps its values on a scan. Get Latest reads it whole
     * again, so what an earlier reader stored wrong, as the live server's first scan dropped the joiner
     * after a Malayalam virama, is mended there, and the title owes the merge that shows it.
     */
    public function testGetLatestStoresWhatTheReaderNowMakesOfBytesItReadBefore(): void
    {
        $this->movie('RDX (2023)', 'RDX (2023).mkv');
        $this->write($this->movies . '/RDX (2023)/movie.nfo', "<movie><title>RDX</title><originaltitle>സേവ്യര്\u{200D}</originaltitle></movie>");
        $this->scan();
        $this->exec("UPDATE nfo_titles SET original_title = 'സേവ്യര്'");
        $this->exec('DELETE FROM owed_title_merges');
        self::assertSame(0, $this->scan(changed: []), 'A scan reads no file whose size and time stayed.');

        self::assertSame(1, $this->forced([]));

        self::assertSame([['original_title' => "സേവ്യര്\u{200D}"]], $this->rows('SELECT original_title FROM nfo_titles'));
        self::assertSame(['RDX (2023)' => 0], $this->mergesOwed());
    }

    /**
     * A plain scan of the folders, after its reconcile has written the media rows.
     *
     * @param list<string>|null $changed the changed-title ledger, or every title
     * @param list<string> $files
     * @param list<string> $unread
     */
    private function scan(?array $changed = null, array $files = [], array $unread = [], bool $refused = false): int
    {
        $walk = $this->walks()->create();
        if ($walk !== null) {
            $this->noteAll($walk, $files === [] ? [$this->movies, $this->series] : [], $files);
            $walk->finish($unread, $refused);
        }
        $changed ??= array_map(RowCast::string(...), array_column($this->rows('SELECT title_path FROM media_titles'), 'title_path'));

        return $this->passOver($changed, $files);
    }

    /**
     * @param list<string> $directories
     * @param list<string> $files
     */
    private function noteAll(NfoWalk $walk, array $directories, array $files): void
    {
        $search = $this->search();
        $search->noteNfoFiles($walk->paths());
        $search->searchScope($directories, $files);
        $walk->noteSlice($directories, $files, $search->getNfoFiles(), $search->getFiles(), $files);
    }

    /** A walk whose scan stops before its files are read. */
    private function note(): void
    {
        $walk = $this->walks()->create();
        self::assertNotNull($walk);
        $this->noteAll($walk, [$this->movies, $this->series], []);
        $walk->finish([], refused: false);
    }

    private function titleId(string $folder): int
    {
        return RowCast::int($this->rows("SELECT id FROM media_titles WHERE title_path = '{$this->movies}/{$folder}'")[0]['id'] ?? null);
    }

    /** Movies whose `movie.nfo` a walk found, and which went before it was read. */
    private function oweMoviesWithoutFiles(int $movies): void
    {
        for ($movie = 0; $movie < $movies; $movie++) {
            $this->movie('M' . $movie, 'M' . $movie . '.mkv');
            $this->write($this->movies . '/M' . $movie . '/movie.nfo', '<movie><title>M</title></movie>');
        }
        $this->note();
        for ($movie = 0; $movie < $movies; $movie++) {
            unlink($this->movies . '/M' . $movie . '/movie.nfo');
        }
    }

    /**
     * Storage that fails to answer for the paths, as a share that went silent does.
     *
     * @param \Closure(string): bool $fails
     * @return \Closure(): list<string> the paths asked about
     */
    private function storageThatFails(\Closure $fails): \Closure
    {
        $asked = [];
        $ask = function (string $path) use (&$asked, $fails): bool {
            $asked[] = $path;

            return $fails($path);
        };
        $this->storage = new class ($ask) extends NfoStorage {
            /** @param \Closure(string): bool $ask */
            public function __construct(private readonly \Closure $ask) {}

            #[\Override]
            public function failed(string $path): bool
            {
                return ($this->ask)($path);
            }
        };

        return static function () use (&$asked): array {
            return $asked;
        };
    }

    private function link(string $target, string $link): void
    {
        if (!@symlink($target, $link)) {
            self::markTestSkipped('This account makes no symbolic links.');
        }
        clearstatcache();
    }

    /** @return list<string> */
    private static function notices(SpyLogger $logger): array
    {
        $messages = array_column(array_filter($logger->entries, static fn(array $entry): bool => $entry['level'] === LogLevel::Notice), 'message');

        return array_values(array_filter($messages, is_string(...)));
    }

    private function oweAlien(): string
    {
        $this->movie('Alien (1979)', 'Alien (1979).mkv');
        $path = $this->write($this->movies . '/Alien (1979)/Alien (1979).nfo', '<movie><title>Alien</title></movie>');
        $this->note();

        return $path;
    }

    /** @return list<string> the titles of the season that speaks, then of the episode that does */
    private function winners(): array
    {
        return array_map(RowCast::string(...), array_column($this->rows(
            'SELECT title FROM nfo_volumes WHERE is_winner = 1 UNION ALL SELECT title FROM nfo_entries WHERE is_winner = 1',
        ), 'title'));
    }

    /**
     * @param list<string> $changed
     * @param list<string> $files
     * @param list<string> $unread
     */
    private function passOver(array $changed, array $files = [], array $unread = []): int
    {
        return self::assertSucceeded($this->pass()->run($files === [] ? [$this->movies, $this->series] : [], $files, $changed, $unread, new NullWorkProgress()));
    }

    /** @return array{checked: int, corrected: int} */
    private function recheck(): array
    {
        return self::assertSucceeded($this->pass()->recheck([$this->movies, $this->series], [], [], new NullWorkProgress()));
    }

    /**
     * @param list<string> $directories
     * @param list<string> $unread
     */
    private function forced(array $directories, array $unread = []): int
    {
        $registry = $this->registry();
        $read = new NfoForcedRead(
            $this->walks(),
            $this->pass(),
            new NfoFileRepository($this->main, $this->logger, $this->factory),
            $this->search(),
            new ScanSlicePlanner(new LiveFileSnapshotRepository($this->main, $this->logger, $this->factory), $this->logger, $registry),
            $this->transaction,
            new ResultHandler($this->logger),
        );

        return self::assertSucceeded($read->run(new ScanScope($directories === [] ? [$this->movies, $this->series] : $directories, []), $unread, new NullWorkProgress()));
    }

    private function walks(): NfoWalkFactory
    {
        return new NfoWalkFactory(
            $this->registry(),
            new NfoFileRepository($this->main, $this->logger, $this->factory),
            new NfoJoin($this->main, $this->logger, $this->factory, new \App\Library\Merge\MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new \App\Library\Owed\OwedWorkLedger($this->main, $this->logger, $this->factory))),
            $this->idChanges(),
            $this->transaction,
            $this->titlePaths(),
            $this->logger,
            new ResultHandler($this->logger),
            $this->storage,
            $this->linkedFileRule(),
        );
    }

    /** @return array<string, int> whether data went, by the folder of each title that owes a merge */
    private function mergesOwed(): array
    {
        $owed = [];
        foreach ($this->rows('SELECT t.title_path, o.data_went FROM owed_title_merges o JOIN media_titles t ON t.id = o.media_title_id ORDER BY t.title_path') as $row) {
            $owed[basename(RowCast::string($row['title_path']))] = RowCast::int($row['data_went']);
        }

        return $owed;
    }

    private function idChanges(): NfoIdChanges
    {
        $providers = self::createStub(MetadataProviderIdChanges::class);
        $providers->method('nfoIdsChanged')->willReturnCallback(function (array $titleIds, array $named): Result {
            /** @var array<int, array<string, list<string>>> $named */
            $this->named = $named;
            $titleIds = array_map(RowCast::int(...), $titleIds);
            sort($titleIds);
            $this->owed[] = $titleIds;

            return $this->owesFail ? Result::databaseFailure('The fetches were not owed.') : Result::success();
        });
        $providers->method('nfoOrdersChanged')->willReturnCallback(function (array $titleIds): Result {
            if ($titleIds !== []) {
                $this->ordersOwed[] = array_values(array_map(RowCast::int(...), $titleIds));
            }

            return Result::success();
        });

        return new NfoIdChanges(
            new NfoTitleIdRepository($this->main, $this->registry(), $this->logger, $this->factory),
            $providers,
            new \App\Library\Merge\MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new \App\Library\Owed\OwedWorkLedger($this->main, $this->logger, $this->factory)),
        );
    }

    /** The rule for links, over the two library paths and a work folder beside them. */
    private function linkedFileRule(): LinkedFileRule
    {
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listPathStrings')->willReturnCallback(function (): Result {
            $this->rootReads++;

            return $this->rootsFail
                ? Result::databaseFailure('away')
                : Result::successWithArray([$this->movies, $this->series, dirname($this->movies) . '/Work']);
        });

        return new LinkedFileRule($libraries, new ResultHandler($this->logger));
    }

    private function pass(): NfoReadPass
    {
        $opened = function (string $path): void {
            $this->opened[] = $path;
            if ($this->onOpen !== null) {
                ($this->onOpen)();
            }
        };
        $reader = new class ($opened) extends NfoFileReader {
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
            new NfoFileRepository($this->main, $this->logger, $this->factory),
            new NfoValueWriter($this->main, $this->logger, $this->factory),
            new NfoJoin($this->main, $this->logger, $this->factory, new \App\Library\Merge\MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new \App\Library\Owed\OwedWorkLedger($this->main, $this->logger, $this->factory))),
            $this->idChanges(),
            $this->transaction,
            $this->titlePaths(),
            $this->clock,
            $this->logger,
            new ResultHandler($this->logger),
            $this->storage,
            new FixedInstallationId(),
        );
    }

    private function search(): FileSearch
    {
        $runOptions = self::createStub(RunOptions::class);
        $policy = self::createStub(ScanExclusionPolicyFactory::class);
        $policy->method('current')->willReturn($this->exclusions);

        return new FileSearch($this->logger, $runOptions, $this->registry(), $policy);
    }

    private function titlePaths(): ScanTitlePathCache
    {
        $config = self::createStub(Config::class);
        $config->method('getMountMap')->willReturn(new MountMap([]));

        return new ScanTitlePathCache(new TitlePathResolver($this->registry(), new MountMapResolver($config, $this->logger)), $this->logger);
    }

    private function registry(): LibraryRegistry
    {
        return FixedLibraryRegistry::of([new Library('lib', 'Lib', '', [
            new LibraryPath($this->movies, 'movie', 1, null, false, readNfo: $this->readsMovies),
            new LibraryPath($this->series, 'series', 1, null, false, readNfo: $this->readsSeries),
        ])]);
    }

    /**
     * @return list<array<string, mixed>> the titles' values in path order, with the root cut from the path
     *
     * @phpstan-impure
     */
    private function titles(): array
    {
        $rows = $this->rows('SELECT n.title, n.is_winner, t.title_path FROM nfo_titles n JOIN nfo_files f ON f.id = n.nfo_file_id
            LEFT JOIN media_titles t ON t.id = n.media_title_id ORDER BY f.file_path');

        return array_map(fn(array $row): array => [
            ...$row,
            'title_path' => $row['title_path'] === null ? null : substr(RowCast::string($row['title_path']), strlen(dirname($this->movies)) + 1),
        ], $rows);
    }

    private function movie(string $folder, string $file): void
    {
        $path = $this->movies . '/' . $folder;
        mkdir($path);
        touch($path . '/' . $file);
        $this->file($path . '/' . $file, $this->title($path, 'movie'));
    }

    private function series(string $folder): int
    {
        $path = $this->series . '/' . $folder;
        if (!is_dir($path)) {
            mkdir($path);
        }
        $existing = $this->db->querySingle("SELECT id FROM media_titles WHERE title_path = '" . $path . "'");

        return is_int($existing) ? $existing : $this->title($path, 'series');
    }

    /** @param list<int> $numbers */
    private function episode(string $series, string $season, string $file, int $volume, array $numbers): void
    {
        $title = $this->series($series);
        $folder = $this->series . '/' . $series . ($season === '' ? '' : '/' . $season);
        if (!is_dir($folder)) {
            mkdir($folder);
        }
        touch($folder . '/' . $file);
        $item = $this->file($folder . '/' . $file, $title);
        $this->exec("INSERT INTO media_volumes (media_title_id, number, created_at, updated_at) VALUES ({$title}, {$volume}, 'n', 'n')");
        $volumeId = $this->db->lastInsertRowID();
        foreach ($numbers as $position => $number) {
            $this->exec("INSERT INTO media_entries (media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$volumeId}, {$title}, {$number}, 'n', 'n')");
            $this->exec('INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ('
                . $this->db->lastInsertRowID() . ", {$item}, {$title}, " . ($position + 1) . ", 'n')");
        }
    }

    private function title(string $path, string $kind): int
    {
        $this->exec("INSERT INTO media_titles (title_path, kind, created_at, updated_at) VALUES ('" . $path . "', '" . $kind . "', 'n', 'n')");

        return $this->db->lastInsertRowID();
    }

    /** A file on a line of its own, a video's line or a side file's, as a scan gives it. */
    private function file(string $path, int $title): int
    {
        if (!is_file($path)) {
            touch($path);
        }
        $kind = FileTypeService::isPrimaryMediaExtension(strtolower(pathinfo($path, PATHINFO_EXTENSION))) ? 'media' : 'companion';
        $this->exec("INSERT INTO media_items (media_title_id, kind, created_at, updated_at) VALUES ({$title}, '{$kind}', 'n', 'n')");
        $item = $this->db->lastInsertRowID();
        $this->exec("INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES ({$item}, '{$path}', '" . basename($path) . "', '" . pathinfo($path, PATHINFO_EXTENSION) . "', 0, 1, 'n')");

        return $item;
    }

    private function write(string $path, string $bytes): string
    {
        $mtime = is_file($path) ? (int) filemtime($path) + 10 : 1_700_000_000;
        file_put_contents($path, $bytes);
        touch($path, $mtime);
        clearstatcache();

        return $path;
    }
}
