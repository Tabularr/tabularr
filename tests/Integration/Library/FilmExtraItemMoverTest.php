<?php

declare(strict_types=1);

namespace Tests\Integration\Library;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\FilePlace;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MediaItemKind;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Scanner\FilmFileRoleParser;
use App\Library\Services\FilmExtraItemMover;
use App\Library\ValueObjects\TitleMetadata;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Re-read Names moves the extras a movie library indexed before extras had items onto their
 * own, each with its replaced versions and its companions, and leaves the film, its versions
 * and its disc tree on the title item.
 *
 * It runs against a migrated database, since the move is a sequence of reads and relinks
 * whose correctness is the rows they leave. See docs/MEDIA_IDENTITY.md "Film extras".
 */
final class FilmExtraItemMoverTest extends TestCase
{
    use \Tests\Support\AssertsResults;
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $root;
    private string $now = '2026-10-29 10:00:00';
    private ?MainDatabase $mainDatabase = null;
    private MediaKind $kind = MediaKind::Movie;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('film-extra-mover');
        $this->root = str_replace('\\', '/', $this->tempDir) . '/Movies';
        $this->runMigration();
    }

    protected function tearDown(): void
    {
        $this->mainDatabase?->close();
        $this->mainDatabase = null;
    }

    public function testEachExtraMovesWithItsHistoryAndTheFilmStays(): void
    {
        $title = $this->root . '/Metropolis (1927)';
        $titleId = $this->title($title);
        // Each file on a line of its own, as the schema step V358 leaves a film whose extras sat on
        // the film's line, and each side file on a line that names its video.
        $titleItem = self::assertSucceeded($this->identity()->lineOf(FilePlace::unidentified($titleId), $this->now));
        $trailerLine = self::assertSucceeded($this->identity()->lineOf(FilePlace::unidentified($titleId), $this->now));
        $teaserLine = self::assertSucceeded($this->identity()->lineOf(FilePlace::unidentified($titleId), $this->now));
        $clipLine = self::assertSucceeded($this->identity()->lineOf(FilePlace::unidentified($titleId), $this->now));
        $film = $this->file($titleItem, $title . '/Metropolis (1927).mkv');
        $filmSidecarLine = self::assertSucceeded($this->identity()->lineOf(FilePlace::besideVideo($titleId, $titleItem), $this->now));
        $filmSidecar = $this->file($filmSidecarLine, $title . '/Metropolis (1927).en.srt');
        $oldTrailer = $this->file($trailerLine, $title . '/Metropolis (1927)-trailer.mkv', false);
        $trailer = $this->file($trailerLine, $title . '/Metropolis (1927)-trailer.mkv');
        $trailerSidecarLine = self::assertSucceeded($this->identity()->lineOf(FilePlace::besideVideo($titleId, $trailerLine), $this->now));
        $trailerSidecar = $this->file($trailerSidecarLine, $title . '/Metropolis (1927)-trailer.en.srt');
        $beforeRename = $this->file($teaserLine, $title . '/Teaser.mkv', false);
        $teaser = $this->file($teaserLine, $title . '/Trailers/Teaser.mkv');
        $this->hop($beforeRename, $teaser);
        $clip = $this->file($clipLine, $title . '/BDMV/STREAM/00800.m2ts');

        $counts = self::assertSucceeded($this->mover()->moveUnder([$this->root]));

        self::assertSame(['extras' => 2, 'moved' => 4, 'failed' => 0], $counts);
        self::assertSame($titleItem, $this->itemOf($film));
        self::assertSame($filmSidecarLine, $this->itemOf($filmSidecar));
        self::assertSame($clipLine, $this->itemOf($clip));
        $trailerItem = $this->itemOf($trailer);
        self::assertSame(MediaItemKind::EXTRA, $this->kindOf($trailerItem));
        self::assertSame($trailerItem, $this->itemOf($oldTrailer), 'A replaced version moves with its extra.');
        self::assertSame($trailerSidecarLine, $this->itemOf($trailerSidecar), 'The subtitle keeps its own line.');
        self::assertSame($trailerItem, Cast::toInt($this->mainDatabase()->getDb()->querySingle('SELECT video_item_id FROM media_items WHERE id = ' . $trailerSidecarLine)), 'The subtitle\'s line follows its video.');
        $teaserItem = $this->itemOf($teaser);
        self::assertNotSame($trailerItem, $teaserItem);
        self::assertSame($teaserItem, $this->itemOf($beforeRename), 'A renamed extra\'s old row follows its chain.');
    }

    /** A second run finds nothing, and an extra a scan already gave an item pulls its history after it. */
    public function testItIsIdempotentAndCompletesAnExtraTheScanMoved(): void
    {
        $title = $this->root . '/Nosferatu (1922)';
        $titleId = $this->title($title);
        $titleItem = self::assertSucceeded($this->identity()->lineOf(FilePlace::unidentified($titleId), $this->now));
        $extraItem = self::assertSucceeded($this->identity()->lineOf(FilePlace::extra($titleId, 'featurettes/the restoration'), $this->now));
        $oldVersion = $this->file($titleItem, $title . '/Featurettes/The Restoration.mkv', false);
        $current = $this->file($extraItem, $title . '/Featurettes/The Restoration.mkv');

        self::assertSame(['extras' => 1, 'moved' => 1, 'failed' => 0], self::assertSucceeded($this->mover()->moveUnder([$this->root])));
        self::assertSame(['extras' => 0, 'moved' => 0, 'failed' => 0], self::assertSucceeded($this->mover()->moveUnder([$this->root])));
        self::assertSame($extraItem, $this->itemOf($oldVersion));
        self::assertSame($extraItem, $this->itemOf($current));
    }

    /**
     * Two copies of one trailer on the film's item are two files, so each takes a line of the one
     * extra, and the old version a rename left goes with the copy its chain leads to.
     */
    public function testTwoCopiesOfOneExtraTakeTwoLinesOfTheOneExtra(): void
    {
        $title = $this->root . '/Metropolis (1927)';
        $titleId = $this->title($title);
        $titleItem = self::assertSucceeded($this->identity()->lineOf(FilePlace::unidentified($titleId), $this->now));
        $mkv = $this->file($titleItem, $title . '/Trailers/Teaser.mkv');
        $beforeRename = $this->file($titleItem, $title . '/Teaser.mp4', false);
        $mp4 = $this->file($titleItem, $title . '/Trailers/Teaser.mp4');
        $this->hop($beforeRename, $mp4);

        self::assertSame(['extras' => 1, 'moved' => 3, 'failed' => 0], self::assertSucceeded($this->mover()->moveUnder([$this->root])));

        self::assertNotSame($this->itemOf($mkv), $this->itemOf($mp4), 'Each copy has a line of its own.');
        self::assertSame($this->itemOf($mp4), $this->itemOf($beforeRename));
        self::assertSame($this->extraOf($this->itemOf($mkv)), $this->extraOf($this->itemOf($mp4)), 'Both lines are of the one extra.');
    }

    public function testASeriesLibraryIsLeftAlone(): void
    {
        $this->kind = MediaKind::Series;
        $title = $this->root . '/Show';
        $titleItem = self::assertSucceeded($this->identity()->lineOf(FilePlace::unidentified($this->title($title)), $this->now));
        $featurette = $this->file($titleItem, $title . '/Featurettes/Making Of.mkv');

        self::assertSame(['extras' => 0, 'moved' => 0, 'failed' => 0], self::assertSucceeded($this->mover()->moveUnder([$this->root])));
        self::assertSame($titleItem, $this->itemOf($featurette));
    }

    public function testTheSentenceAgreesWithItsCount(): void
    {
        self::assertSame('', FilmExtraItemMover::sentence(['extras' => 0, 'moved' => 0]));
        self::assertSame('Gave 1 film extra an item of its own, moving 2 files.', FilmExtraItemMover::sentence(['extras' => 1, 'moved' => 2]));
        self::assertSame('Gave 7 film extras items of their own, moving 7 files.', FilmExtraItemMover::sentence(['extras' => 7, 'moved' => 7]));
    }

    private function mover(): FilmExtraItemMover
    {
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        $main = $this->mainDatabase();
        $transaction = new MediaWriteTransaction($main, $logger, $factory);
        $classifier = self::createStub(MediaTypeClassifier::class);
        $classifier->method('getMediaKind')->willReturn($this->kind);

        return new FilmExtraItemMover(
            new MediaFileScopeRepository($main, $logger, $factory),
            new MediaFileEventRepository($main, $factory, $logger),
            new MediaFileLifecycleRepository($main, $logger, $factory, $transaction, new MediaFileRepository($main, $logger, $factory)),
            $this->identity(),
            $classifier,
            new FilmFileRoleParser(),
            $transaction,
            new ResultHandler($logger),
            $logger,
        );
    }

    private function identity(): MediaIdentityRepository
    {
        return new MediaIdentityRepository($this->mainDatabase(), self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
    }

    private function title(string $titlePath): int
    {
        return self::assertSucceeded($this->identity()->createTitle(
            new TitleMetadata($titlePath, basename($titlePath), null, null, null, 'movie'),
            $this->now,
        ));
    }

    private function file(int $itemId, string $path, bool $live = true): int
    {
        $statement = $this->mainDatabase()->getDb()->prepare(
            'INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, deleted_at, deleted_reason, created_at)
             VALUES (:item, :path, :name, :extension, 1, 1, :deleted_at, :reason, :now)',
        );
        self::assertNotFalse($statement);
        $statement->bindValue(':item', $itemId, SQLITE3_INTEGER);
        $statement->bindValue(':path', $path, SQLITE3_TEXT);
        $statement->bindValue(':name', basename($path), SQLITE3_TEXT);
        $statement->bindValue(':extension', strtolower(pathinfo($path, PATHINFO_EXTENSION)), SQLITE3_TEXT);
        $statement->bindValue(':deleted_at', $live ? null : $this->now, $live ? SQLITE3_NULL : SQLITE3_TEXT);
        $statement->bindValue(':reason', $live ? null : 'replaced', $live ? SQLITE3_NULL : SQLITE3_TEXT);
        $statement->bindValue(':now', $this->now, SQLITE3_TEXT);
        self::assertNotFalse($statement->execute());
        $statement->close();

        return (int) $this->mainDatabase()->getDb()->lastInsertRowID();
    }

    private function hop(int $from, int $to): void
    {
        self::assertTrue($this->mainDatabase()->getDb()->exec(
            "INSERT INTO media_file_events (media_file_id, new_media_file_id, kind) VALUES ({$from}, {$to}, 'renamed')",
        ));
    }

    private function itemOf(int $fileId): int
    {
        return Cast::toInt($this->mainDatabase()->getDb()->querySingle('SELECT media_item_id FROM media_files WHERE id = ' . $fileId));
    }

    private function extraOf(int $itemId): int
    {
        return Cast::toInt($this->mainDatabase()->getDb()->querySingle('SELECT media_title_extra_id FROM media_items WHERE id = ' . $itemId));
    }

    private function kindOf(int $itemId): string
    {
        return Cast::toString($this->mainDatabase()->getDb()->querySingle('SELECT kind FROM media_items WHERE id = ' . $itemId));
    }

    private function mainDatabase(): MainDatabase
    {
        if ($this->mainDatabase === null) {
            $config = self::createStub(Config::class);
            $config->method('getDbDir')->willReturn($this->tempDir);
            $this->mainDatabase = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        }

        return $this->mainDatabase;
    }

    private function runMigration(): void
    {
        $runtimeDb = self::createStub(RuntimeDatabase::class);
        $runtimeDb->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        (new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->mainDatabase(),
            self::createStub(LoggerInterface::class),
            $runtimeDb,
            $cacheDb,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
    }
}
