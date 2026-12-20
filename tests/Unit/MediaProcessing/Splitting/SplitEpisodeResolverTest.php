<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Splitting;

use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Library\Factories\EpisodeParserFactory;
use App\Library\Factories\LibraryOptionsFactory;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MediaItemIdentityResolver;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\FilmFileRoleParser;
use App\Library\Scanner\MediaKindEntryParsers;
use App\Library\Scanner\SeriesEntryParser;
use App\Library\ValueObjects\LibraryScanOptions;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Splitting\SplitEpisodeResolver;
use App\MediaProcessing\Splitting\SplitEpisodes;
use PHPUnit\Framework\TestCase;

/**
 * Which episodes the split task believes a file holds.
 *
 * The chain is the answer and the filename is the fallback, so the rows below hand the resolver
 * a file whose name and whose `media_entry_items` links disagree, and assert the chain wins.
 * A second parse of a name the scan already read can only disagree with what the scan wrote,
 * and `media_entry_items` is also where a media manager's own numbering lands.
 *
 * The fallback is what a file no scan could read takes, and it is asked with the notations the
 * file's library path reads, which is the half `EpisodeFilenameParser` never reached.
 */
final class SplitEpisodeResolverTest extends TestCase
{
    private const string PATTERN = '/S(?P<season>\d{1,4})E(?P<start>\d{1,4})-E(?P<end>\d{1,4})/i';

    /** A name the strict parser reads as season 1, episodes 1 and 2. */
    private const string NAME_SAYING_S01E01_E02 = '/media/series/Show/Season 01/Show S01E01-E02.mkv';

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('CREATE TABLE media_volumes (id INTEGER PRIMARY KEY, media_title_id INTEGER, number INTEGER, name TEXT, created_at TEXT, updated_at TEXT)');
        $this->db->exec('CREATE TABLE media_entries (id INTEGER PRIMARY KEY, media_volume_id INTEGER, media_title_id INTEGER, number INTEGER, absolute_number INTEGER, name TEXT, duration REAL, created_at TEXT, updated_at TEXT)');

        // Season 4 holding episodes 7 and 8, which is what the chain says about the file below
        // and is deliberately nothing its name says.
        $this->db->exec('INSERT INTO media_volumes (id, media_title_id, number) VALUES (500, 9, 4)');
        $this->db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, name) VALUES (700, 500, 9, 7, 'Who: The Return?')");
        $this->db->exec('UPDATE media_entries SET absolute_number = 31, duration = 1320 WHERE id = 700');
        $this->db->exec('INSERT INTO media_entries (id, media_volume_id, media_title_id, number) VALUES (701, 500, 9, 8)');

        // A volume stating no season, for the file whose season nothing names.
        $this->db->exec('INSERT INTO media_volumes (id, media_title_id, number) VALUES (501, 9, NULL)');
        $this->db->exec('INSERT INTO media_entries (id, media_volume_id, media_title_id, number) VALUES (702, 501, 9, 3)');
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * The chain outranks the name. Sonarr resolved this file into season 4 episodes 7 and 8,
     * and its name says season 1 episodes 1 and 2.
     */
    public function testTheIdentityChainWinsOverTheFilename(): void
    {
        $item = $this->fileOnEntries(self::NAME_SAYING_S01E01_E02, [700, 701]);

        self::assertSame([4, [7, 8]], self::pair($this->resolver()->episodesFor($item)));
    }

    /**
     * Each episode carries the title and absolute number stored for it, and an entry with no
     * stored title carries an empty one. A file the chain does not know carries none.
     */
    public function testEachEpisodeCarriesItsStoredTitleAndAbsoluteNumber(): void
    {
        $linked = $this->resolver()->episodesFor($this->fileOnEntries(self::NAME_SAYING_S01E01_E02, [701, 700]))->getValue();
        $unlinked = $this->resolver()->episodesFor($this->fileOnEntries(self::NAME_SAYING_S01E01_E02, []))->getValue();

        self::assertSame(['', 'Who: The Return?'], $linked->titles);
        self::assertSame([null, 31], $linked->absoluteNumbers);
        self::assertSame([], $unlinked->titles);
    }

    /**
     * Each episode carries the runtime the library stores for it, in seconds, which the cut search
     * adds up to tell a file that holds fewer episodes than its name gives, and an entry with none
     * stored, or a stored zero, carries null.
     */
    public function testEachEpisodeCarriesItsStoredRuntime(): void
    {
        $this->db->exec('UPDATE media_entries SET duration = 0 WHERE id = 702');

        self::assertSame([null, 1320.0], $this->resolver()->episodesFor($this->fileOnEntries(self::NAME_SAYING_S01E01_E02, [701, 700]))->getValue()->runtimes);
        self::assertSame([null], $this->resolver()->episodesFor($this->fileOnEntries(self::NAME_SAYING_S01E01_E02, [702]))->getValue()->runtimes);
    }

    /**
     * A chain the database does not answer for is a failure rather than fewer episodes or the
     * filename's, because a file cut by part of its episodes is cut wrong.
     */
    public function testAChainTheDatabaseDoesNotAnswerForSplitsNothing(): void
    {
        $item = $this->fileOnEntries(self::NAME_SAYING_S01E01_E02, [701, 700]);
        foreach (['media_volumes', 'media_entries'] as $table) {
            self::assertTrue($this->db->exec('PRAGMA legacy_alter_table = ON'));
            self::assertTrue($this->db->exec('ALTER TABLE ' . $table . ' RENAME TO ' . $table . '_unread'));

            $read = $this->resolver()->episodesFor($item);

            self::assertTrue($read->isDatabaseFailure(), $table);
            self::assertSame('The database did not answer for the episodes of the file.', $read->getMessage());
            self::assertTrue($this->db->exec('ALTER TABLE ' . $table . '_unread RENAME TO ' . $table));
        }
    }

    /** The entries keep the order their links are in, because that is the order of the cuts. */
    public function testTheEpisodesKeepTheOrderTheirLinksAreIn(): void
    {
        $item = $this->fileOnEntries(self::NAME_SAYING_S01E01_E02, [701, 700]);

        self::assertSame([4, [8, 7]], self::pair($this->resolver()->episodesFor($item)));
    }

    /**
     * One entry is one episode, which the task refuses to split. The name saying two does not
     * override it, and that is what leaves `S01E16E17` and `S01E18-19` declined.
     */
    public function testOneLinkedEntryIsOneEpisodeWhateverTheNameSays(): void
    {
        $item = $this->fileOnEntries(self::NAME_SAYING_S01E01_E02, [700]);

        self::assertSame([4, [7]], self::pair($this->resolver()->episodesFor($item)));
    }

    /** A volume stating no season answers none, so the task declines rather than guessing one. */
    public function testAVolumeWithNoNumberAnswersNoSeason(): void
    {
        $item = $this->fileOnEntries(self::NAME_SAYING_S01E01_E02, [702]);

        self::assertSame([null, [3]], self::pair($this->resolver()->episodesFor($item)));
    }

    /** A link pointing at an entry row that is gone is skipped rather than counted as episode 0. */
    public function testALinkToAMissingEntryIsSkipped(): void
    {
        $item = $this->fileOnEntries(self::NAME_SAYING_S01E01_E02, [700, 9999, 701]);

        self::assertSame([4, [7, 8]], self::pair($this->resolver()->episodesFor($item)));
    }

    /** With no link at all the name is read, which is the fallback for a file no scan could read. */
    public function testAFileWithNoEntryFallsBackToTheFilename(): void
    {
        $item = $this->fileOnEntries(self::NAME_SAYING_S01E01_E02, []);

        self::assertSame([1, [1, 2]], self::pair($this->resolver()->episodesFor($item)));
    }

    /**
     * The fallback reads the notations the file's library path reads.
     *
     * This is the half the parser this replaced never reached: `1x02` is nothing under strict
     * and season 1 episode 2 under extended, with the season coming from the folder.
     */
    public function testTheFallbackReadsThePathsOwnNotations(): void
    {
        $path = '/media/series/56 Days/Season 1/56 Days 1x02.mkv';

        self::assertSame(
            [null, []],
            self::pair($this->resolver(SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_STRICT)->episodesFor(new TaskRunFile($path))),
        );
        self::assertSame(
            [1, [2]],
            self::pair($this->resolver(SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_EXTENDED)->episodesFor(new TaskRunFile($path))),
        );
    }

    /** A file the identity resolver never saw, with an untracked path, answers nothing. */
    public function testAnUnreadableNameWithNoLinkAnswersNothing(): void
    {
        $item = $this->fileOnEntries('/media/series/Show/Season 01/Show 2026-01-15.mkv', []);

        self::assertSame([null, []], self::pair($this->resolver()->episodesFor($item)));
    }

    /**
     * @param Result<SplitEpisodes> $read
     * @return array{0: int|null, 1: list<int>}
     */
    private static function pair(Result $read): array
    {
        self::assertTrue($read->isSuccess(), $read->getMessage());
        $found = $read->getValue();

        return [$found->season, $found->numbers];
    }

    /**
     * A TaskRunFile carrying the identity row the batch processor's lazy resolver would supply.
     *
     * @param list<int> $entryIds
     */
    private function fileOnEntries(string $path, array $entryIds): TaskRunFile
    {
        $item = new TaskRunFile($path);
        $item->setDbIdentityResolver(static fn(): array => [
            'media_file_id'   => 1,
            'media_item_id'   => 2,
            'media_title_id'  => 9,
            'media_entry_ids' => $entryIds,
            'library_id'      => 1,
            'title_path'      => '/media/series/Show',
        ]);

        return $item;
    }

    private function resolver(string $notations = SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_STRICT): SplitEpisodeResolver
    {
        $logger = self::createStub(LoggerInterface::class);

        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($this->db);
        $identity = new MediaIdentityRepository($libraryDb, $logger, new SqliteRunnerFactory());

        $mediaTypeClassifier = self::createStub(MediaTypeClassifier::class);
        $mediaTypeClassifier->method('getMediaKind')->willReturn(MediaKind::Series);

        $optionsFactory = self::createStub(LibraryOptionsFactory::class);
        $optionsFactory->method('create')->willReturn(new LibraryScanOptions(self::PATTERN));

        $libraryRegistry = self::createStub(LibraryRegistry::class);
        $libraryRegistry->method('getEpisodeNotationsForPath')->willReturn($notations);

        $titlePathResolver = self::createStub(TitlePathResolver::class);
        $titlePathResolver->method('extractSeasonNumber')->willReturn(1);

        return new SplitEpisodeResolver(
            $identity,
            new MediaItemIdentityResolver(
                $identity,
                $mediaTypeClassifier,
                new MediaKindEntryParsers(new SeriesEntryParser(new EpisodeParserFactory($logger), $optionsFactory, $libraryRegistry, $titlePathResolver, $logger)),
                new FilmFileRoleParser(),
                new \App\Library\Identity\FilmPartStacks($identity, new FilmFileRoleParser(), new \App\Library\Scanner\MediaPartParser(), new \App\Library\Identity\PartsReadAgain($identity, new \App\Library\Scanner\MediaPartParser(), $logger), $logger),
                new \App\Library\Identity\EntryPartStacks($identity, new \App\Library\Scanner\MediaPartParser(), new \App\Library\Identity\PartsReadAgain($identity, new \App\Library\Scanner\MediaPartParser(), $logger), $logger),
                $logger,
            ),
            $logger,
        );
    }
}
