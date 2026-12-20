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
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\FilePlace;
use App\Library\Identity\FilmPartStacks;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\PartsReadAgain;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Scanner\FilmFileRoleParser;
use App\Library\Scanner\MediaPartParser;
use App\Library\Services\FilmPartRenumberer;
use App\Library\ValueObjects\TitleMetadata;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Re-read Names renumbers each film the old parser put on a part it does not stack to, in
 * place so its history keeps its item id, and leaves a real stack as it is.
 *
 * It runs against a migrated database, since the renumbering is the rows it leaves. See
 * docs/MEDIA_IDENTITY.md "Split files".
 */
final class FilmPartRenumbererTest extends TestCase
{
    use \Tests\Support\AssertsResults;
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $root;
    private string $now = '2026-10-29 10:00:00';
    private ?MainDatabase $mainDatabase = null;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('film-part-renumberer');
        $this->root = str_replace('\\', '/', $this->tempDir) . '/Movies';
        $this->runMigration();
    }

    protected function tearDown(): void
    {
        $this->mainDatabase?->close();
        $this->mainDatabase = null;
    }

    /** The reference library's 35 films: a lone `Part 2` on a part-2 item, with its history. */
    public function testALoneFilmNamedPartTwoIsRenumberedInPlace(): void
    {
        $title = $this->root . '/Kizumonogatari Part 2 Nekketsu (2016)';
        $titleId = $this->title($title);
        $item = self::assertSucceeded($this->identity()->lineOf(FilePlace::unidentified($titleId, 2), $this->now));
        $replaced = $this->file($item, $title . '/Kizumonogatari Part 2 Nekketsu (2016) [x264].mkv', false);
        $film = $this->file($item, $title . '/Kizumonogatari Part 2 Nekketsu (2016) [x265].mkv');
        $nfo = $this->file($item, $title . '/Kizumonogatari Part 2 Nekketsu (2016) [x265].nfo');

        self::assertSame(['items' => 1, 'failed' => 0], self::assertSucceeded($this->renumberer()->renumberUnder([$this->root])));

        self::assertSame(1, $this->partOf($item));
        self::assertSame([$item, $item, $item], [$this->itemOf($replaced), $this->itemOf($film), $this->itemOf($nfo)]);
        self::assertSame(['items' => 0, 'failed' => 0], self::assertSucceeded($this->renumberer()->renumberUnder([$this->root])), 'A second run finds nothing.');
    }

    /** The film keeps its own line, which takes the part it is, though the title has another line of part 1. */
    public function testAWrongPartIsCorrectedOnTheFilmsOwnLine(): void
    {
        $title = $this->root . '/Fright Night Part 2 (1988)';
        $titleId = $this->title($title);
        $first = self::assertSucceeded($this->identity()->lineOf(FilePlace::unidentified($titleId), $this->now));
        $poster = $this->file($first, $title . '/poster.jpg');
        $wrong = self::assertSucceeded($this->identity()->lineOf(FilePlace::unidentified($titleId, 2), $this->now));
        $replaced = $this->file($wrong, $title . '/Fright Night Part 2 (1988).avi', false);
        $film = $this->file($wrong, $title . '/Fright Night Part 2 (1988).mkv');

        self::assertSame(['items' => 1, 'failed' => 0], self::assertSucceeded($this->renumberer()->renumberUnder([$this->root])));

        self::assertSame([$first, $wrong, $wrong], [$this->itemOf($poster), $this->itemOf($replaced), $this->itemOf($film)]);
        self::assertSame(1, $this->partOf($wrong));
    }

    public function testARealStackKeepsItsParts(): void
    {
        $title = $this->root . '/Grand BINIverse';
        $titleId = $this->title($title);
        $two = self::assertSucceeded($this->identity()->lineOf(FilePlace::unidentified($titleId, 2), $this->now));
        $three = self::assertSucceeded($this->identity()->lineOf(FilePlace::unidentified($titleId, 3), $this->now));
        $this->file($two, $title . '/Grand BINIverse [WEBDL-1080p] -RSG-part2.mkv');
        $this->file($three, $title . '/Grand BINIverse [WEBDL-1080p] -RSG-part3.mkv');

        self::assertSame(['items' => 0, 'failed' => 0], self::assertSucceeded($this->renumberer()->renumberUnder([$this->root])));
        self::assertSame([2, 3], [$this->partOf($two), $this->partOf($three)]);
    }

    private function renumberer(): FilmPartRenumberer
    {
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        $main = $this->mainDatabase();
        $classifier = self::createStub(MediaTypeClassifier::class);
        $classifier->method('getMediaKind')->willReturn(MediaKind::Movie);
        $parts = new MediaPartParser();

        return new FilmPartRenumberer(
            new MediaFileScopeRepository($main, $logger, $factory),
            $this->identity(),
            $classifier,
            $parts,
            new FilmPartStacks($this->identity(), new FilmFileRoleParser(), $parts, new PartsReadAgain($this->identity(), $parts, $logger), $logger),
            new MediaWriteTransaction($main, $logger, $factory),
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

    private function itemOf(int $fileId): int
    {
        return Cast::toInt($this->mainDatabase()->getDb()->querySingle('SELECT media_item_id FROM media_files WHERE id = ' . $fileId));
    }

    private function partOf(int $itemId): int
    {
        return Cast::toInt($this->mainDatabase()->getDb()->querySingle('SELECT part_number FROM media_items WHERE id = ' . $itemId));
    }

    private function mainDatabase(): MainDatabase
    {
        if ($this->mainDatabase === null) {
            $config = self::createStub(Config::class);
            $config->method('getDbDir')->willReturn($this->tempDir);
            $this->mainDatabase = new MainDatabase(new SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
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
            new SystemMonotonicClock(),
            $this->mainDatabase(),
            self::createStub(LoggerInterface::class),
            $runtimeDb,
            $cacheDb,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
    }
}
