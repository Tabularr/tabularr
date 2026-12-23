<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Factories\EpisodeParserFactory;
use App\Library\Factories\LibraryOptionsFactory;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Identity\EntryPartStacks;
use App\Library\Identity\FilePlace;
use App\Library\Identity\FilmPartStacks;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MediaItemIdentityResolver;
use App\Library\Identity\PartsReadAgain;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\CompanionItemReclaimer;
use App\Library\Scanner\FilmFileRoleParser;
use App\Library\Scanner\MediaKindEntryParsers;
use App\Library\Scanner\MediaPartParser;
use App\Library\Scanner\SeriesEntryParser;
use App\Library\ValueObjects\LibraryScanOptions;
use App\Library\ValueObjects\TitleMetadata;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The companion pass reads a companion's part as the scan does and only ever finds an item.
 *
 * It asked for part 1 of every companion. On a large library's first scan a part 2 subtitle on a
 * part 2 title item stayed there, and the pass minted an empty part 1 title item for it. The
 * part is the one the folder's stack gives the video whose name the subtitle extends.
 */
final class CompanionReclaimFindsThePartTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private const string TITLE = '/lib/Series/Show';
    private const string SEASON = self::TITLE . '/Season 01';
    private const string NOW = '2026-11-15 08:08:56';

    private string $tempDir = '';
    private ?MainDatabase $mainDatabase = null;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('companion-part');
        $this->migrate();
    }

    protected function tearDown(): void
    {
        $this->mainDatabase?->close();
        $this->mainDatabase = null;
    }

    /**
     * Title 31644's shape: the subtitle's line names no video and holds part 2 of nothing. Its lone
     * `pt2` video is the whole episode, so the subtitle's line names that video and the pass creates
     * nothing.
     */
    public function testASubtitleOfALoneSplitNamedVideoGoesWithItAndNothingIsCreated(): void
    {
        $titleId = $this->title();
        $resolver = $this->resolver();
        $subtitleItem = self::assertSucceeded($this->identity()->lineOf(FilePlace::sideFile($titleId, [], 2), self::NOW));
        $episodeItem = $this->arrive($resolver, $titleId, 'Show - S01E11 - pt2.mkv');
        $itemsBefore = $this->itemCount();

        $moves = $this->reclaim($resolver, $titleId, self::SEASON . '/Show - S01E11 - pt2.en.srt', $subtitleItem);

        self::assertSame([], $moves, 'The subtitle keeps its own line.');
        self::assertSame([$episodeItem, 1], $this->videoAndPartOf($subtitleItem));
        self::assertSame($itemsBefore, $this->itemCount(), 'the pass created no line');
    }

    /** With both parts' videos indexed, a `pt2` subtitle goes with part 2 and never with part 1. */
    public function testAPartTwoSubtitleNeverGoesWithPartOne(): void
    {
        $titleId = $this->title();
        $resolver = $this->resolver();
        $subtitleItem = self::assertSucceeded($this->identity()->lineOf(FilePlace::sideFile($titleId, [], 2), self::NOW));
        $partOne = $this->arrive($resolver, $titleId, 'Show - S01E11 - pt1.mkv');
        $partTwo = $this->arrive($resolver, $titleId, 'Show - S01E11 - pt2.mkv');
        self::assertNotSame($partOne, $partTwo);

        $moves = $this->reclaim($resolver, $titleId, self::SEASON . '/Show - S01E11 - pt2.en.srt', $subtitleItem);

        self::assertSame([], $moves);
        self::assertSame([$partTwo, 2], $this->videoAndPartOf($subtitleItem));
    }

    /** Resolves an S01E11 video as the scan does, records it, and returns its item. */
    private function arrive(MediaItemIdentityResolver $resolver, int $titleId, string $name): int
    {
        $filePath = self::SEASON . '/' . $name;
        $itemId = $resolver->resolveItemIdForEntries($titleId, MediaKind::Series, 1, [11], self::NOW, 'mkv', [], $filePath, self::TITLE);
        self::assertGreaterThan(0, $itemId);
        $this->fileRow($filePath, $itemId);

        return $itemId;
    }

    /** Records a file of line `$itemId` and returns the ID of its row. */
    private function fileRow(string $filePath, int $itemId): int
    {
        $insert = $this->mainDatabase()->getDb()->prepare('INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (:item, :path, :name, :ext, 1, 1, :now) RETURNING id');
        self::assertNotFalse($insert);
        $insert->bindValue(':item', $itemId, SQLITE3_INTEGER);
        $insert->bindValue(':path', $filePath, SQLITE3_TEXT);
        $insert->bindValue(':name', basename($filePath), SQLITE3_TEXT);
        $insert->bindValue(':ext', pathinfo($filePath, PATHINFO_EXTENSION), SQLITE3_TEXT);
        $insert->bindValue(':now', self::NOW, SQLITE3_TEXT);
        $row = $insert->execute();
        self::assertNotFalse($row);
        $id = $row->fetchArray(SQLITE3_ASSOC);

        return is_array($id) ? RowCast::int($id['id'] ?? null) : 0;
    }

    /**
     * Runs the real pass over one candidate on `$itemId` and returns each move it wrote.
     *
     * @return list<array{int, int}>
     */
    private function reclaim(MediaItemIdentityResolver $resolver, int $titleId, string $subtitlePath, int $itemId): array
    {
        $fileId = $this->fileRow($subtitlePath, $itemId);
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findLiveSideFilesWithoutVideo')->willReturn(Result::successWithArray([
            $titleId => [['id' => $fileId, 'file_path' => $subtitlePath, 'media_item_id' => $itemId]],
        ]));
        $moves = [];
        $lifecycle = self::createStub(MediaFileLifecycleRepository::class);
        $lifecycle->method('relinkMediaFileItem')->willReturnCallback(static function (int $fileId, int $toItemId) use (&$moves): Result {
            $moves[] = [$fileId, $toItemId];

            return Result::successWithInt(1);
        });

        self::assertSucceeded(
            (new CompanionItemReclaimer($files, $lifecycle, $this->identity(), $resolver, self::createStub(LoggerInterface::class), new \Tests\Support\Identity\CueSheetsReadNothing()))
                ->reclaim([self::TITLE]),
        );

        return $moves;
    }

    private function title(): int
    {
        return self::assertSucceeded($this->identity()->createTitle(
            new TitleMetadata(self::TITLE, 'Show', null, null, null, null),
            self::NOW,
        ));
    }

    /** @return array{int, int} The video line that line `$lineId` names, and its part. */
    private function videoAndPartOf(int $lineId): array
    {
        $row = $this->mainDatabase()->getDb()->querySingle('SELECT video_item_id, part_number FROM media_items WHERE id = ' . $lineId, true);

        return is_array($row) ? [RowCast::int($row['video_item_id'] ?? null), RowCast::int($row['part_number'] ?? null)] : [0, 0];
    }

    private function itemCount(): int
    {
        $row = $this->mainDatabase()->getDb()->querySingle('SELECT count(*) AS n FROM media_items', true);

        return is_array($row) ? RowCast::int($row['n'] ?? null) : -1;
    }

    private function identity(): MediaIdentityRepository
    {
        return new MediaIdentityRepository($this->mainDatabase(), self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
    }

    private function resolver(): MediaItemIdentityResolver
    {
        $logger = self::createStub(LoggerInterface::class);
        $registry = self::createStub(LibraryRegistry::class);
        $registry->method('getMediaKindForPath')->willReturn(MediaKind::Series);
        $options = self::createStub(LibraryOptionsFactory::class);
        $options->method('create')->willReturn(new LibraryScanOptions('/S(?P<season>\d{1,4})E(?P<start>\d{1,4})-E(?P<end>\d{1,4})/i'));

        return new MediaItemIdentityResolver(
            $this->identity(),
            new MediaTypeClassifier($registry),
            new MediaKindEntryParsers(new SeriesEntryParser(new EpisodeParserFactory($logger), $options, self::createStub(LibraryRegistry::class), self::createStub(TitlePathResolver::class), $logger)),
            new FilmFileRoleParser(),
            new FilmPartStacks($this->identity(), new FilmFileRoleParser(), new MediaPartParser(), new PartsReadAgain($this->identity(), new MediaPartParser(), $logger), $logger),
            new EntryPartStacks($this->identity(), new MediaPartParser(), new PartsReadAgain($this->identity(), new MediaPartParser(), $logger), $logger),
            $logger,
        );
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

    private function migrate(): void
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
