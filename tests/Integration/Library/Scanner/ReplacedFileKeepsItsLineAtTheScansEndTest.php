<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Scanner;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Library\Files\LiveFileSnapshotRepository;
use App\Library\Scanner\LibraryScanner;
use App\Library\Scanner\LiveFileSnapshot;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanStart;
use App\MediaProcessing\Subtitles\Checks\SubtitleCheckKind;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;

use function DI\factory;

use Tests\Support\Library\EpisodeLibraryTest;

/**
 * A library scan gives a new version of an episode the line of the file it replaced when the old file
 * lies in a part of the title's folder the scan reads later, or in a part a scan narrowed to one folder
 * never reads, because the scan writes the new files of a title it has not read whole only after its
 * last piece. A copy beside a file that stays still starts a line of its own. The held videos are written
 * before the held side files, and a new file of a title the walk has read whole is written at once.
 *
 * The live file counts here make the scan split the series library into a piece for each folder of the
 * title's seasons, as it does for a folder that holds more files than one piece takes, so `Season 01` is
 * read before `Season 1`.
 */
final class ReplacedFileKeepsItsLineAtTheScansEndTest extends EpisodeLibraryTest
{
    private const string SUBTITLE = "1\n00:00:01,000 --> 00:00:02,000\nA line.\n";

    public function testANewVersionReadBeforeThePieceThatFindsTheOldFileGoneContinuesItsLine(): void
    {
        $this->write($this->season('Season 01') . '/Goedam - S01E03 - A.mkv', str_repeat('e', 4200));
        $old = $this->write($this->season('Season 1') . '/Goedam - S01E01 - 720p.mkv', str_repeat('a', 4000));
        $this->write($this->season . '/Goedam - S01E02 - A.mkv', str_repeat('b', 4100));
        $this->scanFolders([$this->series]);
        $line = $this->item('Goedam - S01E01 - 720p.mkv');
        $otherLine = $this->item('Goedam - S01E02 - A.mkv');

        self::assertTrue(unlink($old));
        $this->write($this->season('Season 01') . '/Goedam - S01E01 - 1080p.mkv', str_repeat('c', 5000));
        $this->write($this->season . '/Goedam - S01E02 - B.mkv', str_repeat('d', 5100));
        $this->scanFolders([$this->series]);

        $snapshots = $this->container()->get(LiveFileSnapshotRepository::class);
        self::assertInstanceOf(LiveFileSnapshotRepository::class, $snapshots);
        self::assertTrue(property_exists($snapshots, 'newVersionRowsAtTheLaterPiece'));
        self::assertSame([0, 0], $snapshots->newVersionRowsAtTheLaterPiece, 'The scans read Season 1 after Season 01, and the new version had no row while the second one read it.');
        self::assertSame($line, $this->item('Goedam - S01E01 - 1080p.mkv'), 'The new version continues the line of the file a later piece found gone.');
        self::assertSame($otherLine, $this->item('Goedam - S01E02 - A.mkv'), 'The copy that stays keeps its line.');
        self::assertNotSame($otherLine, $this->item('Goedam - S01E02 - B.mkv'), 'A second copy beside a file that stays starts a line of its own.');
        self::assertSame(0, $this->number("SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL AND filename = 'Goedam - S01E01 - 720p.mkv'"), 'The file the later piece found gone is marked gone.');
    }

    public function testANewVersionInTheFolderOfANarrowedScanContinuesTheLineOfAFileOutsideItThatIsGone(): void
    {
        $old = $this->write($this->season('Season 01') . '/Goedam - S01E01 - 720p.mkv', str_repeat('a', 4000));
        $this->write($this->season . '/Goedam - S01E02 - A.mkv', str_repeat('b', 4100));
        $this->scan();
        $line = $this->item('Goedam - S01E01 - 720p.mkv');
        $otherLine = $this->item('Goedam - S01E02 - A.mkv');

        self::assertTrue(unlink($old));
        $this->write($this->season('Season 1') . '/Goedam - S01E01 - 1080p.mkv', str_repeat('c', 5000));
        $this->write($this->season . '/Goedam - S01E02 - B.mkv', str_repeat('d', 5100));
        $this->scanFolders([$this->season]);

        self::assertSame($line, $this->item('Goedam - S01E01 - 1080p.mkv'), 'The new version continues the line of the file outside the scan that is gone from the disk.');
        self::assertSame($otherLine, $this->item('Goedam - S01E02 - A.mkv'), 'The copy outside the scan keeps its line.');
        self::assertNotSame($otherLine, $this->item('Goedam - S01E02 - B.mkv'), 'A second copy beside a file outside the scan that stays starts a line of its own.');
    }

    /**
     * A new file the scan holds until its last piece is written only where it still is then: one that was
     * deleted while a later piece was read gets no row, so the library never lists a file the disk does
     * not hold, and the file beside it that stays is untouched.
     */
    public function testAHeldFileThatIsGoneBeforeTheLastPieceGetsNoRow(): void
    {
        $this->write($this->season('Season 1') . '/Goedam - S01E01 - A.mkv', str_repeat('a', 4000));
        $this->write($this->season('Season 01') . '/Goedam - S01E09 - A.mkv', str_repeat('b', 4100));
        $this->scanFolders([$this->series]);

        $held = $this->write($this->season('Season 01') . '/Goedam - S01E02 - A.mkv', str_repeat('c', 4200));
        $snapshots = $this->container()->get(LiveFileSnapshotRepository::class);
        self::assertInstanceOf(LiveFileSnapshotRepository::class, $snapshots);
        self::assertTrue(property_exists($snapshots, 'atTheLaterPiece'));
        $snapshots->atTheLaterPiece = static function () use ($held): void {
            self::assertTrue(unlink($held));
        };
        $this->scanFolders([$this->series]);

        self::assertSame(0, $this->number("SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL AND filename = 'Goedam - S01E02 - A.mkv'"), 'The held file the disk no longer holds gets no row.');
        self::assertSame(1, $this->number("SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL AND filename = 'Goedam - S01E09 - A.mkv'"));
    }

    /**
     * A copy of an episode's video and subtitle that the scan holds until its last piece lists the
     * subtitle as checked when a person checked the same subtitle on the same video, because the held
     * videos are written before the held side files, so the subtitle finds its video when it arrives.
     */
    public function testAHeldCopyOfASubtitleCheckedOnItsVideoIsListedAsChecked(): void
    {
        $this->write($this->season('Season 1') . '/Goedam - S01E01 - A.mkv', str_repeat('a', 4000));
        $this->write($this->season('Season 01') . '/Goedam - S01E09 - A.mkv', str_repeat('b', 4100));
        $this->write($this->season('Season 1') . '/Goedam - S01E02 - A.mkv', str_repeat('c', 4200));
        $this->scanFolders([$this->series]);
        $this->write($this->season('Season 1') . '/Goedam - S01E02 - A.en.srt', self::SUBTITLE);
        $this->scanFolders([$this->series]);
        $checks = $this->container()->get(SubtitleChecks::class);
        self::assertInstanceOf(SubtitleChecks::class, $checks);
        $marked = $checks->markChecked([$this->number("SELECT id FROM media_new_subtitles WHERE media_file_id = " . $this->fileId('Goedam - S01E02 - A.en.srt'))], SubtitleCheckKind::Marked);
        self::assertSame(1, $marked->getValue(), $marked->getMessage());

        $this->write($this->season('Season 01') . '/Goedam - S01E02 - Copy.mkv', str_repeat('c', 4200));
        $this->write($this->season('Season 01') . '/Goedam - S01E02 - Copy.en.srt', self::SUBTITLE);
        $snapshots = $this->container()->get(LiveFileSnapshotRepository::class);
        self::assertInstanceOf(LiveFileSnapshotRepository::class, $snapshots);
        self::assertTrue(property_exists($snapshots, 'copyRowsAtTheLaterPiece'));
        $this->scanFolders([$this->series]);

        self::assertSame([0, 0, 0], $snapshots->copyRowsAtTheLaterPiece, 'The scans read Season 1 after Season 01, and the last one held the copy of the video until its last piece.');
        self::assertSame($this->item('Goedam - S01E02 - Copy.mkv'), $this->number("SELECT COALESCE(video_item_id, 0) FROM media_items WHERE id = " . $this->item('Goedam - S01E02 - Copy.en.srt')), 'The copy of the subtitle goes with the copy of the video.');
        self::assertSame(1, $this->number("SELECT COUNT(*) FROM media_new_subtitles WHERE checked_at IS NOT NULL AND media_file_id = " . $this->fileId('Goedam - S01E02 - Copy.en.srt')), 'The copy of the subtitle is listed as checked, because a person checked the same subtitle on the same video.');
    }

    /**
     * A new file of a title the walk has read whole is written before the walk reads the next piece, so the
     * library lists it while a long scan goes on, and only a title the walk has not read whole waits for
     * the last piece.
     */
    public function testANewFileOfATitleTheWalkReadWholeIsWrittenBeforeTheNextPiece(): void
    {
        $this->write($this->season('Season 1') . '/Goedam - S01E01 - A.mkv', str_repeat('a', 4000));
        $this->write($this->season('Season 01') . '/Goedam - S01E09 - A.mkv', str_repeat('b', 4100));
        $this->write($this->series . '/Arang (2019)/Season 01/Arang - S01E01.mkv', str_repeat('f', 4300));
        $this->scanFolders([$this->series]);

        $this->write($this->series . '/Arang (2019)/Season 01/Arang - S01E02.mkv', str_repeat('g', 4400));
        $snapshots = $this->container()->get(LiveFileSnapshotRepository::class);
        self::assertInstanceOf(LiveFileSnapshotRepository::class, $snapshots);
        self::assertTrue(property_exists($snapshots, 'wholeTitleRowsAtTheLaterPiece'));
        $this->scanFolders([$this->series]);

        self::assertSame([1, 2], $snapshots->wholeTitleRowsAtTheLaterPiece, 'Each new file of the title read whole had its row while the walk read the later piece.');
    }

    /** @param list<string> $folders */
    private function scanFolders(array $folders): void
    {
        $config = $this->container()->get(Config::class);
        self::assertInstanceOf(Config::class, $config);
        $config->runOptions()->beginRun(['directories' => $folders, 'files' => [], 'run_all' => false]);
        $scanner = $this->container()->get(LibraryScanner::class);
        self::assertInstanceOf(LibraryScanner::class, $scanner);
        $result = $scanner->scan(new ScanGates(reconcileFiles: true, populateMediaInfo: false), ScanStart::Person);
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    protected function definitions(): array
    {
        $title = PathNormalizer::normalize($this->series . '/Goedam (2020)');
        $series = PathNormalizer::normalize($this->series);

        return [
            LiveFileSnapshotRepository::class => factory(static fn(MainDatabase $main, LoggerInterface $logger, SqliteRunnerFactory $runners): LiveFileSnapshotRepository => new class ($main, $logger, $runners, $series, $title) extends LiveFileSnapshotRepository {
                /** @var list<int> How many rows of the new version the database held each time the walk read `Season 1`. */
                public array $newVersionRowsAtTheLaterPiece = [];

                /** @var list<int> How many rows of the copy of the video the database held each time the walk read `Season 1`. */
                public array $copyRowsAtTheLaterPiece = [];

                /** @var list<int> How many live rows of the title `Arang (2019)`, which the walk reads whole before `Season 1`, the database held each time the walk read `Season 1`. */
                public array $wholeTitleRowsAtTheLaterPiece = [];

                /** What happens on the disk as the walk reads `Season 1`, once. */
                public ?\Closure $atTheLaterPiece = null;

                public function __construct(private readonly MainDatabase $main, LoggerInterface $logger, SqliteRunnerFactory $runners, private readonly string $series, private readonly string $title)
                {
                    parent::__construct($main, $logger, $runners);
                }

                /** The series library and the title hold more files than a piece takes, and each folder of the title more than half of that. */
                public function countLiveFilesUnderDirectory(string $directory): int
                {
                    $directory = PathNormalizer::normalize($directory);

                    return match (true) {
                        $directory === $this->series, $directory === $this->title => 60001,
                        str_starts_with($directory, $this->title . '/') => 30000,
                        default => parent::countLiveFilesUnderDirectory($directory),
                    };
                }

                public function getLiveFileSnapshotForScope(array $directories, array $files): LiveFileSnapshot
                {
                    if ($directories === [$this->title . '/Season 1']) {
                        $then = $this->atTheLaterPiece;
                        $this->atTheLaterPiece = null;
                        if ($then !== null) {
                            $then();
                        }
                        $this->newVersionRowsAtTheLaterPiece[] = RowCast::int($this->main->getDb()->querySingle("SELECT COUNT(*) FROM media_files WHERE filename = 'Goedam - S01E01 - 1080p.mkv'"));
                        $this->copyRowsAtTheLaterPiece[] = RowCast::int($this->main->getDb()->querySingle("SELECT COUNT(*) FROM media_files WHERE filename = 'Goedam - S01E02 - Copy.mkv'"));
                        $this->wholeTitleRowsAtTheLaterPiece[] = RowCast::int($this->main->getDb()->querySingle("SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL AND filename LIKE 'Arang - %'"));
                    }

                    return parent::getLiveFileSnapshotForScope($directories, $files);
                }
            }),
        ];
    }
}
