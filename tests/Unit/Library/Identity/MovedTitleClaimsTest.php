<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Identity;

use App\Config\Config;
use App\Config\Model\LibraryPath;
use App\Config\Model\MediaKind;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MovedTitleClaims;
use App\Library\Identity\TitleFolderName;
use App\Library\Libraries\Location\MediaLocationMoveRepository;
use App\Library\Rename\ShortenedFileNameRepository;
use App\Library\Scanner\FolderIdParser;
use App\Library\Scanner\TitleMetadataParser;
use App\Library\TitleHistory\TitleChangeCause;
use App\Library\ValueObjects\TitleMetadata;
use App\MediaManager\MediaManagerPathContext;
use App\MediaManager\MediaManagerPathContexts;
use App\MediaManager\MediaManagerPathRouter;
use App\MediaManager\MediaManagerTitleListing;
use App\MediaManager\MediaManagerTitleListings;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A title whose folder is gone moves to the new folder its media manager lists it at, as
 * docs/MEDIA_IDENTITY.md "A title folder moved outside the app keeps its title" states.
 * Real repository over a migrated database, real folders on disk and libraries of their own
 * title depth, the media manager stubbed.
 */
final class MovedTitleClaimsTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-11-22 10:00:00';

    private string $root = '';
    private string $dbDir = '';
    private ?MainDatabase $main = null;
    /** @var list<array{string, string}> the listing's questions, old path and new folder */
    private array $asked = [];

    protected function setUp(): void
    {
        $base = $this->createTemporaryDirectory('moved-title-claims');
        $this->root = $base . '/media';
        $this->dbDir = $base . '/db';
        mkdir($this->dbDir);
        foreach (['Series/ANIME/Other Show (2020) {tvdb-1}', 'Series/ANIME-DUB', 'Music-A/Kept Artist/Kept Album', 'Music-B', 'Albums-A/Kept Album', 'Albums-B'] as $folder) {
            mkdir($this->root . '/' . $folder, 0777, true);
        }
        $this->runMigration();
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr_main', 'Sonarr', 'sonarr')");
    }

    protected function tearDown(): void
    {
        $this->main = null;
    }

    /** The series Sonarr renamed as it moved it keeps its id, found by the id its folder carries. */
    public function testASeriesRenamedAndMovedKeepsItsTitleWhenSonarrListsItAtTheNewFolder(): void
    {
        $old = $this->root . '/Series/ANIME/11eyes (2009) {tvdb-117851}';
        $new = $this->root . '/Series/ANIME-DUB/11eyes - Tsumi to Batsu to Aganai no Shoujo (2009) {tvdb-117851}';
        $oldId = $this->heldTitle($old, MediaKind::Series);

        $moved = $this->claims(listed: true)->claim([$new => $new . '/file.mkv'], self::NOW);

        self::assertSame([$new => $oldId], $moved);
        self::assertSame([[$old, $new]], $this->asked);
        self::assertSame([$new], $this->titlePaths());
    }

    /**
     * The Title History row of a folder a scan found moved names the scan's run and that the title's
     * media manager lists it at the new folder, because neither Tabularr nor the scan moved it.
     */
    public function testTheHistoryOfAFolderAScanFoundNamesTheRunAndTheAppThatListsIt(): void
    {
        $series = $this->root . '/Series/ANIME/11eyes (2009) {tvdb-117851}';
        $album = $this->root . '/Music-A/Some Artist/Greatest Hits (2001)';
        $seriesId = $this->heldTitle($series, MediaKind::Series);
        $albumId = $this->heldTitle($album, MediaKind::Music);
        $this->db()->exec("INSERT INTO jobs (id, task_key, status, created_at) VALUES (42, 'scan', 'running', 'now')");
        $newSeries = $this->root . '/Series/ANIME-DUB/11eyes (2009) {tvdb-117851}';
        $newAlbum = $this->root . '/Music-B/Some Artist/Greatest Hits (2001)';

        putenv('TASK_JOB_ID=42');
        try {
            $this->claims(listed: true)->claim([$newSeries => $newSeries . '/file.mkv', $newAlbum => $newAlbum . '/file.flac'], self::NOW);
        } finally {
            putenv('TASK_JOB_ID');
        }

        self::assertSame([
            [$seriesId, $series, TitleChangeCause::FOUND_LISTED, 42],
            [$albumId, $album, TitleChangeCause::FOUND_LISTED, 42],
        ], $this->folderEvents());
    }

    /**
     * A file that keeps the name Shorten Long Paths for Windows gave it stays marked as shortened
     * at the new folder, and a file in a folder whose name only starts the same stays where it is.
     */
    public function testAMovedTitleTakesItsShortenedFileNamesAlong(): void
    {
        $old = $this->root . '/Series/ANIME/11eyes (2009) {tvdb-117851}';
        $new = $this->root . '/Series/ANIME-DUB/11eyes... (2009) {tvdb-117851}';
        $this->heldTitle($old, MediaKind::Series);
        $lookAlike = $this->root . '/Series/ANIME/11eyes (2009) {tvdb-117851} Extras/b.mkv';
        foreach ([$old . '/Season 01/a.mkv', $lookAlike] as $path) {
            $this->db()->exec(sprintf("INSERT INTO media_file_shortened_names (file_path, shortened_from, shortened_at) VALUES ('%s', 'long.mkv', '%s')", $path, self::NOW));
        }

        $this->claims(listed: true)->claim([$new => $new . '/file.mkv'], self::NOW);

        $paths = [];
        $rows = $this->db()->query('SELECT file_path FROM media_file_shortened_names ORDER BY file_path');
        self::assertNotFalse($rows);
        while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
            $paths[] = RowCast::string($row['file_path'] ?? null);
        }
        $rows->finalize();
        self::assertEqualsCanonicalizing([$new . '/Season 01/a.mkv', $lookAlike], $paths);
    }

    /**
     * A task that meets a file of the new folder before any scan did has the title follow with all
     * its files, so no second title is made and each file keeps its row and its history. It happens
     * when a rename through Sonarr is stopped after Sonarr moved the folder.
     */
    public function testATitleAndItsFilesFollowAFolderATaskMeetsBeforeAScan(): void
    {
        $old = $this->root . '/Series/ANIME/11eyes (2009) {tvdb-117851}';
        $new = $this->root . '/Series/ANIME/11eyes (2009) {tvdb-117851} {tmdb-5}';
        mkdir($new);
        $id = $this->heldTitle($old, MediaKind::Series);
        $this->db()->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (1, $id, '" . self::NOW . "', '" . self::NOW . "')");
        foreach ([1 => $old . '/Season 01/a.mkv', 2 => $old . '/poster.jpg', 3 => $old . ' Extras/b.mkv'] as $fileId => $path) {
            $this->db()->exec(sprintf("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (%d, 1, '%s', '%s', 'mkv', 1, 1, '%s')", $fileId, $path, basename($path), self::NOW));
        }

        self::assertTrue($this->claims(listed: true)->follow($new, $new . '/Season 01/a.mkv', self::NOW));

        self::assertSame([$new], $this->titlePaths());
        self::assertSame($new . '/Season 01/a.mkv', $this->db()->querySingle('SELECT file_path FROM media_files WHERE id = 1'));
        self::assertSame($new . '/poster.jpg', $this->db()->querySingle('SELECT file_path FROM media_files WHERE id = 2'));
        self::assertSame($old . ' Extras/b.mkv', $this->db()->querySingle('SELECT file_path FROM media_files WHERE id = 3'));
        self::assertFalse($this->claims(listed: true)->follow($new, $new . '/Season 01/a.mkv', self::NOW), 'The folder has its title now.');
    }

    /**
     * A folder that Sonarr or Radarr renames back, to the name of a title that was merged into the one
     * they list, moves the title there as any rename does, and the merged title gets the folder it
     * left. Both the library scan and a task that meets the folder first do so.
     */
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    public function testATitleGoesBackToTheFolderOfATitleMergedIntoIt(bool $byScan): void
    {
        $first = $this->root . '/Series/ANIME/11eyes (2009) {tvdb-117851}';
        $second = $this->root . '/Series/ANIME/11eyes {tvdb-117851}';
        $mergedId = $this->heldTitle($first, MediaKind::Series);
        $keptId = $this->heldTitle($second, MediaKind::Series);
        $this->db()->exec("DELETE FROM mediamanager_titles WHERE media_title_id = $mergedId");
        $this->db()->exec("UPDATE media_titles SET merged_into_id = $keptId WHERE id = $mergedId");

        $claims = $this->claims(listed: true);
        $byScan
            ? self::assertSame([$first => $keptId], $claims->claim([$first => $first . '/file.mkv'], self::NOW))
            : self::assertTrue($claims->follow($first, $first . '/file.mkv', self::NOW));

        self::assertSame([$second, $first], $this->titlePaths());
        self::assertSame([[$mergedId, $first], [$keptId, $second]], array_map(static fn(array $row): array => [$row[0], $row[1]], $this->folderEvents()));
        self::assertSame($keptId, RowCast::int($this->db()->querySingle("SELECT merged_into_id FROM media_titles WHERE id = $mergedId")));
    }

    /** The folder of a title merged into another title is claimed by no third one. */
    public function testATitleDoesNotGoToTheFolderOfATitleMergedIntoAnother(): void
    {
        $taken = $this->root . '/Series/ANIME/11eyes (2009) {tvdb-117851}';
        $old = $this->root . '/Series/ANIME/Eleven {tvdb-117851}';
        $mergedId = $this->heldTitle($taken, MediaKind::Series);
        $keptId = $this->heldTitle($this->root . '/Series/ANIME/Other Show (2020) {tvdb-1}', MediaKind::Series);
        $this->heldTitle($old, MediaKind::Series);
        $this->db()->exec("DELETE FROM mediamanager_titles WHERE media_title_id = $mergedId");
        $this->db()->exec("UPDATE media_titles SET merged_into_id = $keptId WHERE id = $mergedId");

        self::assertSame([], $this->claims(listed: true)->claim([$taken => $taken . '/file.mkv'], self::NOW));
        self::assertFalse($this->claims(listed: true)->follow($taken, $taken . '/file.mkv', self::NOW));
        self::assertContains($old, $this->titlePaths());
    }

    /**
     * A series Sonarr moved to the folder of another library follows into that library, so the
     * Media Table, the library's statistics, and a purge of either library count each file where it
     * is. A scan finds the files at their paths already and leaves their library as it is.
     */
    public function testATitleThatFollowsIntoAnotherLibrarysFolderHasItsFilesInThatLibrary(): void
    {
        $old = $this->root . '/Series/ANIME/11eyes (2009) {tvdb-117851}';
        $new = $this->root . '/Series/ANIME-DUB/11eyes (2009) {tvdb-117851}';
        mkdir($new);
        foreach ([1 => 'Anime', 2 => 'Anime Dub'] as $libraryId => $name) {
            $this->db()->exec("INSERT INTO libraries (id, config_key, name) VALUES ($libraryId, 'library_$libraryId', '$name')");
        }
        $this->db()->exec("INSERT INTO library_paths (library_id, path, media_type) VALUES (1, '{$this->root}/Series/ANIME', 'series'), (2, '{$this->root}/Series/ANIME-DUB', 'series')");
        $id = $this->heldTitle($old, MediaKind::Series);
        $this->db()->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (1, $id, '" . self::NOW . "', '" . self::NOW . "')");
        foreach ([1 => $old . '/Season 01/a.mkv', 2 => $old . '/poster.jpg'] as $fileId => $path) {
            $this->db()->exec(sprintf("INSERT INTO media_files (id, media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (%d, 1, 1, '%s', '%s', 'mkv', 1, 1, '%s')", $fileId, $path, basename($path), self::NOW));
        }

        self::assertTrue($this->claims(listed: true)->follow($new, $new . '/Season 01/a.mkv', self::NOW));

        self::assertSame([2, 2], [$this->db()->querySingle('SELECT library_id FROM media_files WHERE id = 1'), $this->db()->querySingle('SELECT library_id FROM media_files WHERE id = 2')]);
    }

    /**
     * A rename that moves the same title in the moment between the check for what stands at the new
     * folder and the write is seen by the write, so the title is not moved a second time. A second
     * move found nothing left at the old folder and took the NFO file the first had just moved there,
     * with the person's lock on it.
     */
    public function testARenameThatMovedTheTitleAMomentBeforeIsNotMovedOverAgain(): void
    {
        $old = $this->root . '/Series/ANIME/11eyes (2009) {tvdb-117851}';
        $new = $this->root . '/Series/ANIME/11eyes (2009) {tvdb-117851} {tmdb-5}';
        mkdir($new);
        $id = $this->heldTitle($old, MediaKind::Series);
        $this->db()->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (1, $id, '" . self::NOW . "', '" . self::NOW . "')");
        $this->db()->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (1, 1, '$old/Season 01/a.mkv', 'a.mkv', 'mkv', 1, 1, '" . self::NOW . "')");
        $this->db()->exec("INSERT INTO nfo_files (file_path, role_kind, media_title_id, file_size, file_mtime, locked, created_at, updated_at) VALUES ('$old/tvshow.nfo', 'series', $id, 1, 1, 1, '" . self::NOW . "', '" . self::NOW . "')");
        $rename = new class ($this->main(), self::createStub(LoggerInterface::class), new SqliteRunnerFactory(), $this->main()->getDatabasePath(), $old, $new) extends MediaLocationMoveRepository {
            private bool $armed = true;

            public function __construct(MainDatabase $main, LoggerInterface $logger, SqliteRunnerFactory $factory, private readonly string $path, private readonly string $old, private readonly string $new)
            {
                parent::__construct($main, $logger, $factory);
            }

            /** The rename commits its own move right after this read, when no write holds the database. */
            public function conflictsUnder(string $prefix, string $movingFrom = ''): Result
            {
                $standing = parent::conflictsUnder($prefix, $movingFrom);
                if ($this->armed) {
                    $this->armed = false;
                    $other = new \SQLite3($this->path);
                    $other->busyTimeout(0);
                    if (@$other->exec('BEGIN IMMEDIATE')) {
                        foreach (['media_titles' => 'title_path', 'media_files' => 'file_path', 'nfo_files' => 'file_path'] as $table => $column) {
                            $other->exec("UPDATE $table SET $column = '{$this->new}' || substr($column, " . (mb_strlen($this->old) + 1) . ") WHERE $column LIKE '{$this->old}%'");
                        }
                        $other->exec('COMMIT');
                    }
                    $other->close();
                }

                return $standing;
            }
        };

        $this->claims(listed: true, storedPaths: $rename)->follow($new, $new . '/Season 01/b.mkv', self::NOW);

        self::assertSame([$new], $this->titlePaths());
        self::assertSame(1, $this->db()->querySingle("SELECT locked FROM nfo_files WHERE file_path = '$new/tvshow.nfo'"));
    }

    /** A folder that already holds a file of the library is left to the next scan, so no path gets two live rows. */
    public function testATitleDoesNotFollowToAFolderThatHoldsAFileOfTheLibrary(): void
    {
        $old = $this->root . '/Series/ANIME/11eyes (2009) {tvdb-117851}';
        $new = $this->root . '/Series/ANIME/11eyes (2009) {tvdb-117851} {tmdb-5}';
        mkdir($new);
        $this->heldTitle($old, MediaKind::Series);
        $this->db()->exec("INSERT INTO media_files (file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ('$new/a.srt', 'a.srt', 'srt', 1, 1, '" . self::NOW . "')");

        self::assertFalse($this->claims(listed: true)->follow($new, $new . '/a.mkv', self::NOW));
        self::assertSame([$old], $this->titlePaths());
    }

    /** A title whose media manager does not list it at the new folder follows nothing. */
    public function testATitleItsMediaManagerDoesNotListThereDoesNotFollow(): void
    {
        $old = $this->root . '/Series/ANIME/11eyes (2009) {tvdb-117851}';
        $this->heldTitle($old, MediaKind::Series);

        self::assertFalse($this->claims(listed: false)->follow($this->root . '/Series/ANIME-DUB/11eyes (2009) {tvdb-117851}', $old . '/a.mkv', self::NOW));
        self::assertSame([$old], $this->titlePaths());
    }

    /** A folder with no id in its name finds the title by its folder name. */
    public function testAFolderWithNoIdFindsTheTitleByItsFolderName(): void
    {
        $old = $this->root . '/Series/ANIME/Plain Show (2020)';
        $new = $this->root . '/Series/ANIME-DUB/Plain Show (2020)';
        $oldId = $this->heldTitle($old, MediaKind::Series);
        $this->heldTitle($this->root . '/Series/ANIME/Another Show (2020)', MediaKind::Series);

        $moved = $this->claims(listed: true)->claim([$new => $new . '/file.mkv'], self::NOW);

        self::assertSame([$new => $oldId], $moved);
        self::assertSame([[$old, $new]], $this->asked, 'A title of another name is no candidate.');
    }

    /** An album carries no id in its name, so it is found by its artist and album folder names. */
    public function testAnAlbumMovedWithItsArtistFolderKeepsItsTitleWhenLidarrListsItThere(): void
    {
        $old = $this->root . '/Music-A/Some Artist/Greatest Hits (2001)';
        $new = $this->root . '/Music-B/Some Artist/Greatest Hits (2001)';
        $oldId = $this->heldTitle($old, MediaKind::Music);
        $this->heldTitle($this->root . '/Music-A/Other Artist/Greatest Hits (2001)', MediaKind::Music);

        $moved = $this->claims(listed: true)->claim([$new => $new . '/file.flac'], self::NOW);

        self::assertSame([$new => $oldId], $moved);
        self::assertSame([[$old, $new]], $this->asked, 'An album of another artist under the same name is no candidate.');
    }

    /**
     * In a music library one folder deep an album sits right under the library folder, so its
     * name is its own folder's, and the library folder is the parent that must answer.
     */
    public function testAnAlbumMovedBetweenTwoLibrariesOneFolderDeepKeepsItsTitle(): void
    {
        $old = $this->root . '/Albums-A/Greatest Hits (2001)';
        $new = $this->root . '/Albums-B/Greatest Hits (2001)';
        $oldId = $this->heldTitle($old, MediaKind::Music);

        $moved = $this->claims(listed: true)->claim([$new => $new . '/file.flac'], self::NOW);

        self::assertSame([[$old, $new]], $this->asked, 'The album is a candidate by its own folder name.');
        self::assertSame([$new => $oldId], $moved);
    }

    /** An album whose folder is still on disk is never asked about. */
    public function testAnAlbumStillOnDiskIsNeverAsked(): void
    {
        $old = $this->root . '/Music-A/Kept Artist/Kept Album';
        $new = $this->root . '/Music-B/Kept Artist/Kept Album';
        $this->heldTitle($old, MediaKind::Music);

        self::assertSame([], $this->claims(listed: true)->claim([$new => $new . '/file.flac'], self::NOW));
        self::assertSame([], $this->asked);
    }

    public function testATitleItsMediaManagerDoesNotListAtTheNewFolderStays(): void
    {
        $old = $this->root . '/Series/ANIME/11eyes (2009) {tvdb-117851}';
        $new = $this->root . '/Series/ANIME-DUB/11eyes (2009) {tvdb-117851}';
        $this->heldTitle($old, MediaKind::Series);

        $moved = $this->claims(listed: false)->claim([$new => $new . '/file.mkv'], self::NOW);

        self::assertSame([], $moved);
        self::assertContains($old, $this->titlePaths());
    }

    /** Only a candidate whose folder is gone costs a request, and one still on disk stays. */
    public function testATitleWhoseFolderIsStillOnDiskIsNeverAsked(): void
    {
        $old = $this->root . '/Series/ANIME/Other Show (2020) {tvdb-1}';
        $new = $this->root . '/Series/ANIME-DUB/Other Show (2020) {tvdb-1}';
        $this->heldTitle($old, MediaKind::Series);

        $moved = $this->claims(listed: true)->claim([$new => $new . '/file.mkv'], self::NOW);

        self::assertSame([], $moved);
        self::assertSame([], $this->asked);
    }

    /** A title no media manager row holds has no id to ask by, so the folder rule decides it. */
    public function testATitleWithNoMediaManagerRowIsNoCandidate(): void
    {
        $old = $this->root . '/Series/ANIME/11eyes (2009) {tvdb-117851}';
        $new = $this->root . '/Series/ANIME-DUB/11eyes Renamed (2009) {tvdb-117851}';
        self::assertSucceeded($this->repository()->createTitle($this->metadata($old, MediaKind::Series), self::NOW));

        self::assertSame([], $this->claims(listed: true)->claim([$new => $new . '/file.mkv'], self::NOW));
        self::assertSame([], $this->asked);
    }

    /** Two gone titles listed at one folder could each be the one that moved, so neither moves. */
    public function testTwoGoneTitlesListedAtOneFolderMoveNeither(): void
    {
        $first = $this->root . '/Series/ANIME/11eyes (2009) {tvdb-117851}';
        $second = $this->root . '/Series/ANIME/11eyes copy (2009) {tvdb-117851}';
        $new = $this->root . '/Series/ANIME-DUB/11eyes (2009) {tvdb-117851}';
        $this->heldTitle($first, MediaKind::Series);
        $this->heldTitle($second, MediaKind::Series);

        $moved = $this->claims(listed: true)->claim([$new => $new . '/file.mkv'], self::NOW);

        self::assertSame([], $moved);
        self::assertCount(2, $this->asked);
        self::assertContains($first, $this->titlePaths());
        self::assertContains($second, $this->titlePaths());
    }

    /** A folder no media manager serves asks nothing. */
    public function testAFolderNoMediaManagerServesIsLeftToTheFolderRule(): void
    {
        $old = $this->root . '/Series/ANIME/11eyes (2009) {tvdb-117851}';
        $new = $this->root . '/Series/ANIME-DUB/11eyes Renamed (2009) {tvdb-117851}';
        $this->heldTitle($old, MediaKind::Series);

        $moved = $this->claims(listed: true, served: false)->claim([$new => $new . '/file.mkv'], self::NOW);

        self::assertSame([], $moved);
        self::assertSame([], $this->asked);
    }

    /** A folder a title already holds is no new folder, so nothing is asked about it. */
    public function testAFolderATitleAlreadyHoldsClaimsNothing(): void
    {
        $old = $this->root . '/Series/ANIME/11eyes (2009) {tvdb-117851}';
        $new = $this->root . '/Series/ANIME-DUB/11eyes Renamed (2009) {tvdb-117851}';
        $this->heldTitle($old, MediaKind::Series);
        $this->heldTitle($new, MediaKind::Series);

        self::assertSame([], $this->claims(listed: true)->claim([$new => $new . '/file.mkv'], self::NOW));
        self::assertSame([], $this->asked);
    }

    private function claims(bool $listed, bool $served = true, ?MediaLocationMoveRepository $storedPaths = null): MovedTitleClaims
    {
        $listing = self::createStub(MediaManagerTitleListing::class);
        $listing->method('listsTitleAt')->willReturnCallback(function (string $titlePath, string $folder) use ($listed): Result {
            $this->asked[] = [$titlePath, $folder];
            return Result::successWithBool($listed, 'Read.', LogLevel::Debug);
        });
        $contexts = self::createStub(MediaManagerPathContexts::class);
        $contexts->method('contextFor')->willReturnCallback(static fn(string $path): ?MediaManagerPathContext => $served
            ? new MediaManagerPathContext(self::isMusic($path) ? 'lidarr' : 'sonarr', '', true)
            : null);
        $parser = self::createStub(TitleMetadataParser::class);
        $parser->method('parse')->willReturnCallback(fn(string $titlePath): TitleMetadata => $this->metadata(
            $titlePath,
            self::isMusic($titlePath) ? MediaKind::Music : MediaKind::Series,
        ));
        $logger = self::createStub(LoggerInterface::class);

        return new MovedTitleClaims(
            $this->repository(),
            $parser,
            new MediaManagerPathRouter($contexts, $logger),
            new MediaManagerTitleListings(['sonarr' => $listing, 'lidarr' => $listing]),
            new MediaWriteTransaction($this->main(), $logger, new SqliteRunnerFactory()),
            new ResultHandler($logger),
            $logger,
            new TitleFolderName(FixedLibraryRegistry::withPaths([
                new LibraryPath($this->root . '/Series/ANIME', 'series', 1, null, false),
                new LibraryPath($this->root . '/Series/ANIME-DUB', 'series', 1, null, false),
                new LibraryPath($this->root . '/Music-A', 'music', 2, null, false),
                new LibraryPath($this->root . '/Music-B', 'music', 2, null, false),
                new LibraryPath($this->root . '/Albums-A', 'music', 1, null, false),
                new LibraryPath($this->root . '/Albums-B', 'music', 1, null, false),
            ])),
            new ShortenedFileNameRepository($this->main(), $logger, new SqliteRunnerFactory()),
            $storedPaths ?? new MediaLocationMoveRepository($this->main(), $logger, new SqliteRunnerFactory()),
        );
    }

    private static function isMusic(string $path): bool
    {
        return str_contains($path, '/Music-') || str_contains($path, '/Albums-');
    }

    private function heldTitle(string $titlePath, MediaKind $kind): int
    {
        $id = self::assertSucceeded($this->repository()->createTitle($this->metadata($titlePath, $kind), self::NOW));
        $this->db()->exec(sprintf(
            "INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at) VALUES (%d, 1, '%s', '%d', '%s', '%s')",
            $id,
            $kind === MediaKind::Music ? 'lidarr' : 'sonarr',
            $id + 100,
            self::NOW,
            self::NOW,
        ));

        return $id;
    }

    private function metadata(string $titlePath, MediaKind $kind): TitleMetadata
    {
        $ids = FolderIdParser::parse($titlePath);

        return new TitleMetadata($titlePath, basename($titlePath), 2009, $ids['tvdb'], $ids['tmdb'], $kind->titleKind());
    }

    /** @return list<string> */
    private function titlePaths(): array
    {
        $paths = [];
        $rows = $this->db()->query('SELECT title_path FROM media_titles ORDER BY id');
        self::assertNotFalse($rows);
        while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
            $paths[] = RowCast::string($row['title_path'] ?? null);
        }
        $rows->finalize();

        return $paths;
    }

    /** @return list<array{int, string, int, int}> each folder row's title, old folder, actor, and run */
    private function folderEvents(): array
    {
        $events = [];
        $rows = $this->db()->query('SELECT media_title_id, value, actor, job_id FROM media_title_events WHERE action = 1 ORDER BY id');
        self::assertNotFalse($rows);
        while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
            $events[] = [RowCast::int($row['media_title_id'] ?? null), RowCast::string($row['value'] ?? null), RowCast::int($row['actor'] ?? null), RowCast::int($row['job_id'] ?? null)];
        }
        $rows->finalize();

        return $events;
    }

    private function repository(): MediaIdentityRepository
    {
        return new MediaIdentityRepository($this->main(), self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
    }

    private function db(): \App\Core\Database\SqliteConnection
    {
        return $this->main()->getDb();
    }

    private function main(): MainDatabase
    {
        if ($this->main === null) {
            $config = self::createStub(Config::class);
            $config->method('getDbDir')->willReturn($this->dbDir);
            $this->main = new MainDatabase(new SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        }

        return $this->main;
    }

    private function runMigration(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        (new SchemaMigrator(
            new SystemMonotonicClock(),
            $this->main(),
            $logger,
            new RuntimeDatabase($logger, $this->dbDir),
            new CacheSchema($logger),
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
    }
}
